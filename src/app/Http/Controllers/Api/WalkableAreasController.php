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
                SELECT ST_CollectionExtract(
                    CASE WHEN e.geom IS NULL THEN a.geom
                    ELSE ST_Difference(a.geom, e.geom) END, 3) AS geom
                FROM areas a JOIN allowed p ON p.id=a.id CROSS JOIN excluded e
                WHERE a.floor = ?
            )
            SELECT ST_AsGeoJSON(ST_Transform(geom, 4326), 9) AS geometry
            FROM legal WHERE NOT ST_IsEmpty(geom)
            SQL, [$data['gender'], $data['mode'], $floor, $floor, $floor]);

        return response()->json([
            'floor' => $floor,
            'gender' => $data['gender'],
            'snapshot' => $data['snapshot'],
            'areas' => array_map(static fn ($row) => json_decode($row->geometry, true, 512, JSON_THROW_ON_ERROR), $rows),
        ])->header('Cache-Control', 'private, no-store');
    }
}
