<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\GuidancePointController;
use App\Models\User;
use App\Services\GuidancePointImageService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Every database/storage operation is mocked. No database server or migrations run.
class GuidanceCoverageTest extends TestCase
{
    private function request(array $data): Request
    {
        $request = Request::create('/api/v1/admin/guidance-points', 'POST', $data);
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('whereIn')->with('title', ['مدیریت نقاط راهنما'])->andReturnSelf();
        $roles->shouldReceive('exists')->andReturnTrue();
        $admin = Mockery::mock(User::class)->makePartial();
        $admin->forceFill(['id'=>1, 'is_admin'=>true]);
        $admin->shouldReceive('adminRoles')->andReturn($roles);
        $request->setUserResolver(fn () => $admin);
        return $request;
    }

    private function controller(?float $configuredRadius = null): GuidancePointController
    {
        $floors = Mockery::mock(Builder::class);
        $floors->shouldReceive('orderByDesc')->with('sort_order')->andReturnSelf();
        $floors->shouldReceive('pluck')->with('floor')->andReturn(collect([2, 0, -1]));
        DB::shouldReceive('table')->with('routing_floors')->andReturn($floors);
        $settings = Mockery::mock(Builder::class);
        $settings->shouldReceive('where')->with('singleton', true)->andReturnSelf();
        $policy = $configuredRadius === null ? '{}' : json_encode([
            '_options' => ['guidance_default_radius_m' => $configuredRadius],
        ], JSON_THROW_ON_ERROR);
        $settings->shouldReceive('value')->with('navigation_policy')->andReturn($policy);
        DB::shouldReceive('table')->with('routing_timing_settings')->andReturn($settings);
        $images = Mockery::mock(GuidancePointImageService::class);
        $images->shouldReceive('storeMany')->with([], 77, Mockery::type('array'))->andReturn([]);
        $images->shouldReceive('deleteKeys')->with([])->andReturnNull();
        $controller = Mockery::mock(GuidancePointController::class, [$images])->makePartial();
        $controller->shouldReceive('show')->with(77)->andReturn(response()->json(['success' => true, 'data' => ['id' => 77]]));
        return $controller;
    }

    private function mockLog(): void
    {
        $log = Mockery::mock(Builder::class);
        $log->shouldReceive('insert')->with(Mockery::type('array'))->once()->andReturn(true);
        DB::shouldReceive('table')->with('admin_activity_logs')->once()->andReturn($log);
    }

    public static function createRadii(): array
    {
        return [
            'omitted defaults to 100' => [[], 100.0],
            'configured radius overrides default' => [[], 43.25, 43.25],
            'explicit radius wins over configuration' => [['coverage_radius_m' => '18.50'], 18.5, 43.25],
            'explicit old default stays 10' => [['coverage_radius_m' => '10'], 10.0],
            'explicit decimal' => [['coverage_radius_m' => '33.53'], 33.53],
            'maximum accepted' => [['coverage_radius_m' => '100.00'], 100.0],
        ];
    }

    #[DataProvider('createRadii')]
    public function test_create_binds_default_or_explicit_radius(array $extra, float $expected, ?float $configuredRadius = null): void
    {
        DB::shouldReceive('beginTransaction')->once();
        DB::shouldReceive('commit')->once();
        DB::shouldReceive('selectOne')->once()->withArgs(function ($sql, $bindings) use ($expected) {
            $this->assertStringContainsString('INSERT INTO guidance_points', $sql);
            $this->assertStringNotContainsString('COALESCE(?, 100.00)', $sql);
            $this->assertSame($expected, (float) $bindings[8]);
            return true;
        })->andReturn((object) ['id' => 77]);
        $this->mockLog();
        $response = $this->controller($configuredRadius)->store($this->request(array_merge([
            'floor' => 0, 'x' => 59.612, 'y' => 36.286,
        ], $extra)));
        $this->assertSame(201, $response->getStatusCode());
    }

    public function test_invalid_radii_fail_actual_controller_validation(): void
    {
        $method = new \ReflectionMethod(GuidancePointController::class, 'validator');
        $controller = $this->controller();
        foreach ([null, '', 'bad', 0, -1, 101, '100.01', '0.001', '5.555'] as $value) {
            $validator = $method->invoke($controller, $this->request(['coverage_radius_m' => $value]), true);
            $this->assertTrue($validator->fails(), 'Invalid radius must fail: ' . json_encode($value));
            $this->assertArrayHasKey('coverage_radius_m', $validator->errors()->toArray());
        }
    }

    public static function updateRadii(): array
    {
        return [
            'omitted preserves saved radius' => [[], null],
            'radius-only update' => [['coverage_radius_m' => '40.50'], '40.50'],
        ];
    }

    #[DataProvider('updateRadii')]
    public function test_update_changes_radius_only_when_explicit(array $data, ?string $expected): void
    {
        $point = Mockery::mock(Builder::class);
        foreach (['where', 'whereNull', 'selectRaw'] as $name) $point->shouldReceive($name)->andReturnSelf();
        $point->shouldReceive('first')->once()->andReturn((object) ['id' => 77]);
        DB::shouldReceive('table')->with('guidance_points as gp')->once()->andReturn($point);
        $images = Mockery::mock(Builder::class);
        foreach (['where', 'orderBy'] as $name) $images->shouldReceive($name)->andReturnSelf();
        $images->shouldReceive('get')->once()->andReturn(collect([]));
        DB::shouldReceive('table')->with('guidance_point_images')->once()->andReturn($images);
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        DB::shouldReceive('update')->once()->withArgs(function ($sql, $bindings) use ($expected) {
            $this->assertStringNotContainsString('geom =', $sql);
            if ($expected === null) {
                $this->assertStringNotContainsString('coverage_radius_m =', $sql);
                $this->assertSame([1, 77], $bindings);
            } else {
                $this->assertStringContainsString('coverage_radius_m = ?', $sql);
                $this->assertSame([1, $expected, 77], $bindings);
            }
            return true;
        })->andReturn(1);
        $this->mockLog();
        $this->assertSame(200, $this->controller()->update($this->request($data), 77)->getStatusCode());
    }

    public function test_strict_lookup_accepts_old_clients_and_uses_the_observers_area(): void
    {
        DB::shouldReceive('select')->once()->withArgs(function ($sql, $bindings) {
            $this->assertEquals([59.612, 36.286, 59.612, 36.286, 0], array_slice($bindings, 0, 5));
            $this->assertStringNotContainsString('ST_DWithin', $sql);
            return true;
        })->andReturn([]);
        DB::shouldReceive('selectOne')->never();
        $this->getJson('/api/v1/landmark-view-image?' . http_build_query([
            'geo' => ['lat' => 36.286, 'lng' => 59.612], 'heading' => 90,
            'floor' => 0, 'max_distance' => 250, 'source' => 'guidance_points',
        ]))->assertOk()->assertJsonPath('status', 'NO_MATCH');
    }

    public function test_migration_only_changes_the_default_and_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_09_08_180000_set_guidance_coverage_default_to_100.php');
        DB::shouldReceive('statement')->with('ALTER TABLE public.guidance_points ALTER COLUMN coverage_radius_m SET DEFAULT 100.00')->once()->andReturn(true);
        DB::shouldReceive('statement')->with('ALTER TABLE public.guidance_points ALTER COLUMN coverage_radius_m SET DEFAULT 10.00')->once()->andReturn(true);
        $migration->up();
        $migration->down();
    }
}
