<?php

namespace App\Http\Controllers\Api;

use App\Services\TripConsent;
use App\Services\TripEvidence;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TripDiagnosticsController
{
    // Run after the custom JWT middleware. Framework throttle can run before
    // authentication and share a single quota across all testers behind NAT.
    private function limit(Request $request, string $action, int $max): void
    {
        abort_if(strlen($request->getContent()) > 65536, 413);
        abort_unless($action === 'withdraw' || config('diagnostics.enabled'), 404);
        $key = 'trip-'.$action.'-'.$request->user()->getKey();
        $limiter = new RateLimiter(Cache::store(app()->environment('testing') ? 'array' : 'file'));
        abort_if($limiter->tooManyAttempts($key, $max), 429, '', [
            'Retry-After' => (string) max(1, $limiter->availableIn($key)),
        ]);
        $limiter->hit($key, 60);
    }

    // One SQLite ingestion host. All its workers must share this file cache.
    // No waiting for a slot, no per-client identifiers in the global window.
    private function admitBatch(): bool
    {
        try {
            $cache = Cache::store(app()->environment('testing') ? 'array' : 'file');

            return $cache->lock('trip-ingest-lock', 5)->get(function () use ($cache) {
                $now = now()->getTimestampMs();
                $recent = array_filter($cache->get('trip-ingest-times', []), fn ($at) => $at > $now - 1000);
                if (count($recent) >= config('diagnostics.batches_per_second')) {
                    return false;
                }
                $recent[] = $now;

                return $cache->put('trip-ingest-times', array_values($recent), 3);
            });
        } catch (\Throwable) {
            return false;
        }
    }

    private function tester(Request $request): string
    {
        $testers = config('diagnostics.testers');
        $id = $testers[$request->user()->getKey()] ?? null;
        abort_unless(Str::isUuid($id, 4) && count(array_keys($testers, $id, true)) === 1, 403);

        return $id;
    }

    // Keep SQL bindings (including coordinates) out of application exception logs.
    private function run(callable $action)
    {
        try {
            $result = $action(DB::connection('diagnostics'));

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }

    private function active($db, string $tester): void
    {
        abort_if($db->table('withdrawals')->where('tester', $tester)->exists(), 403);
    }

    public function enroll(Request $request)
    {
        $this->limit($request, 'enroll', 6);

        return $this->run(fn ($db) => $db->transaction(function () use ($db, $request) {
            $tester = $this->tester($request);
            $this->active($db, $tester);

            return TripConsent::issue($db, $request, $tester);
        }));
    }

    public function batch(Request $request)
    {
        $this->limit($request, 'batch', 12);
        abort_unless($request->isJson(), 415);
        $tester = $this->tester($request);
        $data = $request->json()->all();
        abort_unless(($data['tester'] ?? null) === $tester, 403);
        if (! $this->admitBatch()) {
            return response()->json(['error' => 'busy'], 429, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
        }
        $now = now()->getTimestampMs();
        TripEvidence::validate($data, $now);

        return $this->run(fn ($db) => $db->transaction(function () use ($db, $tester, $data, $now, $request) {
            $this->active($db, $tester);
            TripConsent::requireActive($db, $request, $tester);
            if ($db->table('evidence')->where(['tester' => $tester, 'batch' => $data['batch']])->exists()) {
                return ['inserted' => 0];
            }
            $bytes = strlen($request->getContent());
            $used = $db->table('evidence')->where('tester', $tester)->where('received', '>', $now - 86400000)->sum('bytes');
            abort_if($used + $bytes > 8388608, 429, '', ['Retry-After' => '300']);
            $perEvent = (int) ceil($bytes / count($data['events']));
            $rows = [];
            foreach ($data['events'] as $event) {
                $rows[] = [
                    'tester' => $tester, 'trip' => $data['trip'], 'batch' => $data['batch'],
                    'seq' => $event['seq'], 'at' => $event['at'], 'received' => $now,
                    'frontend' => $data['frontend'], 'backend' => config('diagnostics.revision'),
                    'capture_backend' => $data['captureBackend'], 'bytes' => $perEvent,
                    'dropped' => $data['dropped'], 'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                ];
            }

            return ['inserted' => $db->table('evidence')->insertOrIgnore($rows)];
        }));
    }

    public function withdraw(Request $request)
    {
        $this->limit($request, 'withdraw', 6);
        $tester = $this->tester($request);
        abort_unless($request->json('tester', $tester) === $tester, 403);

        return $this->run(fn ($db) => $db->transaction(function () use ($db, $tester) {
            $db->table('consents')->where('tester', $tester)->delete();
            $db->table('audit')->insert(['operator' => null, 'reference' => $tester, 'action' => 'withdraw', 'result' => 'revoked', 'at' => now()->getTimestampMs()]);
            $db->table('withdrawals')->insertOrIgnore(['tester' => $tester]);

            return ['deleted' => $db->table('evidence')->where('tester', $tester)->delete()];
        }));
    }

    public function lookup(Request $request)
    {
        $this->limit($request, 'lookup', 30);
        $operator = $request->user()->getKey();
        $allowed = in_array((string) $operator, config('diagnostics.operators'), true);
        $trip = $request->json('trip');
        $tester = $request->json('tester');
        $after = $request->json('after', 0);
        $at = $request->json('at');
        abort_unless(is_int($after) && $after >= 0, 422);
        $version = $request->json('version');
        $status = $request->json('status');
        $listing = $request->json('list') === true;
        $page = $request->json('page');
        $from = $request->json('from');
        $until = $request->json('until');
        if ($listing) {
            abort_unless($page === null || (is_int($page) && $page >= 0 && $page < 1000), 422);
            abort_unless(($from === null && $until === null) || ($at === null && is_int($from) && is_int($until)
                && $from > 0 && $until < 10000000000000 && $until > $from && $until - $from <= 15 * 86400000), 422);
            abort_unless(($version === null || (is_string($version) && preg_match('/^(?:[a-f0-9]{7,40}|unknown)$/D', $version)))
                && in_array($status, [null, 'incident', 'arrived', 'ended', 'open'], true), 422);
            abort_unless(($tester === null || Str::isUuid($tester, 4)) && ($trip === null || Str::isUuid($trip, 4))
                && ($at === null || (is_int($at) && $at > 0 && $at < 10000000000000)), 422);
        } else {
            abort_unless(Str::isUuid($trip, 4) || ($trip === null && Str::isUuid($tester, 4) && is_int($at)), 422);
        }

        return $this->run(function ($db) use ($trip, $tester, $at, $after, $operator, $allowed, $listing, $version, $status, $page, $from, $until) {
            $audit = function ($result) use ($db, $operator, $trip, $tester) {
                $db->table('audit')->insert(['operator' => $operator, 'reference' => $trip ?? $tester ?? (string) Str::uuid(),
                    'action' => $trip ? 'replay' : 'lookup', 'result' => $result, 'at' => now()->getTimestampMs()]);
            };
            if (! $allowed) {
                $audit('denied');
                abort(403);
            }
            $query = $db->table('evidence')->where('received', '>=', now()->subDays(config('diagnostics.days'))->getTimestampMs());
            if ($listing) {
                if ($tester) {
                    $query->where('tester', $tester);
                }
                if ($trip) {
                    $query->where('trip', $trip);
                }
                if ($version) {
                    $query->where(fn ($q) => $q->where('frontend', 'like', $version.'%')->orWhere('capture_backend', 'like', $version.'%'));
                }
                $result = $query->selectRaw("tester, trip, frontend, capture_backend,
                    min(at) as first_ms, max(at) as last_ms, count(*) as samples,
                    substr(max(case when json_extract(payload, '$.kind') in ('error','reroute.failed','door.rejected','dr.departureBlocked','dr.gate')
                        then printf('%020d',seq) || coalesce(json_extract(payload, '$.reason'),json_extract(payload, '$.kind')) end),21) as last_reason,
                    sum(case when json_extract(payload, '$.kind') in ('error','reroute.failed','door.rejected','dr.departureBlocked','dr.gate') then 1 else 0 end) as incidents,
                    max(case when json_extract(payload, '$.kind') = 'arrival.confirmed' then 1 else 0 end) as arrived,
                    max(case when json_extract(payload, '$.kind') = 'end' then 1 else 0 end) as ended")
                    ->groupBy('tester', 'trip', 'frontend', 'capture_backend');
                if ($at) {
                    $result->havingRaw('min(at) <= ? and max(at) >= ?', [$at + 1800000, $at - 1800000]);
                }
                if ($from !== null) {
                    $result->havingRaw('min(at) < ? and max(at) >= ?', [$until, $from]);
                }
                if ($status) {
                    $result->havingRaw(match ($status) {
                        'incident' => 'incidents > 0',
                        'arrived' => 'arrived = 1',
                        'ended' => 'ended = 1 and arrived = 0',
                        'open' => 'ended = 0 and arrived = 0',
                    });
                }
                // Keep legacy clients on their original 100-row contract. One extra row signals another page.
                $rows = $result->orderByDesc('last_ms')->orderBy('trip')->orderBy('tester')
                    ->orderBy('frontend')->orderBy('capture_backend')->offset(($page ?? 0) * 25)
                    ->limit($page === null ? 100 : 26)->get();
                $audit($rows->isEmpty() ? 'empty' : 'found');

                return $rows;
            }
            if (! $trip) {
                $result = $query->where('tester', $tester)->whereBetween('at', [$at - 1800000, $at + 1800000])
                    ->selectRaw('trip, min(at) as first_ms, max(at) as last_ms')->groupBy('trip')->limit(100)->get();
                $audit($result->isEmpty() ? 'empty' : 'found');

                return $result;
            }
            if ($tester !== null) {
                abort_unless(Str::isUuid($tester, 4), 422);
                $query->where('tester', $tester);
            } else {
                abort_if((clone $query)->where('trip', $trip)->distinct()->count('tester') > 1, 409);
            }

            $result = $query->where('trip', $trip)->where('seq', '>', $after)->orderBy('seq')->limit(100)
                ->get()->map(function ($row) {
                    $row->payload = json_decode($row->payload);

                    unset($row->bytes);

                    return $row;
                });
            $audit($result->isEmpty() ? 'empty' : 'found');

            return $result;
        });
    }
}
