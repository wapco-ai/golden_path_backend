<?php

namespace Tests\Feature;

use App\Services\JwtService;
use App\Services\PublicJwtService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TripDiagnosticsTest extends TestCase
{
    private array $ids;

    private array $tokens = [];

    private array $grants = [];

    private const API = '/api/v1/diagnostics/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = [1 => (string) Str::uuid(), 2 => (string) Str::uuid()];
        config([
            'app.jwt_secret' => Str::random(48), 'app.key' => Str::random(32),
            'diagnostics.batches_per_second' => 100, 'diagnostics.enabled' => true, 'diagnostics.testers' => $this->ids, 'diagnostics.operators' => ['4'],
            'database.connections.diagnostics.database' => ':memory:',
        ]);
        DB::statement('CREATE TABLE admin_roles (id INTEGER PRIMARY KEY, title TEXT)');
        DB::statement('CREATE TABLE admin_user_roles (role_id INTEGER, user_id INTEGER)');
        DB::table('admin_roles')->insert(['id' => 1, 'title' => 'مدیریت لاگ های مسیریابی']);
        DB::table('admin_user_roles')->insert(['role_id' => 1, 'user_id' => 4]);
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, is_admin BOOLEAN, is_active BOOLEAN, status TEXT, locked_until TEXT)');
        foreach (range(1, 5) as $id) {
            DB::table('users')->insert(['id' => $id, 'is_admin' => $id >= 4, 'is_active' => true, 'status' => 'active']);
        }
        (require database_path('diagnostics/2027_01_01_000000_create_trip_evidence.php'))->up();
    }

    private function send(int $id, string $endpoint, array $body = [])
    {
        $jwt = app($id >= 4 ? JwtService::class : PublicJwtService::class);

        $this->tokens[$id] ??= $jwt->createAccessToken(['sub' => $id]);

        return $this->withToken($this->tokens[$id])->withHeader('X-Trip-Consent', $this->grants[$id] ?? '')->postJson(self::API.$endpoint, $body);
    }

    private function enroll(int $id): void
    {
        $this->grants[$id] = $this->send($id, 'enroll')->assertOk()->assertJsonPath('tester', $this->ids[$id])->json('grant');
    }

    private function sample(int $id): array
    {
        $event = ['at' => now()->getTimestampMs(), 'mono' => 2000, 'revision' => 1, 'floor' => -1];

        return [
            'tester' => $this->ids[$id], 'batch' => (string) Str::uuid(), 'trip' => (string) Str::uuid(),
            'frontend' => '93b2ad9', 'captureBackend' => 'c686805', 'dropped' => 0,
            'events' => [
                ['seq' => 1, 'kind' => 'route', 'routeBuild' => 'ab123cd', 'truncated' => true, 'segments' => [['floor' => -1, 'segment' => 0, 'points' => [[50, 30], [50.1, 30]]]],
                    'steps' => [['type' => 'stepPassDoor', 'door' => 21]]] + $event,
                ['seq' => 2, 'kind' => 'marker.frame', 'marker' => [50, 30], 'gps' => [50.01, 30], 'accuracy' => 9, 'raw' => [50.02, 30]] + $event,
                ['seq' => 3, 'kind' => 'door.rejected', 'reason' => 'missing-directional-grant', 'door' => 21,
                    'window' => ['segment' => 35, 'index' => 198, 'floor' => -1, 'type' => 'stepPassDoor', 'point' => [50.1, 30],
                        'routeM' => 0.9, 'offset' => 624, 'points' => [[50, 30], [50.1, 30]]]] + $event,
            ],
        ];
    }

    public function test_complaint_replay_and_withdrawal(): void
    {
        $one = $this->sample(1);
        $two = $this->sample(2);
        $this->send(2, 'batch', $two)->assertForbidden();
        $this->enroll(1);
        $this->enroll(2);
        config(['diagnostics.revision' => 'abcd789']);
        $this->send(2, 'batch', $two)->assertOk();
        $this->send(1, 'batch', $one)->assertJsonPath('inserted', 3);
        $this->send(1, 'batch', $one)->assertJsonPath('inserted', 0);
        $one['batch'] = (string) Str::uuid();
        $this->send(1, 'batch', $one)->assertJsonPath('inserted', 0);
        $lookup = ['trip' => $one['trip']];
        $this->send(2, 'lookup', $lookup)->assertUnauthorized();
        $this->send(5, 'lookup', $lookup)->assertForbidden();
        DB::table('admin_user_roles')->insert(['role_id' => 1, 'user_id' => 5]);
        $this->send(5, 'lookup', $lookup)->assertForbidden();
        $at = $one['events'][2]['at'];
        $this->send(4, 'lookup', ['tester' => $one['tester'], 'at' => $at + 10000])->assertJsonCount(1)->assertJsonPath('0.trip', $one['trip']);
        $this->send(4, 'lookup', $lookup)->assertJsonCount(3)->assertJsonPath('0.payload.segments.0.floor', -1)
            ->assertJsonPath('0.payload.routeBuild', 'ab123cd')->assertJsonPath('2.payload.window.index', 198)
            ->assertJsonPath('2.payload.window.offset', 624)->assertJsonPath('0.capture_backend', 'c686805')->assertJsonPath('0.backend', 'abcd789')
            ->assertJsonPath('1.payload.marker', [50, 30])->assertJsonPath('2.payload.reason', 'missing-directional-grant')
            ->assertJsonPath('2.payload.door', 21)->assertJsonPath('2.at', $at);
        $this->send(1, 'withdraw', ['tester' => $one['tester']])->assertJsonPath('deleted', 3);
        $this->send(1, 'batch', $one)->assertForbidden();
        $this->send(4, 'lookup', $lookup)->assertJsonCount(0);
        DB::connection('diagnostics')->table('evidence')->update(['received' => now()->subDays(15)->getTimestampMs()]);
        $this->send(4, 'lookup', ['trip' => $two['trip']])->assertJsonCount(0);
        $audit = DB::connection('diagnostics')->table('audit')->get();
        $this->assertSame(['denied', 'found', 'found', 'revoked', 'empty', 'empty'], $audit->pluck('result')->all());
        $this->assertSame(['operator', 'reference', 'action', 'result', 'at'], array_keys((array) $audit->first()));
        $this->artisan('diagnostics:prune')->expectsOutput('3')->assertSuccessful();
    }

    public function test_global_window_rejects_without_writing_and_reopens_for_idempotent_retry(): void
    {
        $this->freezeTime();
        config(['diagnostics.batches_per_second' => 1]);
        $this->enroll(1);
        $this->enroll(2);
        $this->send(1, 'batch', $this->sample(1))->assertOk();
        $body = $this->sample(2);
        $this->send(2, 'batch', $body)->assertStatus(429)->assertHeader('Retry-After', '5');
        $this->assertSame(0, DB::connection('diagnostics')->table('evidence')->where('tester', $this->ids[2])->count());
        $this->send(1, 'withdraw', ['tester' => $this->ids[1]])->assertOk();
        $this->travel(5)->seconds();
        $this->send(2, 'batch', $body)->assertOk()->assertJsonPath('inserted', count($body['events']));
        $this->travel(5)->seconds();
        $this->send(2, 'batch', $body)->assertOk()->assertJsonPath('inserted', 0);
    }

    public function test_shared_network_does_not_share_batch_quota_or_prevent_withdrawal(): void
    {
        $body = $this->sample(1);
        $this->enroll(1);
        $this->enroll(2);
        for ($i = 0; $i < 12; $i++) {
            $this->send(1, 'batch', $body)->assertOk();
        }
        $this->send(1, 'batch', $body)->assertStatus(429)->assertHeader('Retry-After');
        $this->send(2, 'batch', $this->sample(2))->assertOk();
        $this->send(1, 'withdraw', ['tester' => $body['tester']])->assertOk();
    }

    public function test_disposable_migration_rollback_and_unavailable_store(): void
    {
        (require database_path('diagnostics/2027_01_01_000000_create_trip_evidence.php'))->down();
        $this->send(1, 'batch', $this->sample(1))->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
        $this->assertSame(5, DB::table('users')->count());
    }

    public function test_session_consent_expiry_logout_and_reenrollment(): void
    {
        $body = $this->sample(1);
        $this->enroll(1);
        $this->grants[2] = $this->grants[1];
        $this->send(2, 'batch', $this->sample(2))->assertForbidden();
        $this->tokens[1] = app(PublicJwtService::class)->createAccessToken(['sub' => 1, 'jti' => Str::uuid()]);
        $this->send(1, 'batch', $body)->assertForbidden();
        $this->enroll(1);
        DB::connection('diagnostics')->table('consents')->update(['expires' => 0]);
        $this->send(1, 'batch', $body)->assertForbidden();
        $this->enroll(1);
        DB::statement('CREATE TABLE user_refresh_tokens (token TEXT,user_id INTEGER,revoked_at TEXT)');
        DB::table('user_refresh_tokens')->insert(['token' => 'synthetic', 'user_id' => 1]);
        $this->withToken($this->tokens[1])->postJson('/api/v1/auth/logout', ['refreshToken' => 'synthetic'])->assertNoContent();
        $this->send(1, 'batch', $body)->assertForbidden();
        $this->enroll(1);
        $this->send(1, 'withdraw')->assertOk();
        $this->send(1, 'enroll')->assertForbidden();
        $this->ids[1] = (string) Str::uuid();
        config(['diagnostics.testers' => $this->ids]);
        $this->enroll(1);
        $this->send(1, 'batch', $body)->assertForbidden();
        $this->send(1, 'batch', $this->sample(1))->assertOk();
    }

    public function test_fails_closed(): void
    {
        $this->postJson(self::API.'enroll')->assertUnauthorized();
        $this->send(3, 'enroll')->assertForbidden();
        $this->send(2, 'batch', $this->sample(1))->assertForbidden();
        $body = $this->sample(1);
        foreach ([['phone' => 'secret'], ['reason' => 'secret'], ['origin' => [50, 30]], ['marker' => [181, 0]]] as $extra) {
            $bad = $body;
            $bad['events'][1] = $extra + $bad['events'][1];
            $this->send(1, 'batch', $bad)->assertStatus(422);
        }
        $this->send(1, 'batch', ['junk' => str_repeat('x', 65536)])->assertStatus(413);
        config(['diagnostics.enabled' => false]);
        $this->send(1, 'batch', $body)->assertNotFound();
        $this->send(1, 'withdraw')->assertOk();
        $this->assertSame(0, DB::connection('diagnostics')->table('evidence')->count());
    }

    public function test_operator_trip_index_and_precise_departure_replay(): void
    {
        $this->enroll(1);
        $body = $this->sample(1);
        foreach (['competing-route-legs', 'awaiting-outward-motion'] as $i => $reason) {
            $body['events'][] = ['seq' => 4 + $i, 'kind' => 'dr.departureBlocked', 'reason' => $reason,
                'mono' => 3000 + $i, 'at' => now()->getTimestampMs(), 'revision' => 1];
        }
        $this->send(1, 'batch', $body)->assertOk();
        $filters = ['list' => true, 'version' => '93b2ad9', 'status' => 'incident', 'tester' => $body['tester'], 'at' => now()->getTimestampMs()];
        $this->send(1, 'lookup', $filters)->assertUnauthorized();
        $this->send(5, 'lookup', $filters)->assertForbidden();
        $this->send(4, 'lookup', $filters)->assertOk()->assertJsonPath('0.incidents', 3)
            ->assertJsonPath('0.trip', $body['trip'])->assertJsonMissingPath('0.payload')
            ->assertJsonPath('0.last_reason', 'awaiting-outward-motion');
        $range = ['list' => true, 'page' => 0, 'from' => now()->subDay()->getTimestampMs(), 'until' => now()->addMinute()->getTimestampMs()];
        $this->send(1, 'lookup', $range)->assertUnauthorized();
        $this->send(5, 'lookup', $range)->assertForbidden();
        $this->send(4, 'lookup', $range)->assertOk()->assertJsonPath('0.trip', $body['trip']);
        $this->send(4, 'lookup', ['page' => 1] + $range)->assertExactJson([]);
        $this->send(4, 'lookup', ['until' => $range['from'] + 1] + $range)->assertExactJson([]);
        $this->send(4, 'lookup', ['from' => $range['until']] + $range)->assertStatus(422);
        $this->send(4, 'lookup', ['page' => -1] + $range)->assertStatus(422);
        $this->send(4, 'lookup', ['list' => true, 'tester' => $this->ids[2]])->assertExactJson([]);
        $this->send(4, 'lookup', ['list' => true, 'at' => 1])->assertExactJson([]);
        $this->send(4, 'lookup', ['trip' => $body['trip']])->assertOk()
            ->assertJsonPath('3.payload.reason', 'competing-route-legs')
            ->assertJsonPath('4.payload.reason', 'awaiting-outward-motion');
    }
}
