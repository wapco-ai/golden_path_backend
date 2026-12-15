BEGIN;
-- Remove only the objects owned by this release. Restore the service first.
DO $remove$
DECLARE f regprocedure;
BEGIN
 FOR f IN SELECT oid::regprocedure FROM pg_proc WHERE pronamespace='gp_a123'::regnamespace
    AND proname IN ('fn_route_point_area_id','fn_route_multifloor_edges','fn_route_nearby_edges','fn_route_nearby_origin_edges','allowed','prepare')
 LOOP EXECUTE format('DROP FUNCTION %s',f); END LOOP;
END $remove$;
DROP TABLE gp_a123.sources;
DROP SCHEMA gp_a123;
COMMIT;
