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

    private const API = '/api/v1/diagnostics/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = [1 => (string) Str::uuid(), 2 => (string) Str::uuid()];
        config([
            'app.jwt_secret' => Str::random(48), 'app.key' => Str::random(32),
            'diagnostics.enabled' => true, 'diagnostics.testers' => $this->ids, 'diagnostics.operators' => ['4'],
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

        return $this->withToken($jwt->createAccessToken(['sub' => $id]))->postJson(self::API.$endpoint, $body);
    }

    private function sample(int $id): array
    {
        $event = ['at' => now()->getTimestampMs(), 'mono' => 2000, 'revision' => 1, 'floor' => -1];

        return [
            'tester' => $this->ids[$id], 'batch' => (string) Str::uuid(), 'trip' => (string) Str::uuid(),
            'frontend' => '93b2ad9', 'dropped' => 0,
            'events' => [
                ['seq' => 1, 'kind' => 'route', 'segments' => [['floor' => -1, 'segment' => 0, 'points' => [[50, 30], [50.1, 30]]]],
                    'steps' => [['type' => 'stepPassDoor', 'door' => 21]]] + $event,
                ['seq' => 2, 'kind' => 'marker.frame', 'marker' => [50, 30], 'gps' => [50.01, 30], 'accuracy' => 9, 'raw' => [50.02, 30]] + $event,
                ['seq' => 3, 'kind' => 'door.rejected', 'reason' => 'missing-directional-grant', 'door' => 21] + $event,
            ],
        ];
    }

    public function test_complaint_replay_and_withdrawal(): void
    {
        $one = $this->sample(1);
        $two = $this->sample(2);
        $this->send(1, 'enroll')->assertExactJson(['tester' => $one['tester']]);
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
            ->assertJsonPath('1.payload.marker', [50, 30])->assertJsonPath('2.payload.reason', 'missing-directional-grant')
            ->assertJsonPath('2.payload.door', 21)->assertJsonPath('2.at', $at);
        $this->send(1, 'withdraw', ['tester' => $one['tester']])->assertJsonPath('deleted', 3);
        $this->send(1, 'batch', $one)->assertForbidden();
        $this->send(4, 'lookup', $lookup)->assertJsonCount(0);
        DB::connection('diagnostics')->table('evidence')->update(['received' => now()->subDays(15)->getTimestampMs()]);
        $this->send(4, 'lookup', ['trip' => $two['trip']])->assertJsonCount(0);
        $this->artisan('diagnostics:prune')->expectsOutput('3')->assertSuccessful();
    }

    public function test_shared_network_does_not_share_batch_quota_or_prevent_withdrawal(): void
    {
        $body = $this->sample(1);
        for ($i = 0; $i < 12; $i++) {
            $this->send(1, 'batch', $body)->assertOk();
        }
        $this->send(1, 'batch', $body)->assertStatus(429);
        $this->send(2, 'batch', $this->sample(2))->assertOk();
        $this->send(1, 'withdraw', ['tester' => $body['tester']])->assertOk();
    }

    public function test_disposable_migration_rollback_and_unavailable_store(): void
    {
        (require database_path('diagnostics/2027_01_01_000000_create_trip_evidence.php'))->down();
        $this->send(1, 'batch', $this->sample(1))->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
        $this->assertSame(5, DB::table('users')->count());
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
}
