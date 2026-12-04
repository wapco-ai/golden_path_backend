<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class GuidanceAreaPoints
{
    /** Find candidates in the observer's mapped space on the requested floor. */
    public static function forObserver(float $lng, float $lat, int $floor, array $scope): array
    {
        $groups = array_values(config('area_endpoints.groups', []));

        return DB::select(<<<'SQL'
            WITH input AS (
                SELECT ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), 4326), 32640) AS observer,
                    ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), 4326), 32640) AS scope,
                    ?::smallint AS floor
            ), current_area AS (
                SELECT a.id, a.floor, a.area_type
                FROM input i JOIN areas a ON a.floor = i.floor AND ST_Covers(a.geom, i.scope)
                ORDER BY ST_Contains(a.geom, i.scope) DESC, ST_Area(a.geom), a.id
                LIMIT 1
            ), members AS (
                SELECT unnest(COALESCE(g.area_ids, ARRAY[c.id])) AS id
                FROM current_area c
                LEFT JOIN LATERAL (
                    SELECT cfg.area_ids
                    FROM jsonb_to_recordset(?::jsonb) AS cfg(floor smallint, area_type text, area_ids bigint[])
                    WHERE c.id = ANY(cfg.area_ids) AND c.floor = cfg.floor AND c.area_type::text = cfg.area_type
                      AND cardinality(cfg.area_ids) = (
                          SELECT count(*) FROM areas a
                          WHERE a.id = ANY(cfg.area_ids) AND a.floor = cfg.floor AND a.area_type::text = cfg.area_type
                            AND (a.attrs #>> '{access_policy,public_access}') IS DISTINCT FROM 'false'
                            AND NOT ST_IsEmpty(a.geom)
                      )
                ) g ON true
            )
            SELECT gp.id AS guidance_point_id, gp.floor, a.id AS area_id, gp.title, gp.description,
                gp.coverage_radius_m, gp.sort_order AS point_sort_order,
                ST_Distance(gp.geom, i.observer) AS distance_m,
                ST_X(ST_Transform(gp.geom, 4326)) AS longitude,
                ST_Y(ST_Transform(gp.geom, 4326)) AS latitude
            FROM members m JOIN areas a ON a.id = m.id CROSS JOIN input i
            JOIN guidance_points gp ON gp.floor = i.floor AND gp.is_active AND gp.deleted_at IS NULL
            WHERE ST_Covers(a.geom, gp.geom)
              AND a.id = COALESCE(gp.area_id, (
                  SELECT b.id FROM areas b
                  WHERE b.floor = gp.floor AND ST_Covers(b.geom, gp.geom)
                  ORDER BY ST_Contains(b.geom, gp.geom) DESC, ST_Area(b.geom), b.id
                  LIMIT 1
              ))
            SQL, [$lng, $lat, $scope['lng'], $scope['lat'], $floor, json_encode($groups, JSON_THROW_ON_ERROR)]);
    }
}
