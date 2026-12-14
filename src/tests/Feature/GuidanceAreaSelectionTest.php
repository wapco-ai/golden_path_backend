<?php

namespace Tests\Feature;

use App\Services\GuidanceAreaPoints;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GuidanceAreaSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostGIS');
        }
        DB::beginTransaction();
        DB::statement('CREATE TEMP TABLE areas (id bigint PRIMARY KEY, floor smallint, area_type text, attrs jsonb, geom geometry) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE guidance_points (id bigint, floor smallint DEFAULT 0, area_id bigint, title text,
            description text, coverage_radius_m numeric DEFAULT 10, sort_order integer DEFAULT 0,
            is_active boolean DEFAULT true, deleted_at timestamp, geom geometry) ON COMMIT DROP');
        DB::statement("INSERT INTO areas (id, floor, area_type, geom) VALUES
            (1, 0, 'courtyard', ST_MakeEnvelope(730000,4000000,730500,4000100,32640)),
            (2, 0, 'courtyard', ST_MakeEnvelope(730000,4000100,730500,4000200,32640)),
            (3,-1, 'courtyard', ST_MakeEnvelope(730000,4000000,730500,4000100,32640)),
            (4, 0, 'corridor', ST_MakeEnvelope(730170,4000010,730200,4000030,32640))");
        DB::statement('INSERT INTO guidance_points (id, floor, area_id, geom)
            SELECT id, floor, area_id, ST_SetSRID(ST_MakePoint(x,y),32640)
            FROM (VALUES (501,0,NULL::bigint,730450,4000090), (502,0,2,730020,4000101),
                (503,-1,3,730020,4000090), (504,0,2,730030,4000090),
                (505,0,NULL,730180,4000020)) AS p(id,floor,area_id,x,y)');
        DB::statement('INSERT INTO guidance_points (id,geom) SELECT n,ST_SetSRID(ST_MakePoint(730010,4000080),32640)
            FROM generate_series(1,105) n');
        config(['area_endpoints.groups' => []]);
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function geo(int $x, int $y): array
    {
        $p = DB::selectOne('SELECT ST_X(g) AS lng, ST_Y(g) AS lat FROM
            (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(?,?),32640),4326) AS g) p', [$x,$y]);
        return ['lng' => (float) $p->lng, 'lat' => (float) $p->lat];
    }

    public function test_area_membership_and_floor_replace_radius_and_point_limit(): void
    {
        $observer = $this->geo(730020, 4000090);
        $rows = GuidanceAreaPoints::forObserver($observer['lng'], $observer['lat'], 0, $observer);
        $ids = array_column($rows, 'guidance_point_id');
        $this->assertCount(106, $ids);
        $this->assertContains(501, $ids);
        foreach ([502,503,504,505] as $excluded) {
            $this->assertNotContains($excluded, $ids);
        }
        $this->assertGreaterThan(400, collect($rows)->firstWhere('guidance_point_id', 501)->distance_m);

        $next = $this->geo(730020, 4000105);
        $this->assertSame([502], array_column(GuidanceAreaPoints::forObserver($observer['lng'], $observer['lat'], 0, $next), 'guidance_point_id'));
        $this->assertSame([], GuidanceAreaPoints::forObserver($observer['lng'], $observer['lat'], 0, $this->geo(729900, 4000090)));
        $this->assertSame([503], array_column(GuidanceAreaPoints::forObserver($observer['lng'], $observer['lat'], -1, $observer), 'guidance_point_id'));
    }

    public function test_http_lookup_shows_far_aligned_photo_and_never_uses_the_neighbor_as_fallback(): void
    {
        DB::statement('CREATE TEMP TABLE guidance_point_images (id bigint, point_id bigint, image_key text,
            image_url text, sort_order integer DEFAULT 1, view_orientation text, azimuth_deg numeric,
            fov_deg numeric DEFAULT 60, caption text, attrs jsonb) ON COMMIT DROP');
        DB::statement("INSERT INTO guidance_point_images (id,point_id,image_key,azimuth_deg) VALUES
            (101,501,'guidance/east.jpg',60), (102,501,'guidance/west.jpg',240),
            (103,502,'guidance/neighbor.jpg',60)");
        // This integration suite runs against the baseline before timing migrations.
        DB::statement('CREATE TEMP TABLE routing_timing_settings (
            singleton boolean PRIMARY KEY, navigation_policy jsonb NOT NULL
        ) ON COMMIT DROP');
        DB::table('routing_timing_settings')->insert(['singleton' => true, 'navigation_policy' => '{}']);
        $geo = $this->geo(730020, 4000090);
        $url = '/api/v1/landmark-view-image?' . http_build_query([
            'geo' => $geo, 'scope_geo' => $geo, 'floor' => 0, 'heading' => 90,
            'source' => 'guidance_points', 'fov' => 60, 'max_distance' => 250,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('guidance_point_id', 501)->assertJsonPath('image.id', 101)
            ->assertJsonPath('local_north_offset_deg', 49)->assertJsonPath('image_angle_diff_deg', 19);

        // A saved rotation is effective on the next lookup, even with a previous-image hint.
        $setOffset = static fn (int $angle) => DB::table('routing_timing_settings')->where('singleton', true)
            ->update(['navigation_policy' => json_encode(['_options' => ['guidance_local_north_offset_deg' => $angle]])]);
        $setOffset(80);
        $this->getJson($url . '&previous_image_id=101')->assertOk()->assertJsonPath('status', 'NO_MATCH');
        $setOffset(30);
        $this->getJson($url)->assertOk()->assertJsonPath('image.id', 101)
            ->assertJsonPath('local_north_offset_deg', 30)->assertJsonPath('image_angle_diff_deg', 0);

        DB::delete('DELETE FROM guidance_point_images WHERE id = 101');
        // The aligned neighbor is closer and now directly ahead on the other side of the polygon.
        DB::update('UPDATE guidance_points SET geom = ST_SetSRID(ST_MakePoint(730050,4000101),32640) WHERE id = 502');
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'NO_MATCH')->assertJsonPath('image', null);
    }

    public function test_only_complete_configured_groups_share_members(): void
    {
        $observer = $this->geo(730020, 4000090);
        $lookup = fn () => array_column(GuidanceAreaPoints::forObserver($observer['lng'], $observer['lat'], 0, $observer), 'guidance_point_id');
        config(['area_endpoints.groups' => [['area_ids' => [1,2], 'floor' => 0, 'area_type' => 'courtyard']]]);
        $this->assertContains(502, $lookup());
        $this->assertNotContains(504, $lookup());
        DB::statement("UPDATE areas SET attrs = '{\"access_policy\":{\"public_access\":false}}' WHERE id = 2");
        $this->assertNotContains(502, $lookup());
    }
}
