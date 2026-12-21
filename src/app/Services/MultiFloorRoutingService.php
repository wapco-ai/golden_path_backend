<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MultiFloorRoutingService
{
    private const APPROACH_EDGES = 'fn_restricted_door_edges(now(),?::gender_enum,?::text,?::smallint,?::smallint,
        ST_Transform(ST_SetSRID(ST_MakePoint(?::float8,?::float8),4326),32640),?::bigint,
        ARRAY(SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb)),?::bigint)';

    private function approachBindings(string $gender, string $mode, int $originFloor, int $floor, array $origin, array $ids, ?int $accessId): array
    {
        return [$gender, $mode, $originFloor, $floor, $origin['lon'], $origin['lat'], $origin['node'] ?? null,
            json_encode(array_values($ids), JSON_THROW_ON_ERROR), $accessId];
    }

    public function reachableEntrances(string $gender, string $mode, int $originFloor, int $floor, array $origin, array $ids): array
    {
        $bindings = $this->approachBindings($gender, $mode, $originFloor, $floor, $origin, $ids, null);
        $rows = DB::select('SELECT access_id FROM '.self::APPROACH_EDGES, $bindings);
        return array_map(fn ($row) => (int) $row->access_id, $rows);
    }

    public function route(string $gender, string $mode, int $originFloor, int $destinationFloor, array $origin, array $destination, string $lang, int $alternatives, bool $allowNearbyDestination = false, ?string $destinationName = null): array
    {
        return DB::transaction(function () use ($gender, $mode, $originFloor, $destinationFloor, $origin, $destination, $lang, $alternatives, $allowNearbyDestination, $destinationName) {
            // Only the route transaction. Leave nested transactions owned by other callers alone.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET LOCAL jit = off');
            }
            $endpointArguments = 'now(), ?::gender_enum, ?::text, ?::smallint, ?::smallint,
                ST_Transform(ST_SetSRID(ST_MakePoint(?::float8,?::float8),4326),32640),
                ST_Transform(ST_SetSRID(ST_MakePoint(?::float8,?::float8),4326),32640)';
            $bindings = [$gender, $mode, $originFloor, $destinationFloor, $origin['lon'], $origin['lat'], $destination['lon'], $destination['lat']];
            $originNode = $origin['node'] ?? null;
            if (isset($destination['approachAreaId'])) {
                $bindings = $this->approachBindings($gender, $mode, $originFloor, $destinationFloor, $origin,
                    [$destination['approachAreaId']], $destination['accessId']);
                $rows = isset($destination['localEntrance']) ? [$destination['localEntrance']] : $this->selectEdges($mode, $gender, self::APPROACH_EDGES, $bindings);
                if (!$rows) {
                    $rows = app(PublicEntranceApproach::class)->find($origin, $originFloor, $destinationFloor,
                        [$destination['approachAreaId']], $destination['accessId'], $mode, $gender);
                }
                if (!$rows) return ['status' => 'NO_PATH', 'steps' => [], 'alternatives' => []];
                $route = $this->assemble($rows, $mode, $lang);
                $last = array_key_last($route['steps']);
                $route['steps'][$last]['instruction'] = match ($lang) {
                    'en' => 'You have reached the outside of the selected entrance.',
                    'ar' => 'وصلت إلى الجانب الخارجي للمدخل المحدد.',
                    'ur' => 'آپ منتخب دروازے کے باہر پہنچ گئے ہیں۔',
                    default => 'به مقابل ورودی انتخاب‌شده رسیدید.',
                };
                $first = json_decode($rows[0]->from_point, true)['coordinates'];
                if (abs($first[0] - $origin['lon']) > 1e-7 || abs($first[1] - $origin['lat']) > 1e-7) {
                    $route['geo']['properties']['nearbyOrigin'] = [
                        'coordinates' => [$first[1], $first[0]], 'floor' => $originFloor,
                        'label' => (new RouteEndpointLabelService())->find($first[1], $first[0], $originFloor, $lang, $rows[0]->edge_id),
                    ];
                }
                $route['geo']['properties']['entranceApproach'] = [
                    'areaId' => $destination['approachAreaId'], 'accessId' => $destination['accessId'],
                ];
                $route['alternatives'] = [];
                return $route;
            }
            if (isset($destination['privateAreaId'])) {
                $rows = $this->selectEdges($mode, $gender,
                    "fn_route_private_area_edges(now(), ?::gender_enum, ?::text, ?::smallint, ?::smallint,
                        ST_Transform(ST_SetSRID(ST_MakePoint(?::float8,?::float8),4326),32640), ?::bigint, ?::bigint)",
                    [$gender, $mode, $originFloor, $destinationFloor, $origin['lon'], $origin['lat'], $destination['privateAreaId'], $originNode]
                );

                if (!$rows) {
                    $local = app(PublicEntranceApproach::class)->find($origin, $originFloor, $destinationFloor,
                        [$destination['privateAreaId']], null, $mode, $gender);
                    if ($local) $rows = [$local[0]];
                }
                return $rows ? $this->privateAreaRoute($rows, $mode, $lang, $destinationName) : [
                    'status' => 'NO_PATH',
                    'message' => 'مسیر قابل‌دسترسی تا نزدیکی این محدوده پیدا نشد.',
                    'steps' => [],
                    'alternatives' => [],
                ];
            }
            $destinationNode = $destination['node'] ?? null;
            $explicitDoor = $originNode !== null || $destinationNode !== null;
            $allowNearbyDestination = $allowNearbyDestination && !$explicitDoor;
            $privateOrigin = $allowNearbyDestination && DB::scalar("SELECT EXISTS (
                SELECT 1 FROM areas a WHERE a.floor=?::smallint
                    AND a.attrs #>> '{access_policy,public_access}'='false'
                    AND ST_Contains(a.geom, ST_Transform(ST_SetSRID(ST_MakePoint(?::float8,?::float8),4326),32640))
            )", [$originFloor, $origin['lon'], $origin['lat']]);
            // A missing result means use the original dispatch (including special surfaces).
            // A row with a null ID means the existing point test rejected that endpoint.
            $schema = '';
            $skipExact = $skipNearbyDestination = $privateOrigin;
            if (!$explicitDoor && !$privateOrigin && DB::transactionLevel() === 1) {
                $areas = DB::selectOne("SELECT * FROM gp_a123.prepare($endpointArguments)", $bindings);
                if ($areas !== null) {
                    $schema = 'gp_a123.';
                    $skipNearbyDestination = $areas->origin_id === null;
                    $skipExact = $skipNearbyDestination || $areas->destination_id === null;
                    $endpointArguments = "?::bigint, ?::bigint, $endpointArguments";
                    array_unshift($bindings, $areas->origin_id, $areas->destination_id);
                }
            }
            $exactArguments = $explicitDoor ? "$endpointArguments, ?::int, ?::bigint, ?::bigint" : "$endpointArguments, ?::int";
            $exactBindings = [...$bindings, $alternatives + 1];
            if ($explicitDoor) {
                array_push($exactBindings, $originNode, $destinationNode);
            }
            $rows = $skipExact ? [] : $this->selectEdges($mode, $gender, "{$schema}fn_route_multifloor_edges($exactArguments)", $exactBindings);
            if (!$rows && $allowNearbyDestination) {
                $nearbyArguments = $endpointArguments;
                $nearbyBindings = $bindings;
                if ($alternatives > 0) {
                    $nearbyArguments .= ', ?::int';
                    $nearbyBindings[] = $alternatives + 1;
                }
                $nearbyRows = $skipNearbyDestination ? [] : $this->selectEdges($mode, $gender, "{$schema}fn_route_nearby_edges($nearbyArguments)", $nearbyBindings);
                $nearbyOrigin = !$nearbyRows;
                if ($nearbyOrigin) {
                    $nearbyRows = $this->selectEdges($mode, $gender, "{$schema}fn_route_nearby_origin_edges($nearbyArguments)", $nearbyBindings);
                }
                if ($nearbyRows) {
                    $nearbyDestination = !$nearbyOrigin || $nearbyRows[0]->nearby_destination;
                    $routes = [];
                    foreach (collect($nearbyRows)->groupBy('path_id') as $path) {
                        $routes[] = $this->nearbyRoute($path->all(), $mode, $lang, $nearbyOrigin, $nearbyDestination, $destinationName);
                    }
                    $main = array_shift($routes);
                    $main['alternatives'] = $routes;
                    return $main;
                }
            }
            if (!$rows) return ['status' => 'NO_PATH', 'message' => 'هیچ مسیر قابل دسترسی بین طبقات انتخاب‌شده یافت نشد.', 'steps' => [], 'alternatives' => []];
            $routes = [];
            foreach (collect($rows)->groupBy('path_id') as $path) $routes[] = $this->assemble($path->all(), $mode, $lang);
            $main = array_shift($routes);
            $main['alternatives'] = $routes;
            return $main;
        });
    }

    private function nearbyRoute(array $edges, string $mode, string $lang, bool $nearbyOrigin, bool $nearbyDestination, ?string $destinationName): array
    {
        $route = $this->assemble($edges, $mode, $lang);
        $labels = new RouteEndpointLabelService();
        if ($nearbyOrigin) {
            $firstEdge = $edges[0];
            [$lon, $lat] = json_decode($firstEdge->from_point, true)['coordinates'];
            $route['geo']['properties']['nearbyOrigin'] = [
                'coordinates' => [$lat, $lon],
                'floor' => (int) $firstEdge->from_floor,
                'label' => $labels->find($lat, $lon, $firstEdge->from_floor, $lang, $firstEdge->edge_id),
            ];
            if ($route['steps'][0]['type'] === 'stepStart') {
                $route['steps'][0]['instruction'] = match ($lang) {
                    'en' => 'Start at the marked point near your selected origin.',
                    'ar' => 'ابدأ من النقطة المحددة قرب نقطة انطلاقك.',
                    'ur' => 'اپنے منتخب مقام کے قریب نشان زدہ نقطے سے شروع کریں۔',
                    default => 'مسیر را از نقطهٔ مشخص‌شده در نزدیکی مبدأ شروع کنید.',
                };
            }
        }
        if ($nearbyDestination) {
            $lastStep = array_key_last($route['steps']);
            $step = $route['steps'][$lastStep];
            $lastEdge = $edges[array_key_last($edges)];
            $route['steps'][$lastStep]['instruction'] = $this->nearbyArrivalInstruction($lang, $destinationName);
            $route['geo']['properties']['nearbyDestination'] = [
                'coordinates' => [$step['coord']['lat'], $step['coord']['lon']],
                'floor' => $step['floor'],
                'label' => $labels->find($step['coord']['lat'], $step['coord']['lon'], $step['floor'], $lang, $lastEdge->edge_id),
            ];
        }
        return $route;
    }

    private function selectEdges(string $mode, string $gender, string $functionCall, array $bindings): array
    {
        $rows = DB::select("
            SELECT route_edges.*, stair.src AS stair_lower_node, stair.attrs->>'stair_id' AS stair_id,
                CASE WHEN n1.area_id=n2.area_id THEN n1.area_id END AS walk_area,
                leg.attrs->>'clearance_m' AS clearance_m
            FROM $functionCall AS route_edges
            LEFT JOIN routing_edges_static AS stair
                ON stair.id = route_edges.edge_id
                AND stair.attrs->>'edge_type' = 'same_floor_stair'
                AND route_edges.from_node IN (stair.src, stair.dst)
                AND (route_edges.to_node IN (stair.src, stair.dst) OR route_edges.to_node < -2)
            LEFT JOIN routing_edges_static leg ON leg.id=route_edges.edge_id
                AND leg.attrs->>'edge_type'='intra_area' AND leg.door_id IS NULL
                AND leg.attrs->>'clearance_m' IS NOT NULL AND NOT jsonb_exists(leg.attrs,'one_sided_access_id')
                AND route_edges.connector_id IS NULL AND route_edges.door_id IS NULL
                AND leg.floor=route_edges.from_floor AND leg.floor=route_edges.to_floor
                AND route_edges.from_node IN (leg.src,leg.dst) AND route_edges.to_node IN (leg.src,leg.dst)
            LEFT JOIN routing_nodes n1 ON n1.id=leg.src AND n1.floor=leg.floor
            LEFT JOIN routing_nodes n2 ON n2.id=leg.dst AND n2.floor=leg.floor
            ORDER BY route_edges.path_id, route_edges.path_seq
        ", $bindings);
        return $mode === 'walk' ? (new WalkingEdgeShortcuts())->apply($rows, $gender) : $rows;
    }

    private function privateAreaRoute(array $rows, string $mode, string $lang, ?string $destinationName): array
    {
        $route = $this->assemble($rows, $mode, $lang);
        $last = array_key_last($route['steps']);
        $step = $route['steps'][$last];
        $edge = $rows[array_key_last($rows)];
        $atConnection = $edge->terminal_kind === 'connection';
        $route['steps'][$last]['instruction'] = $atConnection ? match ($lang) {
            'en' => 'You have reached the access point for '.($destinationName ?: 'the private area').'.',
            'ar' => 'وصلت إلى نقطة الاتصال بـ'.($destinationName ?: 'المنطقة الخاصة').'.',
            'ur' => 'آپ '.($destinationName ?: 'نجی علاقے').' کے رسائی مقام پر پہنچ گئے ہیں۔',
            default => 'به نقطهٔ اتصال '.($destinationName ?: 'محدودهٔ خصوصی').' رسیدید.',
        } : $this->nearbyArrivalInstruction($lang, $destinationName);
        $route['geo']['properties']['nearbyDestination'] = [
            'coordinates' => [$step['coord']['lat'], $step['coord']['lon']],
            'floor' => $step['floor'],
            'kind' => $edge->terminal_kind,
            'label' => (new RouteEndpointLabelService())->find(
                $step['coord']['lat'], $step['coord']['lon'], $step['floor'], $lang, $edge->edge_id
            ),
        ];
        $route['alternatives'] = [];

        return $route;
    }

    private function nearbyArrivalInstruction(string $lang, ?string $destinationName): string
    {
        return match ($lang) {
            'en' => 'You have reached the closest accessible point to '.($destinationName ?: 'your destination').'.',
            'ar' => 'وصلت إلى أقرب نقطة متاحة من '.($destinationName ?: 'وجهتك').'.',
            'ur' => 'آپ '.($destinationName ?: 'اپنی منزل').' کے قریب ترین قابلِ رسائی مقام پر پہنچ گئے ہیں۔',
            default => 'به نزدیک‌ترین نقطهٔ قابل‌دسترسی به '.($destinationName ?: 'مقصد').' رسیدید.',
        };
    }

    private function assemble(array $edges, string $mode, string $lang): array
    {
        $segments = []; $walk = []; $steps = []; $sahns = []; $doorPassages = null;
        $flush = function () use (&$walk, &$segments, &$steps, &$sahns, &$doorPassages, $mode, $lang) {
            if (!$walk) return;
            $coordinates = []; $pathEdges = []; $stairSteps = [];
            $distance = array_sum(array_column($walk, 'distance_m'));
            $walkedDistance = 0.0;
            foreach ($walk as $edge) {
                $points = json_decode($edge->geometry_json, true)['coordinates'];
                foreach ($points as $point) {
                    if (!$coordinates || end($coordinates) !== $point) $coordinates[] = $point;
                }
                $pathEdges[] = ['seq'=>count($pathEdges)+1,'edgeId'=>$edge->edge_id,'doorId'=>$edge->door_id,
                    'fromNode'=>$edge->from_node,'toNode'=>$edge->to_node];
                if ($edge->stair_id !== null && $distance > 0) {
                    $stairSteps[] = $this->stairStep($edge, $points, $walkedDistance, $distance, $lang);
                }
                $walkedDistance += (float) $edge->distance_m;
            }
            if (count($coordinates) === 1) $coordinates[] = $coordinates[0];
            $geom = ['type'=>'LineString','coordinates'=>$coordinates];
            $floor = (int) $walk[0]->from_floor;
            $row = DB::selectOne("SELECT fn_build_route_json(ST_Transform(ST_SetSRID(ST_GeomFromGeoJSON(?),4326),32640),?::smallint,?::text,?::lang_enum,'computed',?::jsonb) AS data",
                [json_encode($geom),$floor,$mode,$lang,json_encode($pathEdges)]);
            $built = json_decode($row->data, true);
            $segmentId = count($segments);
            if ($mode === 'walk' && isset($built['doorPassages'])) {
                $doorPassages ??= [];
                foreach ($built['doorPassages'] as $passage) {
                    $doorPassages[] = [...$passage, 'floor' => $floor, 'segmentId' => $segmentId];
                }
            }
            $duration = array_sum(array_column($walk, 'duration_s'));
            $builtSteps = array_merge($built['steps'] ?? [], $stairSteps);
            if ($stairSteps) {
                usort($builtSteps, fn ($a, $b) => $a['routeM'] <=> $b['routeM']);
            }
            $segmentSteps = array_values(array_filter(
                $builtSteps,
                fn ($step) => ($step['type'] ?? '') !== 'stepArriveDestination'
            ));
            $elapsed = $this->elapsedAtSteps($segmentSteps, $walk, $distance, $duration);
            foreach ($segmentSteps as $index => &$step) {
                $step['floor'] = $floor; $step['segmentId'] = $segmentId;
                $step['elapsed_s'] = $elapsed[$index];
                $spanDuration = max(0.0, ($elapsed[$index + 1] ?? $duration) - $elapsed[$index]);
                if ($step['type'] === 'stepUseStairs') {
                    $step['end_elapsed_s'] = min($duration, $step['elapsed_s'] + $step['duration_s']);
                    $step['span_duration_s'] = $spanDuration;
                } else {
                    $step['duration_s'] = $spanDuration;
                }
                $steps[] = $step;
            }
            unset($step);
            $segments[] = ['id'=>$segmentId,'kind'=>'walk','floor'=>$floor,'geometry'=>$geom,
                'distance_m'=>$distance,'duration_s'=>$duration,'steps'=>$segmentSteps];
            $sahns = array_merge($sahns, $built['sahns'] ?? []);
            $walk = [];
        };
        foreach ($edges as $edge) {
            if ($edge->connector_id === null) { $walk[] = $edge; continue; }
            $flush();
            $connector = DB::table('routing_connectors')->find($edge->connector_id);
            $info = json_decode($connector->info, true);
            $title = data_get($info, "basic_info.title.$lang") ?: data_get($info, 'basic_info.title.fa', '');
            $from = json_decode($edge->from_point, true)['coordinates'];
            $to = json_decode($edge->to_point, true)['coordinates'];
            $fromFloor = (int) $edge->from_floor; $toFloor = (int) $edge->to_floor;
            $segmentId = count($segments);
            $instruction = $this->floorChangeInstruction($lang, $title, $toFloor);
            $step = ['type'=>'stepChangeFloor','title'=>$title,'instruction'=>$instruction,
                'coord'=>['lat'=>$from[1],'lon'=>$from[0]],'endCoord'=>['lat'=>$to[1],'lon'=>$to[0]],
                'floor'=>$fromFloor,'fromFloor'=>$fromFloor,'toFloor'=>$toFloor,
                'connectorId'=>(int)$edge->connector_id,'connectorType'=>$edge->connector_kind,
                'segmentId'=>$segmentId,'duration_s'=>(float)$edge->duration_s,'distance_m'=>0];
            $steps[] = $step;
            $segments[] = ['id'=>$segmentId,'kind'=>$edge->connector_kind,'floor'=>$fromFloor,
                'fromFloor'=>$fromFloor,'toFloor'=>$toFloor,'connectorId'=>(int)$edge->connector_id,
                'fromPoint'=>$from,'toPoint'=>$to,'geometry'=>null,'duration_s'=>(float)$edge->duration_s,
                'distance_m'=>0,'steps'=>[$step]];
        }
        $flush();
        $end = json_decode(end($edges)->to_point, true)['coordinates'];
        $steps[] = ['type'=>'stepArriveDestination','title'=>'','coord'=>['lat'=>$end[1],'lon'=>$end[0]],
            'floor'=>(int)end($edges)->to_floor,'segmentId'=>count($segments)-1,'routeM'=>1,
            'elapsed_s'=>(float)end($segments)['duration_s'],'duration_s'=>0];
        foreach ($steps as $i => &$step) $step['stepOrder'] = $i + 1;
        unset($step);
        $distance = array_sum(array_column($segments,'distance_m'));
        $duration = array_sum(array_column($segments,'duration_s'));
        $lines = array_values(array_map(fn ($s) => $s['geometry']['coordinates'], array_filter($segments, fn ($s) => $s['kind']==='walk')));
        $multifloor = count(array_filter($segments, fn ($s) => $s['kind']!=='walk')) > 0;
        return ['status'=>'OK','source'=>'computed','distanceMeters'=>$distance,'estimatedMinutes'=>$duration/60,
            'duration_s'=>$duration,
            'steps'=>$steps,'sahns'=>$sahns,'segments'=>$segments,'multifloor'=>$multifloor,
            'geo'=>['type'=>'Feature','geometry'=>['type'=>$multifloor ? 'MultiLineString' : 'LineString','coordinates'=>$multifloor ? $lines : ($lines[0] ?? [])],
                'properties'=>['segments'=>$segments,'multifloor'=>$multifloor,'distanceMeters'=>$distance,'durationSeconds'=>$duration,
                    ...($doorPassages === null ? [] : ['doorPassages' => $doorPassages])]]];
    }

    private function floorChangeInstruction(string $lang, string $title, int $toFloor): string
    {
        if ($toFloor === 0) {
            return match ($lang) {
                'en' => "Take {$title} to the ground floor.",
                'ar' => "استخدم {$title} إلى الطابق الأرضي.",
                'ur' => "{$title} سے گراؤنڈ فلور پر جائیں۔",
                default => "از {$title} به طبقه همکف بروید.",
            };
        }

        return match ($lang) {
            'en' => "Take {$title} to floor {$toFloor}.",
            'ar' => "استخدم {$title} إلى الطابق {$toFloor}.",
            'ur' => "{$title} سے منزل {$toFloor} پر جائیں۔",
            default => "از {$title} به طبقهٔ {$toFloor} بروید.",
        };
    }

    private function elapsedAtSteps(array $steps, array $edges, float $distance, float $duration): array
    {
        $elapsed = [];
        $edgeIndex = 0;
        $edgeStart = 0.0;
        $elapsedBeforeEdge = 0.0;

        // Route measures are relative to this walk segment. Interpolate only within
        // each edge so separately timed stairs keep their own travel time.
        foreach ($steps as $step) {
            $measure = min(1.0, max(0.0, (float) ($step['routeM'] ?? 0)));
            if ($measure >= 1.0 && $distance > 0) {
                $elapsed[] = $duration;
                continue;
            }

            $target = $measure * $distance;
            while (isset($edges[$edgeIndex])) {
                $edge = $edges[$edgeIndex];
                $length = (float) $edge->distance_m;
                if ($length > 0 && $target <= $edgeStart + $length) {
                    break;
                }
                $edgeStart += $length;
                $elapsedBeforeEdge += (float) $edge->duration_s;
                $edgeIndex++;
            }

            $elapsed[] = isset($edges[$edgeIndex])
                ? $elapsedBeforeEdge + ($target - $edgeStart) / $length * (float) $edge->duration_s
                : $duration;
        }

        return $elapsed;
    }

    private function stairStep(object $edge, array $points, float $walkedDistance, float $distance, string $lang): array
    {
        $up = (int) $edge->from_node === (int) $edge->stair_lower_node;
        $instruction = match ($lang) {
            'en' => $up ? 'Go up the stairs.' : 'Go down the stairs.',
            'ar' => $up ? 'اصعد الدرج.' : 'انزل الدرج.',
            'ur' => $up ? 'سیڑھیوں سے اوپر جائیں۔' : 'سیڑھیوں سے نیچے جائیں۔',
            default => $up ? 'از پله‌ها بالا بروید.' : 'از پله‌ها پایین بروید.',
        };
        [$fromLon, $fromLat] = $points[0];
        [$toLon, $toLat] = end($points);

        return [
            'type' => 'stepUseStairs',
            'title' => $instruction,
            'instruction' => $instruction,
            'coord' => ['lat' => $fromLat, 'lon' => $fromLon],
            'endCoord' => ['lat' => $toLat, 'lon' => $toLon],
            'routeM' => $walkedDistance / $distance,
            'endRouteM' => min(1.0, ($walkedDistance + $edge->distance_m) / $distance),
            'edgeId' => (int) $edge->edge_id,
            'stairId' => (int) $edge->stair_id,
            'stairDirection' => $up ? 'up' : 'down',
            'distance_m' => (float) $edge->distance_m,
            'duration_s' => (float) $edge->duration_s,
        ];
    }
}
