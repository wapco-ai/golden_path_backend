<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Shorten a pass-by at a shared access node without removing a door transition. */
final class WalkingEdgeShortcuts
{
    public function apply(array $rows, string $gender): array
    {
        $result = [];
        foreach ($rows as $edge) {
            $last = array_key_last($result);
            $previous = $result[$last] ?? null;
            if ($previous && isset($edge->walk_area) && $edge->walk_area === ($previous->walk_area ?? null)
                && $edge->path_id === $previous->path_id && $edge->from_floor === $previous->to_floor
                && $edge->from_node === $previous->to_node && $edge->to_node !== $previous->from_node
                && $edge->distance_m > 0 && $previous->distance_m > 0) {
                $joined = $this->join($previous, $edge, $gender);
                if ($joined) {
                    $result[$last] = $joined;
                    continue;
                }
            }
            $result[] = $edge;
        }
        return $result;
    }

    private function join(object $left, object $right, string $gender): ?object
    {
        $a = json_decode($left->geometry_json, true, 512, JSON_THROW_ON_ERROR)['coordinates'];
        $b = json_decode($right->geometry_json, true, 512, JSON_THROW_ON_ERROR)['coordinates'];
        if (end($a) !== $b[0] || !is_numeric($left->clearance_m) || !is_numeric($right->clearance_m)
            || $left->clearance_m <= 0 || $right->clearance_m <= 0) {
            return null;
        }
        $clearance = max((float) $left->clearance_m, (float) $right->clearance_m);
        $points = array_merge($a, array_slice($b, 1));
        // Keep the same exclusion policy as WalkableAreasController. Test the
        // new chord in metres and on the exact polygon serialized for the app.
        // Bound the search around each junction even on very large mesh edges.
        $cut = DB::selectOne(<<<'SQL'
            WITH input AS (
                SELECT ST_GeomFromGeoJSON(?) AS line, ?::int AS joint,
                    ?::smallint AS floor, ?::float8 AS clearance
            ), allowed AS MATERIALIZED (
                SELECT id FROM fn_allowed_areas(now(), ?::gender_enum, 'walk', ?::smallint)
                WHERE is_allowed AND attrs #>> '{access_policy,public_access}' IS DISTINCT FROM 'false'
            ), legal AS MATERIALIZED (
                SELECT ST_CollectionExtract(CASE WHEN x.geom IS NULL THEN a.geom ELSE ST_Difference(a.geom,x.geom) END, 3) AS geom
                FROM areas a JOIN allowed ON allowed.id=a.id
                CROSS JOIN LATERAL (
                    SELECT ST_UnaryUnion(ST_Collect(z.geom)) AS geom FROM areas z
                    WHERE z.floor=a.floor AND z.geom && a.geom
                      AND NOT EXISTS (SELECT 1 FROM allowed WHERE id=z.id)
                ) x WHERE a.id=? AND a.floor=(SELECT floor FROM input)
            ), surface AS MATERIALIZED (
                SELECT geom, ST_Boundary(geom) AS boundary, ST_GeomFromGeoJSON(ST_AsGeoJSON(ST_Transform(geom,4326),9)) AS published
                FROM legal WHERE NOT ST_IsEmpty(geom)
            ), vertices AS (
                SELECT d.path[1] AS i, d.geom AS pt, ST_Transform(d.geom,32640) AS xy
                FROM input CROSS JOIN LATERAL ST_DumpPoints(line) d
                WHERE abs(d.path[1]-joint)<=12
            ), stations AS MATERIALIZED (
                SELECT *, sum(delta) OVER (ORDER BY i) AS m FROM (
                    SELECT *, coalesce(ST_Distance(xy,lag(xy) OVER (ORDER BY i)),0) AS delta FROM vertices
                ) steps
            ), candidates AS (
                SELECT a.i AS first_idx, b.i AS last_idx, b.m-a.m-ST_Distance(a.xy,b.xy) AS saving,
                    CASE WHEN ST_Equals(a.xy,b.xy) THEN a.xy ELSE ST_MakeLine(a.xy,b.xy) END AS chord,
                    CASE WHEN ST_Equals(a.pt,b.pt) THEN a.pt ELSE ST_MakeLine(a.pt,b.pt) END AS published_chord
                FROM input JOIN stations a ON a.i<joint JOIN stations b ON b.i>joint
            )
            SELECT first_idx,last_idx,saving FROM candidates CROSS JOIN surface CROSS JOIN input
            WHERE saving>0.001 AND ST_Covers(geom,chord)
              AND ST_Distance(chord,boundary)>=clearance
              AND ST_Covers(published,published_chord)
            ORDER BY saving DESC,first_idx,last_idx LIMIT 1
            SQL, [json_encode(['type'=>'LineString','coordinates'=>$points]), count($a),
                $left->from_floor, $clearance, $gender, $left->from_floor, $left->walk_area]);
        if (!$cut) {
            return null;
        }
        // SQL indices are one-based. Coalesce the repeated point of an exact retrace.
        $first = $cut->first_idx;
        $last = $cut->last_idx;
        if ($points[$first - 1] === $points[$last - 1]) {
            $last++;
        }
        array_splice($points, $first, $last - $first - 1);
        $length = $left->distance_m + $right->distance_m;
        if (count($points) < 2 || $length <= $cut->saving) {
            return null;
        }
        $joined = clone $left;
        $joined->edge_id = null;
        $joined->to_point = $right->to_point;
        $joined->to_node = $right->to_node;
        $joined->clearance_m = $clearance;
        $joined->geometry_json = json_encode(['type'=>'LineString','coordinates'=>$points], JSON_THROW_ON_ERROR);
        $joined->distance_m = $length - $cut->saving;
        $joined->duration_s = ($left->duration_s + $right->duration_s) * $joined->distance_m / $length;
        return $joined;
    }
}
