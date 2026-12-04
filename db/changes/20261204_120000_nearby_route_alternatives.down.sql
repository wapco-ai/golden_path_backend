BEGIN;
DROP FUNCTION IF EXISTS public.fn_route_nearby_origin_edges(timestamptz,gender_enum,text,smallint,smallint,geometry,geometry,integer);
DROP FUNCTION IF EXISTS public.fn_route_nearby_edges(timestamptz,gender_enum,text,smallint,smallint,geometry,geometry,integer);
DROP FUNCTION IF EXISTS public.fn_route_nearby_paths(boolean,bigint,bigint,integer);
COMMIT;
