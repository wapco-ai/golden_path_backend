<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WalkableAreasController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'floor' => 'required|integer|min:-32768|max:32767',
            'gender' => 'required|in:male,female,both',
            'mode' => 'required|in:walk',
            'snapshot' => 'required|string|max:40',
            'protocol' => 'sometimes|in:walk-v1',
            'layoutVersion' => 'sometimes|string|regex:/^[a-f0-9]{64}$/D',
            'accessVersion' => 'sometimes|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        $floor = (int) $data['floor'];
        if (!DB::table('routing_floors')->where('floor', $floor)->exists()) {
            throw ValidationException::withMessages(['floor' => 'Invalid routing floor.']);
        }

        // Match nearby-origin restrictions: effective access is evaluated at
        // request time, also subtract excluded overlapping subareas. Keep each
        // permitted area separate so touching polygons do not imply a door.
        $issued = (int) floor(microtime(true) * 1000);
        $ttl = min(10800, max(0, (int) config('walking_access.offline_seconds', 10800)));
        $rows = DB::select(<<<'SQL'
            WITH scheduled AS MATERIALIZED (
                SELECT entity_table::text AS kind, entity_id AS id FROM access_time_restrictions
                UNION SELECT entity_table::text, entity_id FROM access_prayer_restrictions
                UNION SELECT target_table::text, target_id FROM admin_restrictions
                    WHERE is_active AND (ends_at IS NULL OR ends_at >= now())
                      AND starts_at <= now() + interval '3 hours'
                      AND (modes IS NULL OR 'walk'=ANY(modes))
            ), blocks AS MATERIALIZED (
                SELECT floor, geom FROM temp_block_areas_live
                WHERE is_active AND (valid_to IS NULL OR valid_to >= now())
                  AND valid_from <= now() + interval '3 hours'
                UNION ALL
                SELECT floor, geom FROM admin_restrictions
                WHERE is_active AND geom IS NOT NULL AND (ends_at IS NULL OR ends_at >= now())
                  AND starts_at <= now() + interval '3 hours'
                  AND (modes IS NULL OR 'walk'=ANY(modes))
            ), allowed AS MATERIALIZED (
                SELECT a.id FROM fn_allowed_areas(now(), CAST(? AS gender_enum), ?, CAST(? AS smallint)) a
                WHERE a.is_allowed
                  AND a.attrs #>> '{access_policy,public_access}' IS DISTINCT FROM 'false'
            ), excluded AS MATERIALIZED (
                SELECT z.id
                FROM areas z WHERE z.floor = ?
                  AND NOT EXISTS (SELECT 1 FROM allowed a WHERE a.id=z.id)
            ), legal AS (
                SELECT a.id, ST_CollectionExtract(
                    CASE WHEN e.geom IS NULL THEN a.geom
                    ELSE ST_Difference(a.geom, e.geom) END, 3) AS geom
                FROM areas a JOIN allowed p ON p.id=a.id
                -- Only excluded polygons intersecting this area can affect its difference.
                CROSS JOIN LATERAL (
                    SELECT ST_UnaryUnion(ST_Collect(z.geom)) AS geom
                    FROM areas z JOIN excluded x ON x.id=z.id
                    WHERE z.floor=a.floor AND z.geom && a.geom AND ST_Intersects(z.geom,a.geom)
                ) e
                WHERE a.floor = ?
            )
            SELECT 'area' AS kind, (ST_AsGeoJSON(ST_Transform(geom, 4326), 9)::jsonb
                || jsonb_build_object('areaId', id)) AS payload
            FROM legal WHERE NOT ST_IsEmpty(geom)
            UNION ALL
            SELECT 'door', jsonb_build_object(
                'doorId', d.id, 'accessId', p.id, 'floor', d.floor,
                'fromAreaId', d.from_area, 'toAreaId', d.to_area,
                'bidirectional', d.bidirectional,
                'offline', (
                    door.is_open
                    -- A horizontal connection is a normal passage, not a vertical connector stop.
                    AND (COALESCE(door.attrs #>> '{operational,place_function}', 'door') = 'door'
                        OR (door.attrs #>> '{operational,place_function}' = 'connection' AND NOT EXISTS (
                            SELECT 1 FROM routing_connector_stops s WHERE s.door_id=d.id
                        )))
                    AND COALESCE(door.attrs #>> '{access_policy,public_access}', 'true') = 'true'
                    AND COALESCE(door.attrs #>> '{access_policy,offline_access}', 'true') = 'true'
                    AND COALESCE(door.attrs #>> '{access_policy,sensitive}', 'false') = 'false'
                    AND NOT EXISTS (
                        SELECT 1 FROM scheduled s
                        WHERE (s.kind='doors' AND s.id=d.id)
                           OR (s.kind='areas' AND s.id IN (d.from_area,d.to_area))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM areas a
                        WHERE a.id IN (d.from_area,d.to_area)
                          AND (a.attrs #>> '{access_policy,offline_access}' = 'false'
                            OR a.attrs #>> '{access_policy,sensitive}' = 'true')
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM blocks t
                        WHERE (t.floor IS NULL OR t.floor=d.floor)
                          AND (ST_Intersects(t.geom,src.geom) OR ST_Intersects(t.geom,dst.geom)
                            OR ST_DWithin(t.geom,p.geom,0.75))
                    )
                ),
                'point', ST_AsGeoJSON(ST_Transform(p.geom, 4326), 9)::jsonb->'coordinates'
            )
            FROM fn_allowed_doors(now(), CAST(? AS gender_enum), ?, CAST(? AS smallint)) d
            JOIN doors door ON door.id=d.id AND door.floor=d.floor
            JOIN door_access_points p ON p.door_id=d.id AND p.floor=d.floor
                AND p.from_area=d.from_area AND p.to_area=d.to_area
            JOIN legal src ON src.id=d.from_area
            JOIN legal dst ON dst.id=d.to_area
            WHERE d.is_allowed AND d.is_open AND p.needs_review IS FALSE
              AND d.from_area <> d.to_area
              AND ST_DWithin(src.geom, p.geom, 0.75) AND ST_DWithin(dst.geom, p.geom, 0.75)
            SQL, [$data['gender'], $data['mode'], $floor, $floor, $floor,
                $data['gender'], $data['mode'], $floor]);

        $snapshot = ['area' => [], 'door' => []];
        foreach ($rows as $row) {
            $snapshot[$row->kind][] = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        }

        if (($data['protocol'] ?? null) === 'walk-v1') {
            // Recompute access on every refresh. A matching version confirms
            // the entire effective set, including directions and offline flags.
            usort($snapshot['area'], static fn ($a, $b) => $a['areaId'] <=> $b['areaId']);
            usort($snapshot['door'], static fn ($a, $b) => $a['accessId'] <=> $b['accessId']);
            $points = [];
            $sensitive = array_map('intval', (array) config('walking_access.live_only_doors', []));
            foreach ($snapshot['door'] as &$grant) {
                $points[] = [$grant['accessId'], $grant['point']];
                unset($grant['point']);
                if (in_array((int) $grant['doorId'], $sensitive, true)) $grant['offline'] = false;
            }
            unset($grant);
            $layout = json_encode(['areas' => $snapshot['area'], 'points' => $points], JSON_THROW_ON_ERROR);
            $version = hash('sha256', $layout);
            $accessVersion = hash('sha256', json_encode(
                [$version, $floor, $data['gender'], $snapshot['door']], JSON_THROW_ON_ERROR
            ));
            $sameLayout = ($data['layoutVersion'] ?? null) === $version;
            return response()->json([
                'protocol' => 'walk-v1', 'floor' => $floor, 'gender' => $data['gender'],
                'mode' => 'walk', 'snapshot' => $data['snapshot'],
                'issuedAt' => $issued, 'expiresAt' => $issued + $ttl * 1000,
                'layoutVersion' => $version,
                'layout' => $sameLayout ? null : $layout,
                'accessVersion' => $accessVersion,
                'doors' => $sameLayout && ($data['accessVersion'] ?? null) === $accessVersion
                    ? null : $snapshot['door'],
            ])->header('Cache-Control', 'private, no-store');
        }

        foreach ($snapshot['door'] as &$grant) unset($grant['offline']);
        unset($grant);
        return response()->json([
            'floor' => $floor,
            'gender' => $data['gender'],
            'snapshot' => $data['snapshot'],
            'areas' => $snapshot['area'],
            'doors' => $snapshot['door'],
        ])->header('Cache-Control', 'private, no-store');
    }
}
