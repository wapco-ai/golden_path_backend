<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminAuth;
use App\Jobs\RebuildDoorGraphJob;
use App\Services\ConnectorService;
use App\Services\MultiFloorRoutingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MultiFloorConnectorTest extends TestCase
{
    private array $areas = [];
    private array $accessPoints = [];
    private array $point;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'pgsql') $this->markTestSkipped('Requires isolated PostgreSQL/PostGIS database.');
        config(['app.jwt_secret' => str_repeat('test-only-', 8)]);
        Queue::fake();
        DB::beginTransaction();
        DB::table('routing_floors')->insertOrIgnore(['floor'=>1,'label'=>'طبقه ۱','sort_order'=>1]);
        foreach ([-1,0,1] as $floor) {
            $row = DB::selectOne("INSERT INTO areas(geom,area_type,floor) VALUES (
              ST_Multi(ST_GeomFromText('POLYGON((500000 4000000,500020 4000000,500020 4000020,500000 4000020,500000 4000000))',32640)),
              'courtyard',?) RETURNING id", [$floor]);
            $this->areas[$floor] = $row->id;
            $this->accessPoints[$floor] = DB::selectOne("WITH d AS (
                INSERT INTO doors(geom, from_area, floor)
                VALUES (ST_GeomFromText('LINESTRING(500005 4000004,500005 4000006)',32640), ?, ?)
                RETURNING id, from_area, floor
            )
            INSERT INTO door_access_points(door_id, geom, floor, from_area, needs_review)
            SELECT id, ST_SetSRID(ST_MakePoint(500005,4000005),32640), floor, from_area, false FROM d RETURNING id",
                [$row->id, $floor])->id;
        }
        $point = DB::selectOne('SELECT ST_X(g) AS lon,ST_Y(g) AS lat FROM (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(500005,4000005),32640),4326) g) p');
        $this->point = ['lat'=>(float)$point->lat,'lon'=>(float)$point->lon];
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');
    }

    public function test_walkable_snapshot_checks_live_access_and_direction(): void
    {
        $other = DB::scalar('INSERT INTO areas(geom,area_type,floor) SELECT geom,area_type,floor FROM areas WHERE id=? RETURNING id', [$this->areas[0]]);
        $access = DB::table('door_access_points')->where('id', $this->accessPoints[0]);
        $door = DB::table('doors')->where('id', $access->value('door_id'));
        $door->update(['to_area' => $other, 'bidirectional' => false, 'is_open' => true]);
        $access->update(['to_area' => $other]);
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');
        $url = '/api/v1/routing/walkable-areas?floor=0&gender=both&mode=walk&snapshot=test';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'areas')->assertJsonCount(1, 'doors')
            ->assertJsonPath('doors.0.accessId', $this->accessPoints[0])
            ->assertJsonPath('doors.0.fromAreaId', $this->areas[0])
            ->assertJsonPath('doors.0.toAreaId', $other)
            ->assertJsonPath('doors.0.bidirectional', false)
            ->assertJsonMissingPath('doors.0.offline');

        config(['walking_access.offline_seconds' => 10800, 'walking_access.live_only_doors' => []]);
        $v1 = $url.'&protocol=walk-v1';
        $first = $this->getJson($v1)->assertOk()->assertJsonPath('doors.0.offline', true)
            ->assertJsonPath('doors.0.bidirectional', false)->assertJsonMissingPath('doors.0.point')->json();
        $this->assertSame(10800000, $first['expiresAt'] - $first['issuedAt']);
        $this->assertSame(hash('sha256', $first['layout']), $first['layoutVersion']);
        $layout = json_decode($first['layout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $layout['areas']);
        $this->assertSame($this->accessPoints[0], $layout['points'][0][0]);
        $this->assertCount(2, $layout['points'][0][1]);
        $conditional = $v1.'&layoutVersion='.$first['layoutVersion'].'&accessVersion='.$first['accessVersion'];
        $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)
            ->assertJsonPath('accessVersion', $first['accessVersion'])->assertJsonPath('doors', null);
        $door->update(['bidirectional' => true]);
        $updated = $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)
            ->assertJsonPath('doors.0.bidirectional', true)->assertJsonPath('doors.0.offline', true)->json();
        $conditional = $v1.'&layoutVersion='.$updated['layoutVersion'].'&accessVersion='.$updated['accessVersion'];
        config(['walking_access.live_only_doors' => [$first['doors'][0]['doorId']]]);
        $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)
            ->assertJsonPath('doors.0.offline', false);
        config(['walking_access.live_only_doors' => [], 'walking_access.offline_seconds' => 0]);
        $disabled = $this->getJson($conditional)->assertOk()->json();
        $this->assertSame($disabled['issuedAt'], $disabled['expiresAt']);
        config(['walking_access.offline_seconds' => 10800]);
        $restriction = DB::scalar("INSERT INTO access_time_restrictions(entity_table,entity_id,all_hours,specific_date)
            VALUES ('doors',?,true,current_date+7) RETURNING id", [$first['doors'][0]['doorId']]);
        $this->getJson($conditional)->assertOk()->assertJsonPath('doors.0.offline', false);
        DB::table('access_time_restrictions')->where('id', $restriction)->delete();
        $this->getJson($conditional)->assertOk()->assertJsonPath('doors', null);
        DB::insert("INSERT INTO temp_block_areas_live(floor,geom,valid_from,valid_to)
            SELECT floor, ST_Buffer(geom,1), now()+interval '1 hour', now()+interval '2 hours'
            FROM door_access_points WHERE id=?", [$this->accessPoints[0]]);
        $this->getJson($conditional)->assertOk()->assertJsonPath('doors.0.offline', false);
        $door->update(['is_open' => false]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'doors');
        $this->getJson($conditional)->assertOk()->assertJsonCount(0, 'doors');
    }

    public function test_walkable_offline_grants_follow_walking_mode_and_horizontal_connections(): void
    {
        $other = DB::scalar('INSERT INTO areas(geom,area_type,floor) SELECT geom,area_type,floor FROM areas WHERE id=? RETURNING id', [$this->areas[0]]);
        $access = DB::table('door_access_points')->where('id', $this->accessPoints[0]);
        $doorId = (int) $access->value('door_id');
        $door = DB::table('doors')->where('id', $doorId);
        $door->update(['to_area' => $other, 'bidirectional' => false, 'is_open' => true]);
        $access->update(['to_area' => $other]);
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');

        config(['walking_access.offline_seconds' => 10800, 'walking_access.live_only_doors' => []]);
        $url = '/api/v1/routing/walkable-areas?floor=0&gender=both&mode=walk&snapshot=test&protocol=walk-v1';
        $grant = function (bool $offline) use ($url): void {
            $this->getJson($url)->assertOk()->assertJsonCount(1, 'doors')
                ->assertJsonPath('doors.0.accessId', $this->accessPoints[0])
                ->assertJsonPath('doors.0.offline', $offline);
        };
        $grant(true);
        foreach ([
            ['doors', $doorId, '{van}', true],
            ['areas', $other, '{wheelchair,van}', true],
            ['doors', $doorId, '{}', true],
            ['doors', $doorId, '{walk}', false],
            ['areas', $other, '{walk,wheelchair}', false],
        ] as [$table, $id, $modes, $offline]) {
            $restriction = DB::scalar("INSERT INTO admin_restrictions
                (target_table,target_id,restrict_type,modes,starts_at,ends_at)
                VALUES (?,?, 'close', ?::text[], now()+interval '1 hour', now()+interval '2 hours')
                RETURNING id", [$table, $id, $modes]);
            $grant($offline);
            DB::table('admin_restrictions')->where('id', $restriction)->delete();
        }
        foreach (['{van}' => true, '{walk}' => false] as $modes => $offline) {
            $restriction = DB::scalar("INSERT INTO admin_restrictions
                (floor,geom,restrict_type,modes,starts_at,ends_at)
                SELECT floor, ST_Multi(ST_Buffer(geom,1)), 'close', ?::text[],
                    now()+interval '1 hour', now()+interval '2 hours'
                FROM door_access_points WHERE id=? RETURNING id", [$modes, $this->accessPoints[0]]);
            $grant($offline);
            DB::table('admin_restrictions')->where('id', $restriction)->delete();
        }
        // Default modes include walking; the lease cannot outlive this known restriction.
        $restriction = DB::scalar("INSERT INTO admin_restrictions
            (target_table,target_id,starts_at,ends_at)
            VALUES ('doors',?,now()+interval '1 hour',now()+interval '2 hours')
            RETURNING id", [$doorId]);
        $grant(false);
        DB::table('admin_restrictions')->where('id', $restriction)->delete();

        $door->update(['attrs' => json_encode(['operational' => ['place_function' => 'connection']])]);
        $grant(true);
        foreach (['offline_access' => false, 'sensitive' => true, 'public_access' => false] as $key => $value) {
            $door->update(['attrs' => json_encode([
                'operational' => ['place_function' => 'connection'],
                'access_policy' => [$key => $value],
            ])]);
            $response = $this->getJson($url)->assertOk()->json();
            // The live policy may omit a private grant; it must never issue an offline one.
            $this->assertFalse(collect($response['doors'])->contains(fn ($d) => $d['offline']));
        }
        foreach (['stair', 'ramp', 'elevator', 'escalator'] as $kind) {
            $door->update(['attrs' => json_encode(['operational' => ['place_function' => $kind]])]);
            $response = $this->getJson($url)->assertOk()->json();
            $this->assertFalse(collect($response['doors'])->contains(fn ($d) => $d['offline']));
        }
        $door->update(['attrs' => json_encode(['operational' => ['place_function' => 'connection']])]);
        $grant(true);

        // A generic connector is also called "connection", but links distinct floors.
        $connector = DB::table('routing_connectors')->insertGetId(['kind' => 'connection']);
        foreach ([0, 1] as $position => $floor) {
            $stopDoor = DB::table('door_access_points')->where('id', $this->accessPoints[$floor])->value('door_id');
            DB::table('routing_connector_stops')->insert([
                'connector_id' => $connector, 'door_id' => $stopDoor, 'access_id' => $this->accessPoints[$floor],
                'area_id' => $this->areas[$floor], 'floor' => $floor, 'position' => $position, 'travel_seconds' => 30,
            ]);
        }
        $response = $this->getJson($url)->assertOk()->json();
        $this->assertFalse(collect($response['doors'])->contains(fn ($d) => $d['offline']));
    }

    public function test_walkable_snapshot_subtracts_only_intersecting_excluded_areas(): void
    {
        $other = DB::scalar('INSERT INTO areas(geom,area_type,floor) SELECT geom,area_type,floor FROM areas WHERE id=? RETURNING id', [$this->areas[0]]);
        $access = DB::table('door_access_points')->where('id', $this->accessPoints[0]);
        $doorId = (int) $access->value('door_id');
        DB::table('doors')->where('id', $doorId)->update(['to_area' => $other, 'bidirectional' => false, 'is_open' => true]);
        $access->update(['to_area' => $other]);
        // Two overlapping private polygons, one disjoint polygon on this floor,
        // and a private polygon covering the access point on a different floor.
        foreach ([
            [0, 'POLYGON((500010 4000010,500016 4000010,500016 4000016,500010 4000016,500010 4000010))'],
            [0, 'POLYGON((500013 4000013,500019 4000013,500019 4000019,500013 4000019,500013 4000013))'],
            [0, 'POLYGON((500030 4000030,500040 4000030,500040 4000040,500030 4000040,500030 4000030))'],
            [1, 'POLYGON((500000 4000000,500020 4000000,500020 4000020,500000 4000020,500000 4000000))'],
        ] as [$floor, $wkt]) {
            DB::insert("INSERT INTO areas(geom,area_type,floor,attrs)
                VALUES (ST_Multi(ST_GeomFromText(?,32640)), 'courtyard', ?, ?::jsonb)",
                [$wkt, $floor, json_encode(['access_policy' => ['public_access' => false]])]);
        }
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');

        config(['walking_access.offline_seconds' => 10800, 'walking_access.live_only_doors' => []]);
        $url = '/api/v1/routing/walkable-areas?floor=0&gender=both&mode=walk&snapshot=test&protocol=walk-v1';
        $first = $this->getJson($url)->assertOk()->assertJsonCount(1, 'doors')
            ->assertJsonPath('doors.0.accessId', $this->accessPoints[0])
            ->assertJsonPath('doors.0.floor', 0)
            ->assertJsonPath('doors.0.fromAreaId', $this->areas[0])
            ->assertJsonPath('doors.0.toAreaId', $other)
            ->assertJsonPath('doors.0.bidirectional', false)
            ->assertJsonPath('doors.0.offline', true)->json();
        $layout = json_decode($first['layout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing([$this->areas[0], $other], array_column($layout['areas'], 'areaId'));
        $this->assertSame(hash('sha256', $first['layout']), $first['layoutVersion']);

        // The hole is the union of the two overlapping private polygons, not
        // their independently subtracted areas. Compare exact API geometries.
        $expected = 'POLYGON((500000 4000000,500020 4000000,500020 4000020,500000 4000020,500000 4000000),'
            .'(500010 4000010,500016 4000010,500016 4000013,500019 4000013,500019 4000019,500013 4000019,500013 4000016,500010 4000016,500010 4000010))';
        foreach ($layout['areas'] as $area) {
            unset($area['areaId']);
            $same = DB::scalar('SELECT ST_Equals(ST_GeomFromGeoJSON(?),
                ST_GeomFromGeoJSON(ST_AsGeoJSON(ST_Transform(ST_GeomFromText(?,32640),4326),9)))',
                [json_encode($area), $expected]);
            $this->assertTrue($same);
        }
        $conditional = $url.'&layoutVersion='.$first['layoutVersion'].'&accessVersion='.$first['accessVersion'];
        for ($i = 0; $i < 2; $i++) {
            $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)
                ->assertJsonPath('layoutVersion', $first['layoutVersion'])
                ->assertJsonPath('accessVersion', $first['accessVersion'])
                ->assertJsonPath('doors', null);
        }

        // A scheduled policy change affects the grant without changing layout.
        $restriction = DB::scalar("INSERT INTO access_time_restrictions(entity_table,entity_id,all_hours,specific_date)
            VALUES ('doors',?,true,current_date+7) RETURNING id", [$doorId]);
        $changed = $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)
            ->assertJsonPath('doors.0.accessId', $this->accessPoints[0])->assertJsonPath('doors.0.offline', false)->json();
        $this->assertNotSame($first['accessVersion'], $changed['accessVersion']);
        $this->assertSame($first['layoutVersion'], $changed['layoutVersion']);
        DB::table('access_time_restrictions')->where('id', $restriction)->delete();
        $this->getJson($conditional)->assertOk()->assertJsonPath('layout', null)->assertJsonPath('doors', null);
    }

    public function test_walk_shortens_only_the_visible_part_of_a_shared_access_detour(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/dar-walk.json'), true);
        $area = $this->areas[0];
        DB::update('UPDATE areas SET geom=ST_Multi(ST_Transform(ST_GeomFromGeoJSON(?),32640)) WHERE id=?',
            [json_encode($fixture['area']), $area]);
        $other = DB::scalar("INSERT INTO areas(geom,area_type,floor)
            SELECT ST_Translate(geom,200,0),area_type,floor FROM areas WHERE id=? RETURNING id", [$area]);
        DB::table('door_access_points')->where('id',$this->accessPoints[0])->update(['to_area'=>$other]);
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');
        $edges = [];
        foreach (['incoming'=>19.14524631,'outgoing'=>65.81846154] as $key=>$length) {
            $i = count($edges);
            $edges[] = (object) [
                'from_node'=>$i+1, 'to_node'=>$i+2, 'path_id'=>1, 'from_floor'=>0, 'to_floor'=>0,
                'walk_area'=>$area, 'clearance_m'=>0.1, 'distance_m'=>$length, 'duration_s'=>$length/1.2,
                'geometry_json'=>json_encode(['type'=>'LineString','coordinates'=>$fixture[$key]]),
                'to_point'=>json_encode(['type'=>'Point','coordinates'=>end($fixture[$key])]),
            ];
        }
        $optimizer = new \App\Services\WalkingEdgeShortcuts();
        $result = $optimizer->apply($edges, 'male');
        $this->assertCount(1, $result);
        $line = json_decode($result[0]->geometry_json, true)['coordinates'];
        $this->assertSame([...array_slice($fixture['incoming'],0,3), ...array_slice($fixture['outgoing'],2)], $line);
        $this->assertEqualsWithDelta(84.008, $result[0]->distance_m, .001);
        $this->assertEqualsWithDelta(84.008/1.2, $result[0]->duration_s, .001);
        $this->assertSame(3, $result[0]->to_node);

        $reverse = [];
        foreach (array_reverse($edges) as $original) {
            $edge = clone $original;
            $edge->from_node = $original->to_node;
            $edge->to_node = $original->from_node;
            $coords = array_reverse(json_decode($original->geometry_json, true)['coordinates']);
            $edge->geometry_json = json_encode(['type'=>'LineString','coordinates'=>$coords]);
            $edge->to_point = json_encode(['type'=>'Point','coordinates'=>end($coords)]);
            $reverse[] = $edge;
        }
        $back = $optimizer->apply($reverse, 'male');
        $this->assertCount(1, $back);
        $this->assertSame(array_reverse($line), json_decode($back[0]->geometry_json, true)['coordinates']);
        $this->assertEqualsWithDelta($result[0]->distance_m, $back[0]->distance_m, .001);

        // Distinct alternatives and genuine transitions must not be combined.
        $edges[1]->clearance_m = 5;
        $this->assertSame($edges, $optimizer->apply($edges, 'male'));
        $edges[1]->clearance_m = 0.1;
        $edges[1]->path_id = 2;
        $this->assertSame($edges, $optimizer->apply($edges, 'male'));
        $edges[1]->path_id = 1;
        $edges[1]->walk_area = null;
        $this->assertSame($edges, $optimizer->apply($edges, 'male'));
        $edges[1]->walk_area = $area;
        // A private overlap blocks every chord across the junction.
        DB::insert("INSERT INTO areas(geom,area_type,floor,is_closed)
            SELECT geom,area_type,floor,true FROM areas WHERE id=?", [$area]);
        $this->assertSame($edges, $optimizer->apply($edges, 'male'));
    }

    protected function tearDown(): void
    {
        if (isset($this->point)) DB::rollBack();
        parent::tearDown();
    }

    private function payload(string $kind = 'elevator'): array
    {
        return ['kind'=>$kind,'direction'=>'both','wait_seconds'=>20,
            'info'=>['basic_info'=>['title'=>['fa'=>'آسانسور آزمایشی','en'=>'Test lift'],'description'=>''],
                'operational'=>['status'=>'active','place_function'=>$kind,
                    'transport_modes'=>$kind==='stair'?['walk']:['walk','wheelchair'],'gender_access'=>['both']],
                'time_restrictions'=>[],'prayer_restrictions'=>[]],
            'stops'=>array_map(fn ($floor)=>['floor'=>$floor,'travel_seconds'=>8,'access_id'=>$this->accessPoints[$floor]],[-1,0,1])];
    }

    private function create(array $payload = []): array
    {
        $this->withoutMiddleware([AdminAuth::class, \App\Http\Middleware\AdminSectionAccess::class]);
        return $this->postJson('/api/v1/admin/connectors',$payload ?: $this->payload())->assertCreated()->json();
    }

    private function rebuild(): void
    {
        foreach ([-1,0,1] as $floor) DB::select('SELECT fn_build_routing_nodes(?::smallint)',[$floor]);
        DB::statement("UPDATE doors SET attrs=jsonb_set(attrs,'{graph}', '{\"status\":\"ready\"}')");
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');
    }

    private function route(int $from = -1, int $to = 1, string $mode = 'walk'): array
    {
        return app(MultiFloorRoutingService::class)->route('both',$mode,$from,$to,$this->point,$this->point,'fa',0);
    }

    public function test_admin_auth_is_required(): void
    {
        $this->postJson('/api/v1/admin/connectors',$this->payload())->assertUnauthorized();
    }

    public function test_three_stop_lift_resolves_areas_and_is_shared_from_every_stop(): void
    {
        $doorCount = DB::table('doors')->count();
        $accessCount = DB::table('door_access_points')->count();
        $c=$this->create();
        $this->assertCount(3,$c['stops']);
        $this->assertSame($doorCount, DB::table('doors')->count());
        $this->assertSame($accessCount, DB::table('door_access_points')->count());
        foreach ($c['stops'] as $stop) {
            $this->assertSame($this->areas[$stop['floor']],$stop['area_id']);
            $this->assertSame($this->accessPoints[$stop['floor']], $stop['access_id']);
            $this->getJson('/api/v1/doors/'.$stop['door_id'].'/info')->assertOk()->assertJsonPath('connector.id',$c['id']);
        }
        $this->assertSame('NO_PATH',$this->route()['status']); // queued nodes are never active
        $this->rebuild();
        $r=$this->route();
        $this->assertSame('OK',$r['status']);
        $transfers=array_values(array_filter($r['steps'],fn($s)=>$s['type']==='stepChangeFloor'));
        $this->assertCount(1,$transfers);
        $this->assertSame(-1,$transfers[0]['fromFloor']);
        $this->assertSame(1,$transfers[0]['toFloor']);
        $this->assertSame('از آسانسور آزمایشی به طبقهٔ 1 بروید.', $transfers[0]['instruction']);
        $this->assertSame(36.0,$transfers[0]['duration_s']);
        $this->assertNull($r['segments'][1]['geometry']);
        $arrival = $r['steps'][count($r['steps'])-1];
        $this->assertSame('stepArriveDestination',$arrival['type']);
        $this->assertSame(1,$arrival['routeM']);
        $this->assertSame(1,$arrival['floor']);
        $this->assertSame(count($r['segments'])-1,$arrival['segmentId']);

        $groundRoute = $this->route(-1, 0);
        $groundTransfers = array_values(array_filter($groundRoute['steps'], fn ($step) => $step['type'] === 'stepChangeFloor'));
        $this->assertCount(1, $groundTransfers);
        $this->assertSame(0, $groundTransfers[0]['toFloor']);
        $this->assertSame('از آسانسور آزمایشی به طبقه همکف بروید.', $groundTransfers[0]['instruction']);
        $this->assertSame($groundTransfers[0]['instruction'], $groundRoute['segments'][$groundTransfers[0]['segmentId']]['steps'][0]['instruction']);
    }

    public function test_rebuilding_node_ids_preserves_linkage_and_identical_xy_stays_on_distinct_floors(): void
    {
        $this->create(); $this->rebuild();
        $old=DB::table('routing_nodes')->pluck('id')->all();
        $this->rebuild();
        $this->assertEmpty(array_intersect($old,DB::table('routing_nodes')->pluck('id')->all()));
        $this->assertSame('OK',$this->route()['status']);
        $this->assertSame('OK',$this->route(1,-1,'wheelchair')['status']);
    }

    public function test_stairs_use_adjacent_landings_and_directional_times(): void
    {
        $p=$this->payload('stair'); $p['direction']='forward';
        $this->create($p); $this->rebuild();
        $r=$this->route();
        $this->assertCount(2,array_filter($r['steps'],fn($s)=>$s['type']==='stepChangeFloor'));
        $this->assertSame('NO_PATH',$this->route(1,-1)['status']);
        $this->assertSame('NO_PATH',$this->route(-1,1,'wheelchair')['status']);
    }

    public function test_queued_single_sided_escalator_stops_rebuild_and_route_downstairs(): void
    {
        $payload = $this->payload('escalator');
        $payload['direction'] = 'forward';
        $payload['info']['operational']['transport_modes'] = ['walk'];
        $payload['stops'] = [$payload['stops'][1], $payload['stops'][0]];
        $connector = $this->create($payload);

        foreach ([0, -1] as $floor) {
            // Each landing needs a nearby walkable graph node in the same area.
            DB::statement("WITH peer AS (
                INSERT INTO doors(geom, from_area, floor)
                VALUES (ST_GeomFromText('LINESTRING(500010 4000004,500010 4000006)',32640), ?, ?)
                RETURNING id, from_area, floor
            )
            INSERT INTO door_access_points(door_id, geom, floor, from_area, needs_review)
            SELECT id, ST_SetSRID(ST_MakePoint(500010,4000005),32640), floor, from_area, false FROM peer",
                [$this->areas[$floor], $floor]);
            DB::select('SELECT fn_build_routing_nodes(?::smallint)', [$floor]);
        }
        DB::statement('REFRESH MATERIALIZED VIEW mv_area_door_stats');

        $this->assertSame('NO_PATH', $this->route(0, -1)['status']);
        foreach ($connector['stops'] as $stop) {
            (new RebuildDoorGraphJob($stop['door_id']))->handle();
            // Production jobs commit separately, dropping this scratch table after each job.
            DB::statement('DROP TABLE IF EXISTS pg_temp.tmp_door_affected_areas');
            $this->assertSame('ready', DB::table('doors')->where('id', $stop['door_id'])->value('attrs->graph->status'));
        }

        $route = $this->route(0, -1);
        $this->assertSame('OK', $route['status']);
        $transfers = array_values(array_filter($route['steps'], fn ($step) => $step['type'] === 'stepChangeFloor'));
        $this->assertCount(1, $transfers);
        $this->assertSame($connector['id'], $transfers[0]['connectorId']);
        $this->assertSame('escalator', $transfers[0]['connectorType']);
        $this->assertSame(0, $transfers[0]['fromFloor']);
        $this->assertSame(-1, $transfers[0]['toFloor']);
        $this->assertSame('NO_PATH', $this->route(-1, 0)['status']);
    }

    public function test_wait_is_not_repeated_at_a_closed_intermediate_lift_stop(): void
    {
        $c=$this->create(); $this->rebuild();
        DB::table('doors')->where('id',$c['stops'][1]['door_id'])->update(['is_open'=>false]);
        $this->assertSame('OK',$this->route()['status']);
        $this->assertSame('NO_PATH',$this->route(-1,0)['status']);
    }

    public function test_stale_edit_does_not_overwrite_and_invalid_last_stop_rolls_back_all_writes(): void
    {
        $c=$this->create(); $p=$this->payload();
        $p['version']=0;
        $this->putJson('/api/v1/admin/connectors/'.$c['id'],$p)->assertUnprocessable();
        $p['version']=$c['version']+1;
        $this->putJson('/api/v1/admin/connectors/'.$c['id'],$p)->assertStatus(409);
        $before=DB::table('doors')->count();
        $p['version']=$c['version']; $p['stops'][2]['access_id']=PHP_INT_MAX;
        $this->putJson('/api/v1/admin/connectors/'.$c['id'], $p)->assertUnprocessable()
            ->assertJsonValidationErrors('stops.2.access_id');
        $this->assertSame($before,DB::table('doors')->count());
        $this->assertSame(1,DB::table('routing_connectors')->count());
        $this->assertSame($c['version'], DB::table('routing_connectors')->where('id', $c['id'])->value('version'));
    }

    public function test_floor_mismatch_and_wheelchair_on_stairs_are_rejected(): void
    {
        $this->withoutMiddleware([AdminAuth::class, \App\Http\Middleware\AdminSectionAccess::class]);
        $p=$this->payload('stair');
        $p['info']['operational']['transport_modes']=['walk','wheelchair'];
        $this->postJson('/api/v1/admin/connectors',$p)->assertUnprocessable()
            ->assertJsonValidationErrors('info.operational.transport_modes');
        $p=$this->payload(); $p['stops'][0]['access_id']=$this->accessPoints[1];
        array_pop($p['stops']);
        $this->postJson('/api/v1/admin/connectors',$p)->assertUnprocessable()
            ->assertJsonValidationErrors('stops.0.access_id');
    }

    public function test_ambiguous_area_requires_explicit_valid_candidate(): void
    {
        $second = DB::selectOne('INSERT INTO areas(geom,area_type,floor) SELECT geom,area_type,floor FROM areas WHERE id=? RETURNING id', [$this->areas[0]]);
        DB::table('door_access_points')->where('id', $this->accessPoints[0])->update(['to_area' => $second->id]);
        $this->withoutMiddleware([AdminAuth::class, \App\Http\Middleware\AdminSectionAccess::class]);
        $this->postJson('/api/v1/admin/connectors',$this->payload())->assertUnprocessable()->assertJsonValidationErrors('stops.1.area_id');
        $p=$this->payload(); $p['stops'][1]['area_id']=$this->areas[0];
        $this->create($p);
    }

    public function test_coordinate_only_stops_are_rejected_without_creating_doors(): void
    {
        $this->withoutMiddleware([AdminAuth::class, \App\Http\Middleware\AdminSectionAccess::class]);
        $before = DB::table('doors')->count();
        $payload = $this->payload();
        $payload['stops'][1] = ['floor' => 0] + $this->point;
        $this->getJson('/api/v1/admin/connectors/candidates?'.http_build_query($payload['stops'][1]))
            ->assertUnprocessable()->assertJsonValidationErrors('access_id');
        $this->postJson('/api/v1/admin/connectors', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('stops.1.access_id');
        $this->assertSame($before, DB::table('doors')->count());
        $this->assertSame(0, DB::table('routing_connectors')->count());
    }

    public function test_removing_a_stop_disables_the_connector(): void
    {
        $c=$this->create(); $this->rebuild();
        DB::table('routing_connector_stops')->where('id',$c['stops'][1]['id'])->delete();
        $this->assertSame('NO_PATH',$this->route()['status']);
    }
    public function test_shared_update_reuses_portals_and_syncs_metadata_and_directional_costs(): void
    {
        $c=$this->create();
        $before=DB::table('doors')->count();
        $p=$this->payload('ramp'); $p['version']=$c['version']; $p['stops']=$c['stops'];
        $p['info']['basic_info']['title']['fa']='رمپ مشترک';
        $p['stops'][0]['reverse_seconds']=12; $p['stops'][1]['reverse_seconds']=13;
        $updated=$this->putJson('/api/v1/admin/connectors/'.$c['id'],$p)->assertOk()->json();
        $this->assertSame($before,DB::table('doors')->count());
        $this->assertSame($c['version']+1,$updated['version']);
        foreach ($updated['stops'] as $stop) {
            $this->getJson('/api/v1/doors/'.$stop['door_id'].'/info')->assertOk()
                ->assertJsonPath('basic_info.title.fa','رمپ مشترک')->assertJsonPath('connector.kind','ramp');
            $this->putJson('/api/v1/doors/'.$stop['door_id'].'/move',['x'=>500005,'y'=>4000005])->assertStatus(409);
            $this->putJson('/api/v1/doors/'.$stop['door_id'].'/info',$p['info'])->assertStatus(409);
        }
        $this->rebuild();
        $reverse=$this->route(1,-1,'wheelchair');
        $this->assertSame('OK',$reverse['status']);
        $this->assertEqualsWithDelta(25,array_sum(array_column($reverse['segments'],'duration_s')),0.01);
        $this->assertEqualsWithDelta(16,array_sum(array_column($this->route()['segments'],'duration_s')),0.01);
    }

    public function test_real_queue_job_keeps_dap_geometry_and_generates_usable_routes(): void
    {
        $c=$this->create();
        foreach ($c['stops'] as $stop) {
            DB::statement('UPDATE doors SET geom=ST_Translate(geom,500,500) WHERE id=?',[$stop['door_id']]);
            (new \App\Jobs\RebuildDoorGraphJob($stop['door_id']))->handle();
            // The historical job uses transaction-scoped scratch tables; production jobs commit separately.
            DB::statement('DROP TABLE IF EXISTS tmp_door_affected_areas');
        }
        $this->assertSame('OK',$this->route()['status']);
        $bad=DB::scalar("SELECT count(*) FROM routing_nodes rn JOIN door_access_points dap ON dap.id=rn.ref_id
            WHERE rn.ref_table='door_access_points' AND ST_Distance(rn.geom,dap.geom)>1");
        $this->assertSame(0,(int)$bad);
    }

    public function test_same_floor_route_and_http_floor_validation(): void
    {
        $this->create(); $this->rebuild();
        $destination=DB::selectOne('SELECT ST_X(g) lon, ST_Y(g) lat FROM (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(500015,4000015),32640),4326) g) p');
        $body=['origin'=>$this->point+['floor'=>0,'type'=>'coordinate'], 'destination'=>(array)$destination+['floor'=>0,'type'=>'coordinate'], 'mode'=>'walk','gender'=>'both'];
        $r=$this->postJson('/api/v1/routing/route',$body)->assertOk()->json();
        $this->assertFalse($r['multifloor']);
        $this->assertSame('LineString',$r['geo']['geometry']['type']);
        $this->assertGreaterThan(14,$r['distanceMeters']);
        $arrival = $r['steps'][count($r['steps'])-1];
        $this->assertSame('stepArriveDestination',$arrival['type']);
        $this->assertSame(1,$arrival['routeM']);
        $this->assertSame(0,$arrival['floor']);
        $body['destination']['floor']=9;
        $this->postJson('/api/v1/routing/route',$body)->assertUnprocessable();
        $body['destination']['floor']=1;
        $this->postJson('/api/v1/routing/route',$body)->assertOk()->assertJsonPath('multifloor',true);
    }

    public function test_inactive_connector_and_closed_stair_landing_have_no_route(): void
    {
        $p=$this->payload('stair');
        $c=$this->create($p); $this->rebuild();
        DB::table('doors')->where('id',$c['stops'][1]['door_id'])->update(['is_open'=>false]);
        $this->assertSame('NO_PATH',$this->route()['status']);
        DB::table('doors')->where('id',$c['stops'][1]['door_id'])->update(['is_open'=>true]);
        DB::table('routing_connectors')->where('id',$c['id'])->update(['is_active'=>false]);
        $this->assertSame('NO_PATH',$this->route()['status']);
    }

    public function test_ordinary_door_routes_between_areas_and_respects_one_way_and_closure(): void
    {
        $c=$this->create();
        $next=DB::selectOne("INSERT INTO areas(geom,area_type,floor)
          SELECT ST_Translate(geom,20,0),area_type,floor FROM areas WHERE id=? RETURNING id",[$this->areas[0]])->id;
        $door=DB::selectOne("WITH d AS (
          INSERT INTO doors(geom,from_area,to_area,floor,bidirectional)
          VALUES(ST_GeomFromText('LINESTRING(500020 4000004,500020 4000006)',32640),?,?,0,false) RETURNING id
        ) INSERT INTO door_access_points(door_id,geom,floor,from_area,to_area,needs_review)
          SELECT id,ST_SetSRID(ST_MakePoint(500020,4000005),32640),0,?,?,false FROM d RETURNING door_id",
          [$this->areas[0],$next,$this->areas[0],$next])->door_id;
        $this->rebuild();
        (new RebuildDoorGraphJob($door))->handle();
        $destination=DB::selectOne('SELECT ST_X(g) lon, ST_Y(g) lat FROM (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(500030,4000005),32640),4326) g) p');
        $service=app(MultiFloorRoutingService::class);
        $r=$service->route('both','walk',0,0,$this->point,(array)$destination,'fa',0);
        $this->assertSame('OK',$r['status']);
        $this->assertNotEmpty(array_filter($r['steps'],fn($s)=>$s['type']==='stepPassDoor'));
        $nearDoor = DB::selectOne('SELECT ST_X(g) lon, ST_Y(g) lat FROM (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(500018,4000005),32640),4326) g) p');
        $short = $service->route('both', 'walk', 0, 0, (array)$nearDoor, (array)$destination, 'fa', 0);
        $this->assertSame('OK', $short['status']);
        $this->assertEmpty(array_filter($short['steps'], fn ($s) => $s['type'] === 'stepPassDoor'));
        $passages = $short['geo']['properties']['doorPassages'];
        $this->assertCount(1, $passages);
        $this->assertSame($door, $passages[0]['doorId']);
        $this->assertSame($this->areas[0], $passages[0]['fromAreaId']);
        $this->assertSame($next, $passages[0]['toAreaId']);
        $this->assertSame(0, $passages[0]['segmentId']);
        $this->assertSame(0, $passages[0]['floor']);
        $this->assertSame('NO_PATH',$service->route('both','walk',0,0,(array)$destination,$this->point,'fa',0)['status']);
        DB::table('doors')->where('id',$door)->update(['is_open'=>false]);
        $this->assertSame('NO_PATH',$service->route('both','walk',0,0,$this->point,(array)$destination,'fa',0)['status']);
    }

    public function test_entire_stair_can_become_shared_connection_without_losing_floor_links_or_dap_geometry(): void
    {
        // Generic single-floor points remain ordinary doors, not mandatory two-stop connectors.
        $this->assertNotContains('connection', ConnectorService::KINDS);

        $stair = $this->create($this->payload('stair'));
        $this->rebuild();
        $beforeRoute = $this->route();
        $this->assertSame('OK', $beforeRoute['status']);
        $this->assertCount(2, array_filter($beforeRoute['steps'], fn ($s) => $s['type'] === 'stepChangeFloor'));

        $beforeStops = array_map(fn ($s) => [
            'floor' => $s['floor'], 'door_id' => $s['door_id'],
            'access_id' => $s['access_id'], 'area_id' => $s['area_id'],
        ], $stair['stops']);
        $accessIds = array_column($beforeStops, 'access_id');
        $beforeGeometry = DB::table('door_access_points')->whereIn('id', $accessIds)
            ->orderBy('id')->select('id')->selectRaw("encode(ST_AsEWKB(geom),'hex') AS geom_hex")->get()->toArray();
        $beforeDoorCount = DB::table('doors')->count();

        $payload = $this->payload('stair'); // Keep walk-only access and the same stop durations.
        $payload['kind'] = 'connection';
        $payload['info']['operational']['place_function'] = 'connection';
        $payload['info']['basic_info']['title']['fa'] = 'نقطه اتصال چندطبقه';
        $payload['version'] = $stair['version'];
        $payload['stops'] = $stair['stops'];

        $updated = $this->putJson('/api/v1/admin/connectors/'.$stair['id'], $payload)
            ->assertOk()->json();

        $this->assertSame($stair['id'], $updated['id']);
        $this->assertSame('connection', $updated['kind']);
        $this->assertSame($stair['version'] + 1, $updated['version']);
        $afterStops = array_map(fn ($s) => [
            'floor' => $s['floor'], 'door_id' => $s['door_id'],
            'access_id' => $s['access_id'], 'area_id' => $s['area_id'],
        ], $updated['stops']);
        $this->assertSame($beforeStops, $afterStops);
        $this->assertSame($beforeDoorCount, DB::table('doors')->count());
        $this->assertEquals($beforeGeometry, DB::table('door_access_points')->whereIn('id', $accessIds)
            ->orderBy('id')->select('id')->selectRaw("encode(ST_AsEWKB(geom),'hex') AS geom_hex")->get()->toArray());

        foreach ($updated['stops'] as $stop) {
            $this->getJson('/api/v1/doors/'.$stop['door_id'].'/info')->assertOk()
                ->assertJsonPath('connector.id', $stair['id'])
                ->assertJsonPath('connector.kind', 'connection')
                ->assertJsonPath('operational.place_function', 'connection')
                ->assertJsonPath('operational.transport_modes', ['walk']);
        }

        // Rebuilding is required before a newly edited connector becomes available.
        $this->assertSame('NO_PATH', $this->route()['status']);
        $this->rebuild();
        $afterRoute = $this->route();
        $this->assertSame('OK', $afterRoute['status']);
        $transfers = array_values(array_filter($afterRoute['steps'], fn ($s) => $s['type'] === 'stepChangeFloor'));
        $this->assertCount(2, $transfers); // A generic connector links adjacent landings, unlike an elevator.
        $this->assertSame([-1, 0], array_column($transfers, 'fromFloor'));
        $this->assertSame([0, 1], array_column($transfers, 'toFloor'));
        $this->assertSame(['connection', 'connection'], array_column($transfers, 'connectorType'));
        $this->assertSame('NO_PATH', $this->route(-1, 1, 'wheelchair')['status']);
    }

}
