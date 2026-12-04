-- Search alternatives on the same live, directed graph and fixed endpoint nodes as
-- the successful nearby route. Costs used for output always come from the original edges.
BEGIN;
CREATE OR REPLACE FUNCTION public.fn_route_nearby_paths(
  p_origin_snap boolean, p_start bigint, p_finish bigint, p_k integer
) RETURNS TABLE(path_id integer, path_seq integer, node bigint, edge bigint)
LANGUAGE plpgsql AS $$
DECLARE
  graph_name text := CASE WHEN p_origin_snap THEN 'pg_temp.gp_origin_edges' ELSE 'pg_temp.gp_nearby_edges' END;
  base_sql text := 'SELECT id,source,target,cost,reverse_cost FROM ' || graph_name;
  weighted_sql constant text := 'SELECT e.id,e.source,e.target,e.cost*COALESCE(w.factor,1) AS cost,
    e.reverse_cost*COALESCE(w.factor,1) AS reverse_cost FROM pg_temp.gp_alt_edges e
    LEFT JOIN pg_temp.gp_alt_weights w ON w.id=e.id';
  requested integer := LEAST(GREATEST(COALESCE(p_k,1),1),4);
  candidate_limit integer; attempt integer; selected_count integer := 0; changed_count integer;
  candidate_cost float8; main_cost float8; walk_length float8;
  v_transfers jsonb; too_similar boolean;
BEGIN
  IF requested=1 THEN
    RETURN QUERY SELECT 1,r.path_seq::integer,r.node,r.edge
      FROM pgr_dijkstra(base_sql,p_start,p_finish,directed := true) r WHERE r.edge<>-1;
    RETURN;
  END IF;

  -- Keep the live graph read-only. Only temporary search weights change.
  DROP TABLE IF EXISTS pg_temp.gp_alt_weights;
  CREATE TEMP TABLE gp_alt_weights (id bigint PRIMARY KEY, factor float8 NOT NULL) ON COMMIT DROP;
  EXECUTE 'CREATE TEMP VIEW gp_alt_edges AS SELECT * FROM ' || graph_name;
  candidate_limit := LEAST(requested+2,6);
  DROP TABLE IF EXISTS pg_temp.gp_alt_candidate_path;
  DROP TABLE IF EXISTS pg_temp.gp_alt_candidate_shapes;
  DROP TABLE IF EXISTS pg_temp.gp_alt_selected_paths;
  DROP TABLE IF EXISTS pg_temp.gp_alt_selected_routes;
  DROP TABLE IF EXISTS pg_temp.gp_alt_selected_shapes;
  CREATE TEMP TABLE gp_alt_candidate_path (
    path_seq integer, node bigint, edge bigint, distance float8,
    floor smallint, geom geometry, connector_ref bigint, base_cost float8
  ) ON COMMIT DROP;
  CREATE TEMP TABLE gp_alt_candidate_shapes (floor smallint, geom geometry, middle_geom geometry) ON COMMIT DROP;
  CREATE TEMP TABLE gp_alt_selected_paths (path_id integer, path_seq integer, node bigint, edge bigint) ON COMMIT DROP;
  CREATE TEMP TABLE gp_alt_selected_routes (path_id integer, transfers jsonb) ON COMMIT DROP;
  CREATE TEMP TABLE gp_alt_selected_shapes (path_id integer, floor smallint, geom geometry) ON COMMIT DROP;

  FOR attempt IN 1..candidate_limit LOOP
    TRUNCATE gp_alt_candidate_path, gp_alt_candidate_shapes;
    INSERT INTO gp_alt_candidate_path
    SELECT r.path_seq::integer,r.node::bigint,r.edge::bigint,e.distance,
      CASE WHEN r.node=e.source THEN e.floor_a ELSE e.floor_b END,
      CASE WHEN r.node=e.source THEN e.geom ELSE ST_Reverse(e.geom) END,
      e.connector_ref,CASE WHEN r.node=e.source THEN e.cost ELSE e.reverse_cost END
    FROM pgr_dijkstra(CASE WHEN attempt=1 THEN base_sql ELSE weighted_sql END,
      p_start,p_finish,directed := true) r JOIN gp_alt_edges e ON e.id=r.edge;
    IF NOT FOUND THEN EXIT; END IF;
    SELECT sum(c.base_cost),sum(c.distance) INTO candidate_cost,walk_length FROM gp_alt_candidate_path c;
    IF attempt=1 THEN main_cost := candidate_cost; END IF;

    -- Consecutive hops on the same lift are one transfer choice, not an alternative.
    SELECT COALESCE(jsonb_agg(t.connector_ref ORDER BY t.path_seq),'[]'::jsonb)
    INTO v_transfers FROM (
      SELECT c.path_seq,c.connector_ref,lag(c.connector_ref) OVER (ORDER BY c.path_seq) AS previous_ref
      FROM gp_alt_candidate_path c WHERE c.connector_ref IS NOT NULL
    ) t WHERE t.connector_ref IS DISTINCT FROM t.previous_ref;

    WITH walked AS (
      SELECT c.*,sum(c.distance) OVER (ORDER BY c.path_seq)-c.distance AS distance_before
      FROM gp_alt_candidate_path c WHERE c.geom IS NOT NULL AND c.distance>0
    ), clipped AS (
      SELECT w.*,
        GREATEST(0.0,(walk_length*0.15-w.distance_before)/w.distance) AS lo,
        LEAST(1.0,(walk_length*0.85-w.distance_before)/w.distance) AS hi
      FROM walked w
    )
    INSERT INTO gp_alt_candidate_shapes
    SELECT c.floor,ST_Collect(c.geom),
      ST_Collect(CASE WHEN c.lo<c.hi THEN ST_LineSubstring(c.geom,c.lo,c.hi) END)
    FROM clipped c GROUP BY c.floor;

    -- Preserve the original fastest path, then require distinct walking corridors
    -- (on the same floor) or a different physical transfer. No duplicate fallback.
    SELECT EXISTS (
      SELECT 1 FROM gp_alt_selected_routes s WHERE s.transfers=v_transfers AND (
        COALESCE((
          SELECT sum(ST_Length(ST_Intersection(c.middle_geom,ST_Buffer(q.geom,1.5))))
            /NULLIF(sum(ST_Length(c.middle_geom)),0)
          FROM gp_alt_candidate_shapes c LEFT JOIN gp_alt_selected_shapes q
            ON q.path_id=s.path_id AND q.floor=c.floor
        ),1.0)>0.85
        OR COALESCE((
          SELECT max(ST_HausdorffDistance(c.geom,q.geom))
          FROM gp_alt_candidate_shapes c JOIN gp_alt_selected_shapes q
            ON q.path_id=s.path_id AND q.floor=c.floor
        ),0.0)<4.0
      )
    ) INTO too_similar;
    IF attempt=1 OR (NOT too_similar AND candidate_cost<=main_cost*1.75) THEN
      selected_count := selected_count+1;
      INSERT INTO gp_alt_selected_paths SELECT selected_count,c.path_seq,c.node,c.edge FROM gp_alt_candidate_path c;
      INSERT INTO gp_alt_selected_routes VALUES (selected_count,v_transfers);
      INSERT INTO gp_alt_selected_shapes SELECT selected_count,c.floor,c.geom FROM gp_alt_candidate_shapes c;
      IF selected_count>=requested THEN EXIT; END IF;
    END IF;

    -- Endpoints and their floor/area anchors stay unchanged. Only search weights
    -- change; returned geometry, real duration and live access costs are untouched.
    WITH positioned AS (
      SELECT c.edge,c.connector_ref,c.distance,
        sum(c.distance) OVER (ORDER BY c.path_seq)-c.distance AS distance_before
      FROM gp_alt_candidate_path c
    )
    INSERT INTO gp_alt_weights AS w (id,factor)
    SELECT e.id,50.0 FROM gp_alt_edges e
    WHERE e.source NOT IN (p_start,p_finish) AND e.target NOT IN (p_start,p_finish) AND (
      EXISTS (SELECT 1 FROM positioned p WHERE p.edge=e.id AND
        (p.connector_ref IS NOT NULL
          OR (p.distance_before+p.distance>walk_length*0.15 AND p.distance_before<walk_length*0.85)))
      OR (e.connector_ref IS NOT NULL AND EXISTS (
        SELECT 1 FROM gp_alt_candidate_path c WHERE c.connector_ref=e.connector_ref
      ))
      OR EXISTS (
        SELECT 1 FROM gp_alt_candidate_shapes c WHERE e.floor_a=e.floor_b AND c.floor=e.floor_a
          AND e.geom && ST_Expand(c.middle_geom,1.5) AND ST_Length(e.geom)>0
          AND ST_Length(ST_Intersection(e.geom,ST_Buffer(c.middle_geom,1.5)))/NULLIF(ST_Length(e.geom),0)>0.85
      )
    ) ON CONFLICT (id) DO UPDATE SET factor=LEAST(w.factor*50.0,100000000.0);
    GET DIAGNOSTICS changed_count = ROW_COUNT;
    IF changed_count=0 THEN EXIT; END IF;
  END LOOP;


  RETURN QUERY SELECT p.path_id,p.path_seq,p.node,p.edge
    FROM gp_alt_selected_paths p ORDER BY p.path_id,p.path_seq;
  DROP VIEW pg_temp.gp_alt_edges;
END $$;

-- The seven-argument functions remain available for existing SQL callers. Build
-- the overloads from the installed definitions so endpoint selection, clipping,
-- walk speed and access rules are identical to the single-route functions.
DO $migration$
DECLARE
  name text;
  definition text;
  old_walk text;
  new_walk text;
  header_end integer;
  original regprocedure;
  overload regprocedure;
  helper constant regprocedure := 'public.fn_route_nearby_paths(boolean,bigint,bigint,integer)'::regprocedure;
  permission record;
  grantee_sql text;
BEGIN
  EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM PUBLIC',helper);
  FOREACH name IN ARRAY ARRAY['fn_route_nearby_edges','fn_route_nearby_origin_edges'] LOOP
    original := format('public.%I(timestamptz,gender_enum,text,smallint,smallint,geometry,geometry)',name)::regprocedure;
    definition := pg_get_functiondef(original);
    header_end := strpos(definition, E')\n RETURNS TABLE');
    IF name='fn_route_nearby_edges' THEN
      old_walk := $match$pgr_dijkstra(
    'SELECT id,source,target,cost,reverse_cost FROM pg_temp.gp_nearby_edges',
    -1::bigint,-2::bigint,directed := true
  ) r$match$;
      new_walk := 'public.fn_route_nearby_paths(false,-1::bigint,-2::bigint,p_k) r';
    ELSE
      old_walk := 'pgr_dijkstra(graph_sql,selected_origin,selected_destination,directed := true) r';
      new_walk := 'public.fn_route_nearby_paths(true,selected_origin,selected_destination,p_k) r';
    END IF;
    IF header_end=0 OR strpos(definition,old_walk)=0
      OR strpos(definition,'SELECT 1,r.path_seq::integer,r.node,')=0 THEN
      RAISE EXCEPTION 'Unexpected nearby route definition: %', name;
    END IF;
    definition := overlay(definition placing ', p_k integer' from header_end for 0);
    definition := replace(definition,old_walk,new_walk);
    definition := replace(definition,'SELECT 1,r.path_seq::integer,r.node,','SELECT r.path_id,r.path_seq::integer,r.node,');
    EXECUTE replace(definition,'ORDER BY r.path_seq;', 'ORDER BY r.path_id,r.path_seq;');

    -- In production the application can have explicit function grants.
    overload := format('public.%I(timestamptz,gender_enum,text,smallint,smallint,geometry,geometry,integer)',name)::regprocedure;
    EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM PUBLIC',overload);
    FOR permission IN
      SELECT a.grantee,a.is_grantable FROM pg_proc p
      CROSS JOIN LATERAL aclexplode(COALESCE(p.proacl,acldefault('f',p.proowner))) a
      WHERE p.oid=original AND a.privilege_type='EXECUTE'
    LOOP
      grantee_sql := CASE WHEN permission.grantee=0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(permission.grantee)) END;
      EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO %s%s',overload,grantee_sql,
        CASE WHEN permission.is_grantable THEN ' WITH GRANT OPTION' ELSE '' END);
      EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO %s',helper,grantee_sql);
    END LOOP;
  END LOOP;
END $migration$;
COMMIT;
