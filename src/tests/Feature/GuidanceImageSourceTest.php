<?php

namespace Tests\Feature;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

// Every DB operation is mocked. No migrations, database server or test DB needed.
class GuidanceImageSourceTest extends TestCase
{
    private const LAT = 36.287841848029;
    private const LNG = 59.614226482676;

    protected function setUp(): void
    {
        parent::setUp();
        config(['guidance.local_north_offset_deg' => 30.0]);
    }

    private function points(array $rows, ?float $offset = 30): void
    {
        $settings = Mockery::mock(Builder::class);
        $settings->shouldReceive('where')->with('singleton', true)->andReturnSelf();
        $settings->shouldReceive('value')->with('navigation_policy')->andReturn(
            $offset === null ? '{}' : json_encode(['_options' => ['guidance_local_north_offset_deg' => $offset]])
        );
        DB::shouldReceive('table')->with('routing_timing_settings')->andReturn($settings);
        DB::shouldReceive('select')->once()->andReturn($rows);
    }

    private function legacyPoints(array $rows): void
    {
        $query = Mockery::mock(Builder::class);
        foreach (['where', 'whereNull', 'whereNotNull', 'whereRaw', 'select', 'selectRaw', 'orderBy', 'limit'] as $method) {
            $query->shouldReceive($method)->andReturnSelf();
        }
        $query->shouldReceive('get')->once()->andReturn(collect($rows));
        DB::shouldReceive('table')->with('guidance_points as gp')->once()->andReturn($query);
    }

    private function images(array $rows): void
    {
        $query = Mockery::mock(Builder::class);
        foreach (['whereIn', 'orderBy'] as $method) {
            $query->shouldReceive($method)->andReturnSelf();
        }
        $query->shouldReceive('get')->once()->andReturn(collect($rows));
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->once()->andReturn($query);
    }

    private function url(array $extra = []): string
    {
        return '/api/v1/landmark-view-image?' . http_build_query(array_replace([
            'geo' => ['lat' => self::LAT, 'lng' => self::LNG],
            'heading' => 0,
            'floor' => 0,
            'fov' => 60,
            'max_distance' => 250,
            'source' => 'guidance_points',
        ], $extra));
    }

    private function point(int $id, float $lat, float $lng, float $distance, int $sort = 0): object
    {
        return (object) [
            'guidance_point_id' => $id,
            'floor' => 0,
            'area_id' => null,
            'title' => "Guidance {$id}",
            'description' => null,
            'point_azimuth_deg' => null,
            'coverage_radius_m' => 100,
            'point_sort_order' => $sort,
            'distance_m' => $distance,
            'longitude' => $lng,
            'latitude' => $lat,
        ];
    }

    private function image(
        int $id,
        int $pointId,
        string $orientation,
        float $azimuth,
        int $sortOrder = 1,
        float $fov = 60
    ): object {
        return (object) [
            'image_id' => $id,
            'point_id' => $pointId,
            'image_url' => "/storage/{$id}.jpg",
            'image_key' => "uploads/guidance_points/{$pointId}/images/{$id}.jpg",
            'image_sort_order' => $sortOrder,
            'view_orientation' => $orientation,
            'image_azimuth_deg' => $azimuth,
            'fov_deg' => $fov,
            'caption' => null,
            'attrs' => '{}',
        ];
    }

    private function storageUrl(string $url = '/storage/test.jpg'): void
    {
        $disk = Mockery::mock();
        $disk->shouldReceive('url')->once()->andReturn($url);
        Storage::shouldReceive('disk')->with('public')->once()->andReturn($disk);
    }

    public function test_point_fov_is_applied_before_local_north_image_selection(): void
    {
        $northPoint = $this->point(13, self::LAT + 0.001, self::LNG, 100);
        $this->points([$northPoint]);
        $this->images([
            $this->image(15, 13, 'north_west', 335, 1, 4),
            $this->image(16, 13, 'north', 0, 2, 60),
        ]);
        DB::shouldReceive('selectOne')->never();
        $this->storageUrl('/storage/16.jpg');

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('source', 'guidance_points')
            ->assertJsonPath('guidance_point_id', 13)
            ->assertJsonPath('selected_orientation', 'north')
            ->assertJsonPath('image.id', 16)
            ->assertJsonPath('image.azimuth_deg', 0)
            ->assertJsonPath('local_view_bearing_deg', 330)
            ->assertJsonPath('image_angle_diff_deg', 30)
            ->assertJsonPath('local_north_offset_deg', 30)
            ->assertJsonPath('imageMatched', true)
            ->assertJsonPath('poi_id', null);
    }

    public function test_point_487_south_is_229_true_by_default_without_rewriting_image_metadata(): void
    {
        $this->points([$this->point(487, self::LAT, self::LNG, 0)], null);
        $this->images([$this->image(1443, 487, 'south', 180)]);
        $this->storageUrl();
        $this->getJson($this->url(['heading' => 229]))->assertOk()
            ->assertJsonPath('image.id', 1443)->assertJsonPath('image.azimuth_deg', 180)
            ->assertJsonPath('heading', 229)->assertJsonPath('local_north_offset_deg', 49)
            ->assertJsonPath('image_angle_diff_deg', 0);
    }

    public static function imageLimits(): array
    {
        return [
            [0, 60, true], [29.99, 60, true], [30, 60, true], [30.01, 60, true],
            [44.99, 60, true], [45, 60, true], [45.01, 60, false],
            [90, 60, false], [180, 60, false], [45.01, 120, false],
            [20, 40, true], [20.01, 40, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('imageLimits')]
    public function test_image_acceptance_at_north(float $diff, float $fov, bool $accepted): void
    {
        $this->points([$this->point(21, self::LAT, self::LNG, 0)], null);
        $this->images([$this->image(47, 21, 'north', 0, 1, $fov)]);
        if ($accepted) $this->storageUrl();
        $result = $this->getJson($this->url(['heading' => 49 - $diff]))->assertOk();
        $result->assertJsonPath('status', $accepted ? 'OK' : 'NO_MATCH')
            ->assertJsonPath('image.id', $accepted ? 47 : null);
        if ($accepted) $this->assertEqualsWithDelta($diff, $result->json('image_angle_diff_deg'), 1e-8);
    }

    public function test_wide_image_fallback_does_not_expand_the_observer_cone(): void
    {
        $this->points([$this->point(21, self::LAT + 0.0003, self::LNG, 33)], null);
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->never();
        $this->getJson($this->url(['heading' => 30.01, 'fov' => 90]))
            ->assertOk()->assertJsonPath('status', 'NO_MATCH');
    }

    public static function selectionCases(): array
    {
        // Heading 0 and offset 30 put local forward at 330 degrees.
        return [
            'primary anywhere beats nearer fallback' => [10, 0, 40, 41, 42],
            'far twenty beats near forty' => [10, 350, 40, 41, 42],
            'just under five metres retains prior' => [330, 330, 34.99, 42, 42],
            'just under ten degrees retains prior' => [330, 339.99, 32, 42, 42],
            'existing distance priority within primary' => [0, 330, 40, null, 41],
            'exactly 45 wraps across north' => [15, 180, 40, null, 41],
            'over 45 drops even prior image' => [15.01, 180, 40, 41, null],
            'minor distance change retains prior' => [330, 335, 32, 42, 42],
            'five metres wins' => [330, 335, 35, 42, 41],
            'ten degrees wins' => [330, 340, 32, 42, 41],
            'previous outside current scope' => [330, 330, 32, 999, 41],
            'fallback stays stable' => [10, 11, 32, 42, 42],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('selectionCases')]
    public function test_guidance_tiers_and_previous_image(
        float $first, float $second, float $distance, ?int $previous, ?int $expected
    ): void {
        $this->points([
            $this->point(13, self::LAT + 0.0003, self::LNG, 30),
            $this->point(14, self::LAT + 0.0004, self::LNG, $distance),
        ]);
        $this->images([$this->image(41, 13, 'north', $first), $this->image(42, 14, 'north', $second)]);
        if ($expected !== null) $this->storageUrl();
        $response = $this->getJson($this->url(['previous_image_id' => $previous]))->assertOk();
        if ($expected === null) {
            $response->assertJsonPath('status', 'NO_MATCH')->assertJsonPath('image', null);
        } else {
            $response->assertJsonPath('image.id', $expected)->assertJsonPath('image.fov_deg', 60);
        }
    }

    public function test_previous_point_behind_user_is_ineligible(): void
    {
        $this->points([$this->point(13, self::LAT - 0.0001, self::LNG, 10)]);
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->never();
        $this->getJson($this->url(['previous_image_id' => 41]))->assertOk()
            ->assertJsonPath('status', 'NO_MATCH');
    }

    public function test_rounded_route_endpoint_remains_eligible_as_coincident(): void
    {
        $this->points([$this->point(140, 36.287514841109, 59.614505669532, 0.00005)]);
        $this->images([$this->image(358, 140, 'north', 18)]);
        $this->storageUrl('/storage/358.jpg');

        $this->getJson($this->url([
            'geo' => ['lat' => 36.287514841, 'lng' => 59.614505670],
            'heading' => 48,
        ]))->assertOk()->assertJsonPath('guidance_point_id', 140)->assertJsonPath('image.id', 358);
    }

    public function test_nearest_visible_point_without_images_switches_to_next_point(): void
    {
        $near = $this->point(13, self::LAT + 0.0003, self::LNG, 30);
        $far = $this->point(14, self::LAT + 0.0010, self::LNG, 100);
        $this->points([$near, $far]);
        $this->images([
            $this->image(21, 14, 'north', 0),
        ]);
        DB::shouldReceive('selectOne')->never();
        $this->storageUrl('/storage/21.jpg');

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('guidance_point_id', 14)
            ->assertJsonPath('image.id', 21);
    }

    public function test_nearer_point_outside_request_fov_is_skipped_for_farther_visible_point(): void
    {
        $east = $this->point(13, self::LAT, self::LNG + 0.0002, 20);
        $north = $this->point(14, self::LAT + 0.0010, self::LNG, 100);
        $this->points([$east, $north]);
        $this->images([
            $this->image(31, 14, 'north', 0),
        ]);
        DB::shouldReceive('selectOne')->never();
        $this->storageUrl('/storage/31.jpg');

        $this->getJson($this->url(['heading' => 0, 'fov' => 60]))->assertOk()
            ->assertJsonPath('guidance_point_id', 14)
            ->assertJsonPath('image.id', 31);
    }

    public function test_single_south_photo_is_hidden_on_northbound_approach(): void
    {
        $this->points([$this->point(13, self::LAT + 0.0003, self::LNG, 30)]);
        $this->images([$this->image(41, 13, 'south', 180)]);
        DB::shouldReceive('selectOne')->never();
        $this->getJson($this->url(['heading' => 0]))->assertOk()
            ->assertJsonPath('status', 'NO_MATCH')->assertJsonPath('image', null);
    }

    public function test_single_south_photo_is_shown_on_return_approach(): void
    {
        $this->points([$this->point(13, self::LAT - 0.0003, self::LNG, 30)]);
        $image = $this->image(41, 13, 'south', 180);
        $image->image_azimuth_deg = null;
        $this->images([$image]);
        $this->storageUrl('/storage/41.jpg');
        $this->getJson($this->url(['heading' => 180]))->assertOk()
            ->assertJsonPath('image.id', 41)->assertJsonPath('imageMatched', true);
    }

    public function test_direction_mismatch_at_nearest_point_tries_next_visible_point(): void
    {
        $this->points([
            $this->point(13, self::LAT, self::LNG, 0),
            $this->point(14, self::LAT + 0.0003, self::LNG, 30),
        ]);
        $this->images([$this->image(41, 13, 'south', 180), $this->image(42, 14, 'north', 0)]);
        $this->storageUrl('/storage/42.jpg');
        $this->getJson($this->url())->assertOk()->assertJsonPath('image.id', 42);
    }

    public function test_point_with_only_unusable_image_metadata_switches_to_next_point(): void
    {
        $near = $this->point(13, self::LAT + 0.0003, self::LNG, 30);
        $far = $this->point(14, self::LAT + 0.0010, self::LNG, 100);
        $this->points([$near, $far]);
        $near->point_azimuth_deg = 330;
        $bad = $this->image(51, 13, 'unknown', 0);
        $bad->image_azimuth_deg = null;
        $good = $this->image(52, 14, 'north', 0);
        $this->images([$bad, $good]);
        DB::shouldReceive('selectOne')->never();
        $this->storageUrl('/storage/52.jpg');

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('guidance_point_id', 14)
            ->assertJsonPath('image.id', 52);
    }

    public function test_guidance_only_never_falls_back_to_poi(): void
    {
        $this->points([]);
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->never();
        DB::shouldReceive('selectOne')->never();

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('status', 'NO_MATCH')
            ->assertJsonPath('source', 'guidance_points')
            ->assertJsonPath('image', null);
    }

    public function test_wrong_heading_excludes_point_before_loading_images(): void
    {
        $northPoint = $this->point(13, self::LAT + 0.001, self::LNG, 100);
        $this->points([$northPoint]);
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->never();
        DB::shouldReceive('selectOne')->never();

        $this->getJson($this->url(['heading' => 180]))->assertOk()
            ->assertJsonPath('status', 'NO_MATCH')
            ->assertJsonPath('image', null);
    }

    public function test_auto_preserves_legacy_poi_fallback(): void
    {
        $this->legacyPoints([]);
        DB::shouldReceive('table')->with('guidance_point_images as gpi')->never();
        DB::shouldReceive('selectOne')->once()->andReturn((object) [
            'data' => json_encode(['status' => 'OK', 'poi_id' => 22, 'image' => ['url' => '/poi.jpg']]),
        ]);

        $this->getJson($this->url(['source' => 'auto']))->assertOk()->assertJsonPath('poi_id', 22);
    }

    public function test_strict_source_requires_floor(): void
    {
        DB::shouldReceive('table')->never();
        $this->getJson($this->url(['floor' => null]))->assertUnprocessable()->assertJsonValidationErrors('floor');
    }

    public function test_invalid_source_and_coordinates_are_rejected(): void
    {
        DB::shouldReceive('table')->never();
        $this->getJson($this->url(['source' => 'unknown']))->assertUnprocessable()->assertJsonValidationErrors('source');
        $this->getJson($this->url(['geo' => ['lat' => 91, 'lng' => 59]]))
            ->assertUnprocessable()->assertJsonValidationErrors('geo.lat');
    }
}
