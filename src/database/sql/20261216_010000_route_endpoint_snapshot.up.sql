BEGIN;
CREATE SCHEMA gp_a123;
REVOKE ALL ON SCHEMA gp_a123 FROM PUBLIC;

-- One catalog check per request. Fall back to the original dispatch after a function update.
CREATE TABLE gp_a123.sources (id oid PRIMARY KEY, digest text NOT NULL);
INSERT INTO gp_a123.sources
SELECT p.oid, md5(pg_get_functiondef(p.oid))
FROM pg_proc p WHERE p.pronamespace='public'::regnamespace AND
 (p.proname, p.pronargs) IN (('fn_route_multifloor_edges',8),
 ('fn_route_nearby_edges',7),('fn_route_nearby_edges',8),
 ('fn_route_nearby_origin_edges',7),('fn_route_nearby_origin_edges',8),
 ('fn_route_point_area_id',5));

-- Limit the shared snapshot to the two endpoint floors. Other floors retain live checks.
CREATE FUNCTION gp_a123.allowed(t timestamptz,g gender_enum,m text,f smallint,ofl smallint,dfl smallint)
RETURNS TABLE(id bigint,geom geometry,attrs jsonb,is_allowed boolean) LANGUAGE plpgsql STABLE AS $$
BEGIN
 IF f IN (ofl,dfl) THEN
   RETURN QUERY SELECT a.id,a.geom,a.attrs,a.is_allowed FROM pg_temp.gp_a123_areas a WHERE a.floor=f;
 ELSE
   RETURN QUERY SELECT a.id,a.geom,a.attrs,a.is_allowed FROM public.fn_allowed_areas(t,g,m,f) a;
 END IF;
END $$;

-- PostgreSQL validates the SQL function against this temporary shape at install time.
CREATE TEMP TABLE gp_a123_areas(floor smallint,id bigint,geom geometry,attrs jsonb,is_allowed boolean) ON COMMIT DROP;

-- Keep the existing point test (including the buffer and area ordering) and graph algorithms.
-- Supply the two already resolved IDs to the five coordinate variants only.
DO $install$
DECLARE r record; src text; lookup text;
BEGIN
 IF (SELECT count(*) FROM gp_a123.sources) <> 6 THEN RAISE EXCEPTION 'Unexpected routing signatures'; END IF;
 FOR r IN SELECT p.oid,p.proname FROM pg_proc p JOIN gp_a123.sources s ON p.oid=s.id LOOP
   src := replace(pg_get_functiondef(r.oid),'FUNCTION public.','FUNCTION gp_a123.');
   IF r.proname='fn_route_point_area_id' THEN
     lookup := 'public.fn_allowed_areas(p_now, p_gender, p_mode, p_floor) aa';
     IF strpos(src,lookup)=0 THEN RAISE EXCEPTION 'Point lookup changed'; END IF;
     src := replace(src,lookup,'(SELECT * FROM pg_temp.gp_a123_areas WHERE floor=p_floor) aa');
   ELSE
     src := replace(src,'(p_now timestamp with time zone,','(resolved_start bigint, resolved_end bigint, p_now timestamp with time zone,');
     src := replace(src,'fn_route_point_area_id(p_now,p_gender,p_mode,p_origin_floor,p_origin)','resolved_start');
     src := replace(src,'fn_route_point_area_id(p_now,p_gender,p_mode,p_dest_floor,p_dest)','resolved_end');
     src := replace(src,'fn_route_point_area_id(p_now,p_gender,p_mode,p_origin_floor,c.point)','gp_a123.fn_route_point_area_id(p_now,p_gender,p_mode,p_origin_floor,c.point)');
     src := replace(src,'fn_allowed_areas(p_now,p_gender,p_mode,f.floor)','gp_a123.allowed(p_now,p_gender,p_mode,f.floor,p_origin_floor,p_dest_floor)');
     IF strpos(src,'origin_area := resolved_start')=0 OR strpos(src,'gp_a123.allowed(')=0 OR strpos(src,'fn_route_point_area_id(p_now,p_gender,p_mode,p_dest_floor,p_dest)')>0 OR
        strpos(src,'fn_route_point_area_id(p_now,p_gender,p_mode,p_origin_floor,p_origin)')>0 THEN
       RAISE EXCEPTION 'Unexpected source for %',r.proname;
     END IF;
   END IF;
   EXECUTE src;
 END LOOP;
END $install$;

CREATE FUNCTION gp_a123.prepare(t timestamptz,g gender_enum,m text,ofl smallint,dfl smallint,o geometry,d geometry)
RETURNS TABLE(origin_id bigint,destination_id bigint) LANGUAGE plpgsql AS $$
BEGIN
 -- Some installations lack the optional surface cache. Do not plan its lookup there.
 IF to_regclass('routing_geometry_cache.surface') IS NULL THEN RETURN; END IF;
 IF EXISTS (SELECT 1 FROM gp_a123.sources s LEFT JOIN pg_proc p ON p.oid=s.id
   WHERE p.oid IS NULL OR md5(pg_get_functiondef(p.oid)) IS DISTINCT FROM s.digest)
 OR EXISTS (SELECT 1 FROM routing_geometry_cache.surface s
   WHERE (s.floor=ofl AND s.area && o AND ST_Covers(s.area,o))
      OR (s.floor=dfl AND s.area && d AND ST_Covers(s.area,d)))
 OR to_regclass('pg_temp.gp_a123_areas') IS NOT NULL THEN RETURN; END IF;
 CREATE TEMP TABLE gp_a123_areas ON COMMIT DROP AS
   SELECT f.floor,a.id,a.geom,a.attrs,a.is_allowed
   FROM (SELECT ofl AS floor UNION SELECT dfl) f
   CROSS JOIN LATERAL public.fn_allowed_areas(t,g,m,f.floor) a
   WHERE a.is_allowed;
 RETURN QUERY SELECT gp_a123.fn_route_point_area_id(t,g,m,ofl,o),
                     gp_a123.fn_route_point_area_id(t,g,m,dfl,d);
END $$;
-- No ownership changes and no access to the schema for other roles.
REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA gp_a123 FROM PUBLIC;
DO $acl$
BEGIN
 IF to_regrole('gp_app_runtime') IS NOT NULL THEN
   GRANT USAGE ON SCHEMA gp_a123 TO gp_app_runtime;
   GRANT SELECT ON gp_a123.sources TO gp_app_runtime;
   GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA gp_a123 TO gp_app_runtime;
 END IF;
END $acl$;
COMMIT;
