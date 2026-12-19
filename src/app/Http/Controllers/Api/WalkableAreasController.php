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
        ]);
        $floor = (int) $data['floor'];
        if (!DB::table('routing_floors')->where('floor', $floor)->exists()) {
            throw ValidationException::withMessages(['floor' => 'Invalid routing floor.']);
        }

        // Match nearby-origin restrictions: effective access is evaluated at
        // request time, also subtract excluded overlapping subareas. Keep each
        // permitted area separate so touching polygons do not imply a door.
        $rows = DB::select(<<<'SQL'
            WITH allowed AS MATERIALIZED (
                SELECT a.id FROM fn_allowed_areas(now(), CAST(? AS gender_enum), ?, CAST(? AS smallint)) a
                WHERE a.is_allowed
                  AND a.attrs #>> '{access_policy,public_access}' IS DISTINCT FROM 'false'
            ), excluded AS MATERIALIZED (
                SELECT ST_UnaryUnion(ST_Collect(z.geom)) AS geom
                FROM areas z WHERE z.floor = ?
                  AND NOT EXISTS (SELECT 1 FROM allowed a WHERE a.id=z.id)
            ), legal AS (
                SELECT a.id, ST_CollectionExtract(
                    CASE WHEN e.geom IS NULL THEN a.geom
                    ELSE ST_Difference(a.geom, e.geom) END, 3) AS geom
                FROM areas a JOIN allowed p ON p.id=a.id CROSS JOIN excluded e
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
                'point', ST_AsGeoJSON(ST_Transform(p.geom, 4326), 9)::jsonb->'coordinates'
            )
            FROM fn_allowed_doors(now(), CAST(? AS gender_enum), ?, CAST(? AS smallint)) d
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

        return response()->json([
            'floor' => $floor,
            'gender' => $data['gender'],
            'snapshot' => $data['snapshot'],
            'areas' => $snapshot['area'],
            'doors' => $snapshot['door'],
        ])->header('Cache-Control', 'private, no-store');
    }
}
