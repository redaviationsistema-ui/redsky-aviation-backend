-- Charter / Empty Legs compatibility inspection. READ ONLY; never run this
-- against production until separately authorized. Execute with psql -X -v ON_ERROR_STOP=1 -f.
\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL statement_timeout = '15s';
SET LOCAL lock_timeout = '2s';

SELECT current_database() AS database_name,
       current_user AS inspection_role,
       current_schema() AS current_schema,
       current_setting('search_path') AS search_path,
       current_setting('server_version') AS server_version,
       inet_server_addr() IS NULL AS unix_socket_connection;

SELECT to_regclass('public.migrations') AS migrations_table;
SELECT migration, batch FROM public.migrations ORDER BY batch, migration;

SELECT table_name
FROM information_schema.tables
WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
ORDER BY table_name;

SELECT table_name, column_name, ordinal_position, data_type, udt_name,
       is_nullable, column_default IS NOT NULL AS has_default,
       md5(coalesce(column_default, '')) AS default_expression_fingerprint,
       character_maximum_length, numeric_precision, numeric_scale
FROM information_schema.columns
WHERE table_schema = 'public'
ORDER BY table_name, ordinal_position;

SELECT c.conrelid::regclass AS table_name, c.conname AS constraint_name,
       c.contype AS kind, c.convalidated AS validated,
       pg_get_constraintdef(c.oid, true) AS definition
FROM pg_constraint c
JOIN pg_namespace n ON n.oid = (SELECT relnamespace FROM pg_class WHERE oid = c.conrelid)
WHERE n.nspname = 'public' AND c.contype IN ('c', 'f', 'p', 'u', 'x')
ORDER BY c.conrelid::regclass::text, c.conname;

SELECT t.relname AS table_name, i.relname AS index_name, ix.indisunique,
       ix.indisvalid, ix.indisready, pg_get_expr(ix.indpred, ix.indrelid) AS predicate,
       pg_get_indexdef(ix.indexrelid) AS definition
FROM pg_index ix
JOIN pg_class t ON t.oid = ix.indrelid
JOIN pg_class i ON i.oid = ix.indexrelid
JOIN pg_namespace n ON n.oid = t.relnamespace
WHERE n.nspname = 'public'
ORDER BY t.relname, i.relname;

SELECT e.extname AS extension_name, e.extversion AS version
FROM pg_extension e ORDER BY e.extname;

SELECT n.nspname AS schema_name, p.proname AS function_name,
       pg_get_function_identity_arguments(p.oid) AS arguments,
       l.lanname AS language, p.prosecdef AS security_definer,
       md5(pg_get_functiondef(p.oid)) AS definition_fingerprint
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
JOIN pg_language l ON l.oid = p.prolang
WHERE n.nspname = 'public'
  AND (p.proname ILIKE '%empty_leg%' OR p.proname ILIKE '%aircraft_window%')
ORDER BY p.proname;

SELECT n.nspname AS schema_name, c.relname AS table_name, t.tgname AS trigger_name,
       t.tgenabled AS enabled, pg_get_triggerdef(t.oid, true) AS definition
FROM pg_trigger t
JOIN pg_class c ON c.oid = t.tgrelid
JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = 'public' AND NOT t.tgisinternal
ORDER BY c.relname, t.tgname;

-- State aggregates only; generated only for tables/columns that exist.
SELECT format(
    'SELECT %L AS table_name, %L AS state_column, %I AS state, count(*) AS row_count FROM public.%I GROUP BY %I ORDER BY %I',
    c.table_name, c.column_name, c.column_name, c.table_name, c.column_name, c.column_name
)
FROM information_schema.columns c
WHERE c.table_schema = 'public'
  AND c.table_name IN ('reservations','flight_requests','payments','charter_payment_operations',
      'charter_payment_exceptions','charter_manual_payment_receipts','charter_refunds',
      'empty_legs','empty_leg_publications','empty_leg_bookings','empty_leg_payment_attempts',
      'empty_leg_refunds','empty_leg_financial_exceptions','empty_leg_event_outbox')
  AND c.column_name IN ('status','payment_status','workflow_status','financial_status','refund_status')
ORDER BY c.table_name, c.column_name
\gexec

-- Duplicate groups for each existing non-primary unique index; no key values are emitted.
SELECT format(
    'SELECT %L AS unique_index, count(*) AS duplicate_groups FROM (SELECT %s FROM %s %s GROUP BY %s HAVING count(*) > 1) duplicate_keys',
    ix.indexrelid::regclass::text,
    (SELECT string_agg(format('%I', a.attname), ', ' ORDER BY k.ordinality)
     FROM unnest(ix.indkey::smallint[]) WITH ORDINALITY k(attnum, ordinality)
     JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = k.attnum),
    ix.indrelid::regclass,
    CASE WHEN ix.indpred IS NULL THEN '' ELSE 'WHERE ' || pg_get_expr(ix.indpred, ix.indrelid) END,
    (SELECT string_agg(format('%I', a.attname), ', ' ORDER BY k.ordinality)
     FROM unnest(ix.indkey::smallint[]) WITH ORDINALITY k(attnum, ordinality)
     JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = k.attnum)
)
FROM pg_index ix
JOIN pg_class tbl ON tbl.oid = ix.indrelid
JOIN pg_namespace n ON n.oid = tbl.relnamespace
WHERE n.nspname = 'public' AND ix.indisunique AND NOT ix.indisprimary
  AND ix.indisvalid AND ix.indisready AND NOT (0 = ANY(ix.indkey::smallint[]))
\gexec

-- General FK orphan counts for validated/unvalidated constraints; emits counts only.
SELECT format(
    'SELECT %L AS foreign_key, count(*) AS orphan_rows FROM %s child LEFT JOIN %s parent ON %s WHERE (%s) AND parent.%I IS NULL',
    c.conname, c.conrelid::regclass, c.confrelid::regclass,
    (SELECT string_agg(format('child.%I = parent.%I', ca.attname, pa.attname), ' AND ' ORDER BY k.ord)
     FROM unnest(c.conkey, c.confkey) WITH ORDINALITY k(child_attnum, parent_attnum, ord)
     JOIN pg_attribute ca ON ca.attrelid = c.conrelid AND ca.attnum = k.child_attnum
     JOIN pg_attribute pa ON pa.attrelid = c.confrelid AND pa.attnum = k.parent_attnum),
    (SELECT string_agg(format('child.%I IS NOT NULL', ca.attname), ' OR ' ORDER BY k.ord)
     FROM unnest(c.conkey) WITH ORDINALITY k(child_attnum, ord)
     JOIN pg_attribute ca ON ca.attrelid = c.conrelid AND ca.attnum = k.child_attnum),
    (SELECT pa.attname FROM unnest(c.confkey) WITH ORDINALITY k(parent_attnum, ord)
     JOIN pg_attribute pa ON pa.attrelid = c.confrelid AND pa.attnum = k.parent_attnum
     ORDER BY k.ord LIMIT 1)
)
FROM pg_constraint c
JOIN pg_class child ON child.oid = c.conrelid
JOIN pg_namespace n ON n.oid = child.relnamespace
WHERE c.contype = 'f' AND n.nspname = 'public'
\gexec

-- Active availability overlap count; skipped automatically before the EL columns exist.
SELECT format(
    'SELECT count(*) AS overlapping_empty_leg_blocks FROM public.aircraft_availability_blocks a JOIN public.aircraft_availability_blocks b ON b.aircraft_id = a.aircraft_id AND b.id > a.id WHERE (a.empty_leg_id IS NOT NULL OR b.empty_leg_id IS NOT NULL) AND (a.status IN (''active'',''booked'') OR (a.status = ''held'' AND a.hold_expires_at > clock_timestamp())) AND (b.status IN (''active'',''booked'') OR (b.status = ''held'' AND b.hold_expires_at > clock_timestamp())) AND a.start_datetime < b.end_datetime AND a.end_datetime > b.start_datetime'
)
WHERE to_regclass('public.aircraft_availability_blocks') IS NOT NULL
  AND EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='aircraft_availability_blocks' AND column_name='empty_leg_id')
  AND EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='aircraft_availability_blocks' AND column_name='hold_expires_at')
\gexec

COMMIT;
