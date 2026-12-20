BEGIN;
DO $migration$
DECLARE
    definition text := pg_get_functiondef('public.fn_build_route_json(public.geometry,smallint,text,public.lang_enum,text,jsonb)'::regprocedure);
    added_column text := $sql$
    FILTER (WHERE o.should_show_step),
    '[]'::jsonb
  ),
  COALESCE(jsonb_agg(jsonb_build_object(
    'type', 'stepPassDoor',
    'doorId', o.door_id,
    'accessId', o.access_id,
    'edgeId', o.edge_id,
    'fromAreaId', o.actual_from_area,
    'toAreaId', o.actual_to_area,
    'routeM', o.route_m,
    'coord', jsonb_build_object(
      'lon', ST_X(ST_Transform(o.access_geom, 4326)),
      'lat', ST_Y(ST_Transform(o.access_geom, 4326))
    )
  ) ORDER BY o.ord), '[]'::jsonb)
  INTO v_steps_doors, v_door_passages$sql$;
BEGIN
    IF strpos(definition, 'INTO v_steps_doors, v_door_passages') > 0 THEN RETURN; END IF;
    IF strpos(definition, 'INTO v_steps_doors') = 0
       OR definition !~ 'WHERE o\.should_show_step = true;' THEN
        RAISE EXCEPTION 'Unexpected route door step definition';
    END IF;
    definition := replace(definition,
        'v_steps_doors jsonb :=', E'v_door_passages jsonb;\n  v_steps_doors jsonb :=');
    definition := regexp_replace(definition,
        $pattern$,[[:space:]]*'\[\]'::jsonb[[:space:]]*\)[[:space:]]*INTO v_steps_doors$pattern$,
        added_column);
    IF strpos(definition, 'INTO v_steps_doors, v_door_passages') = 0 THEN
        RAISE EXCEPTION 'Could not add the route door passage list';
    END IF;
    definition := regexp_replace(definition, 'WHERE o\.should_show_step = true;', ';');
    definition := replace(definition, '''steps'', v_steps,',
        E'''steps'', v_steps,\n  ''doorPassages'', v_door_passages,');
    EXECUTE definition;
END;
$migration$;
COMMIT;
