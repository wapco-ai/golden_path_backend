<?php

namespace App\Http\Controllers\Api;

use App\Services\TripEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TripDiagnosticsController
{
    private function tester(Request $request): string
    {
        $testers = config('diagnostics.testers');
        $id = $testers[$request->user()->getKey()] ?? null;
        abort_unless(Str::isUuid($id, 4) && count(array_keys($testers, $id, true)) === 1, 403);

        return $id;
    }

    // Keep SQL bindings (including coordinates) out of application exception logs.
    private function run(callable $action, bool $withdraw = false)
    {
        abort_unless($withdraw || config('diagnostics.enabled'), 404);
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
        return $this->run(function ($db) use ($request) {
            $tester = $this->tester($request);
            $this->active($db, $tester);

            return ['tester' => $tester];
        });
    }

    public function batch(Request $request)
    {
        abort_if(strlen($request->getContent()) > 65536, 413);
        abort_unless($request->isJson(), 415);
        $tester = $this->tester($request);
        $data = $request->json()->all();
        abort_unless(($data['tester'] ?? null) === $tester, 403);
        $now = now()->getTimestampMs();
        TripEvidence::validate($data, $now);

        return $this->run(fn ($db) => $db->transaction(function () use ($db, $tester, $data, $now) {
            $this->active($db, $tester);
            if ($db->table('evidence')->where(['tester' => $tester, 'batch' => $data['batch']])->exists()) {
                return ['inserted' => 0];
            }
            $rows = [];
            foreach ($data['events'] as $event) {
                $rows[] = [
                    'tester' => $tester, 'trip' => $data['trip'], 'batch' => $data['batch'],
                    'seq' => $event['seq'], 'at' => $event['at'], 'received' => $now,
                    'frontend' => $data['frontend'], 'backend' => config('diagnostics.revision'),
                    'dropped' => $data['dropped'], 'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                ];
            }

            return ['inserted' => $db->table('evidence')->insertOrIgnore($rows)];
        }));
    }

    public function withdraw(Request $request)
    {
        $tester = $this->tester($request);
        abort_unless($request->json('tester') === $tester, 403);

        return $this->run(fn ($db) => $db->transaction(function () use ($db, $tester) {
            $db->table('withdrawals')->insertOrIgnore(['tester' => $tester]);

            return ['deleted' => $db->table('evidence')->where('tester', $tester)->delete()];
        }), true);
    }

    public function lookup(Request $request)
    {
        abort_unless(in_array((string) $request->user()->getKey(), config('diagnostics.operators'), true), 403);
        $trip = $request->json('trip');
        $tester = $request->json('tester');
        $after = $request->json('after', 0);
        $at = $request->json('at');
        abort_unless(is_int($after) && $after >= 0, 422);
        abort_unless(Str::isUuid($trip, 4) || ($trip === null && Str::isUuid($tester, 4) && is_int($at)), 422);

        return $this->run(function ($db) use ($trip, $tester, $at, $after) {
            $query = $db->table('evidence')->where('received', '>=', now()->subDays(config('diagnostics.days'))->getTimestampMs());
            if (! $trip) {
                return $query->where('tester', $tester)->whereBetween('at', [$at - 1800000, $at + 1800000])
                    ->selectRaw('trip, min(at) as first_ms, max(at) as last_ms')->groupBy('trip')->limit(100)->get();
            }
            if ($tester !== null) {
                abort_unless(Str::isUuid($tester, 4), 422);
                $query->where('tester', $tester);
            } else {
                abort_if((clone $query)->where('trip', $trip)->distinct()->count('tester') > 1, 409);
            }

            return $query->where('trip', $trip)->where('seq', '>', $after)->orderBy('seq')->limit(100)
                ->get()->map(function ($row) {
                    $row->payload = json_decode($row->payload);

                    return $row;
                });
        });
    }
}
