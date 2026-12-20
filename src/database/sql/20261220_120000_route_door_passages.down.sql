BEGIN;
DO $migration$
DECLARE
    definition text := pg_get_functiondef('public.fn_build_route_json(public.geometry,smallint,text,public.lang_enum,text,jsonb)'::regprocedure);
BEGIN
    IF strpos(definition, 'INTO v_steps_doors, v_door_passages') = 0 THEN RETURN; END IF;
    definition := replace(definition, E'v_door_passages jsonb;\n  ', '');
    definition := replace(definition, E'\n  ''doorPassages'', v_door_passages,', '');
    definition := regexp_replace(definition,
        $pattern$FILTER \(WHERE o\.should_show_step\),[^;]*INTO v_steps_doors, v_door_passages$pattern$,
        E',\n    ''[]''::jsonb\n  )\n  INTO v_steps_doors');
    definition := regexp_replace(definition,
        $pattern$(at\.lang = p_lang)[[:space:]]*;$pattern$,
        E'\\1\n  WHERE o.should_show_step = true;');
    EXECUTE definition;
END;
$migration$;
COMMIT;
