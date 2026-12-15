<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StartAccessController
{
    public function __invoke(Request $request)
    {
        $p = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lon' => 'required|numeric|between:-180,180',
            'from_lat' => 'required|numeric|between:-90,90',
            'from_lon' => 'required|numeric|between:-180,180',
            'floor' => 'required|integer|between:-32768,32767',
            'gender' => 'required|in:both,female,male',
            'mode' => 'required|in:walk,wheelchair,van',
        ]);
        // Work in routing metres. A common boundary does not grant permission to cross.
        $result = DB::selectOne(<<<'SQL'
WITH points AS (
    SELECT ST_Transform(ST_SetSRID(ST_Point(?,?),4326),32640) a,
           ST_Transform(ST_SetSRID(ST_Point(?,?),4326),32640) b,
           ?::smallint level, ?::gender_enum gender, ?::text mode
), line AS (
    SELECT *, ST_MakeLine(a,b) path FROM points
), surfaces AS MATERIALIZED (
    SELECT s.* FROM line l
    CROSS JOIN LATERAL fn_allowed_areas(now(),l.gender,l.mode,l.level) s
    WHERE s.floor=l.level AND s.geom && l.path
), candidates AS (
    SELECT l.*,
      (SELECT id FROM surfaces WHERE ST_Covers(geom,a) ORDER BY ST_Area(geom),id LIMIT 1) src,
      (SELECT id FROM surfaces WHERE ST_Covers(geom,b) ORDER BY ST_Area(geom),id LIMIT 1) dst
    FROM line l
)
SELECT COALESCE(
    s.is_allowed AND t.is_allowed AND ST_Length(c.path)<=50
    AND NOT EXISTS (SELECT FROM temp_block_areas_live b WHERE b.is_active
      AND (b.floor IS NULL OR b.floor=c.level) AND b.restrict_type='close'
      AND (b.valid_from IS NULL OR b.valid_from<=now()) AND (b.valid_to IS NULL OR b.valid_to>now())
      AND ST_Intersects(b.geom,CASE WHEN ST_Equals(c.a,c.b) THEN c.a ELSE c.path END))
    -- fn_allowed_areas omits some restricted areas, including opposite-gender rooms.
    AND NOT EXISTS (SELECT FROM areas v WHERE v.floor=c.level AND v.geom && c.path
      AND NOT EXISTS (SELECT FROM surfaces a WHERE a.id=v.id AND a.is_allowed)
      AND ST_Intersects(v.geom,CASE WHEN ST_Equals(c.a,c.b) THEN c.a ELSE c.path END))
    AND CASE WHEN c.src=c.dst THEN fn_route_line_valid_inside_area(c.src,c.path)
      ELSE EXISTS (
        SELECT FROM routing_edges_static e
        JOIN routing_nodes n ON n.id=e.src AND n.area_id=c.src
        JOIN routing_nodes m ON m.id=e.dst AND m.area_id=c.dst
        WHERE e.floor=c.level AND n.floor=c.level AND m.floor=c.level
          AND e.door_id IS NULL AND e.attrs->>'edge_type'='open_passage'
          AND ST_Covers(c.path,e.geom)
          AND fn_route_line_valid_inside_area(c.src,ST_MakeLine(c.a,n.geom))
          AND fn_route_line_valid_inside_area(c.dst,ST_MakeLine(m.geom,c.b))
      ) END, false) AS direct
FROM candidates c
LEFT JOIN surfaces s ON s.id=c.src LEFT JOIN surfaces t ON t.id=c.dst
SQL, [$p['from_lon'], $p['from_lat'], $p['lon'], $p['lat'], $p['floor'], $p['gender'], $p['mode']]);
        return response()->json(['direct' => filter_var($result->direct, FILTER_VALIDATE_BOOLEAN)])
            ->header('Cache-Control', 'no-store');
    }
}
