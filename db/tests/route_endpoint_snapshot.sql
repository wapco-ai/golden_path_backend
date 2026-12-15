-- Extra DB comparisons, independent of the simulator. No application data writes.
\set ON_ERROR_STOP on
\set blocked 'ST_Transform(ST_SetSRID(ST_Point(59.61513906187,36.289006778588),4326),32640)'
\set goal 'ST_Transform(ST_SetSRID(ST_Point(59.61256273,36.289251892),4326),32640)'
\set lower 'ST_SetSRID(ST_Point(735173.1361801687,4019143.0343499994),32640)'
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','walk',0::smallint,0::smallint,:blocked,:goal) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_nearby_origin_edges(now(),'male','walk',0::smallint,0::smallint,:blocked,:goal);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_nearby_origin_edges(:a::bigint,:b::bigint,now(),'male','walk',0::smallint,0::smallint,:blocked,:goal);
SELECT 'nearby_origin walk k=1' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','walk',0::smallint,0::smallint,:goal,:blocked) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_nearby_edges(now(),'male','walk',0::smallint,0::smallint,:goal,:blocked);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_nearby_edges(:a::bigint,:b::bigint,now(),'male','walk',0::smallint,0::smallint,:goal,:blocked);
SELECT 'nearby walk k=1' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','walk',0::smallint,0::smallint,:goal,:blocked) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_nearby_edges(now(),'male','walk',0::smallint,0::smallint,:goal,:blocked,3);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_nearby_edges(:a::bigint,:b::bigint,now(),'male','walk',0::smallint,0::smallint,:goal,:blocked,3);
SELECT 'nearby walk k=3' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','walk',0::smallint,(-1)::smallint,:goal,:lower) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_multifloor_edges(now(),'male','walk',0::smallint,(-1)::smallint,:goal,:lower,3);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_multifloor_edges(:a::bigint,:b::bigint,now(),'male','walk',0::smallint,(-1)::smallint,:goal,:lower,3);
SELECT 'multifloor walk k=3' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','wheelchair',0::smallint,(-1)::smallint,:goal,:lower) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_multifloor_edges(now(),'male','wheelchair',0::smallint,(-1)::smallint,:goal,:lower,3);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_multifloor_edges(:a::bigint,:b::bigint,now(),'male','wheelchair',0::smallint,(-1)::smallint,:goal,:lower,3);
SELECT 'multifloor wheelchair k=3' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
BEGIN;
SET LOCAL client_min_messages=warning;
SET LOCAL jit=off;
SELECT coalesce(origin_id::text,'NULL') AS a,coalesce(destination_id::text,'NULL') AS b
FROM gp_a123.prepare(now(),'male','wheelchair',0::smallint,0::smallint,:goal,ST_Transform(ST_SetSRID(ST_Point(59.61285485156618,36.28858146),4326),32640)) \gset
CREATE TEMP TABLE ref ON COMMIT DROP AS SELECT * FROM public.fn_route_multifloor_edges(now(),'male','wheelchair',0::smallint,0::smallint,:goal,ST_Transform(ST_SetSRID(ST_Point(59.61285485156618,36.28858146),4326),32640),3);
CREATE TEMP TABLE got ON COMMIT DROP AS SELECT * FROM gp_a123.fn_route_multifloor_edges(:a::bigint,:b::bigint,now(),'male','wheelchair',0::smallint,0::smallint,:goal,ST_Transform(ST_SetSRID(ST_Point(59.61285485156618,36.28858146),4326),32640),3);
SELECT 'ground floor wheelchair k=3' AS comparison,(SELECT count(*) FROM ref) AS edges, (SELECT count(*) FROM got) AS observed,
 NOT EXISTS ((TABLE ref EXCEPT ALL TABLE got) UNION ALL (TABLE got EXCEPT ALL TABLE ref)) AS identical;
ROLLBACK;
