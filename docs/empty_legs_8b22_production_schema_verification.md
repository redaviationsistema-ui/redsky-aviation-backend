# Fase 8B.2.2 — Verificación posterior al despliegue

Fecha: 15 de diciembre de 2026 (America/Mexico_City). **No se conectó a PostgreSQL, no se autenticó contra la API, no se consultaron logs privados ni se ejecutó Artisan.** La verificación de esquema queda detenida hasta recibir autorización específica de conexión de solo lectura.

## Resumen ejecutivo

- Los datos del Dashboard de Render de esta fase son **proporcionados por el usuario**, no consultados desde una sesión propia: servicio `uber-aviones`, Production, Live, Docker, rama `main`, commit `cf2f4ba`, despliegue manual exitoso, Auto-Deploy `OFF`, Pre-Deploy Command vacío.
- El objeto Git local `cf2f4bae01b05069bb93f25f437a62c86342006b` está disponible, es hijo directo de `5c1bf1f` y coincide con el HEAD y la referencia local `origin/main`. **No se consultó GitHub** en esta fase, según instrucción.
- El diff `5c1bf1f..cf2f4ba` modifica solo tres documentos: `docs/empty_legs_8b11_release_candidate.md`, `docs/empty_legs_8b12_git_reconciliation.md` y `docs/empty_legs_8b20_remote_readonly_verification.md`; 221 líneas añadidas, cero cambios de aplicación y **cero migraciones nuevas**. El código y las 11 migraciones ya existían en `5c1bf1f`.
- La inspección local de Dockerfile/entrypoint indica que el flujo de imagen/inicio no ejecuta migraciones automáticamente. Render informa que no hay Pre-Deploy Command. Hay un script `composer setup` en `composer.json` que incluye `artisan migrate --force`, pero Docker ejecuta `composer install`, no `composer setup`. No se ejecutó ninguno de ellos.
- GET públicos actuales: `/up` 200 y `/health` 200. El endpoint reporta DB/storage/mail listos, lo cual **no confirma tablas, migraciones, índices, triggers ni integridad**. No hubo datos de credenciales de proveedor/admin/cliente, por lo que las pruebas autenticadas no se realizaron.
- Estado de aplicación del esquema, conteos de datos, compatibilidad real Charter, flags efectivos, respaldo, logs, scheduler y workers: **no confirmados**. El usuario indicó que las migraciones se realizaron; se registra como afirmación, no como verificación independiente.
- **NO-GO** para activar Empty Legs, pagos/apartados, consolidar/publicar cambios Vue/Flutter o desplegar otro candidato. **GO condicionado** para una siguiente verificación PostgreSQL de solo lectura únicamente tras autorización específica, destino confirmado y rol read-only.

## Evidencia y reconciliación de `cf2f4ba`

| Elemento | Resultado | Fuente |
|---|---|---|
| SHA local completo | `cf2f4bae01b05069bb93f25f437a62c86342006b` | Objeto Git local consultado con `git cat-file`/`git log` |
| Padre | `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` | Metadatos locales Git |
| Autor/committer Git | `redaviationsistema-ui <redaviationsistema@gmail.com>` | Metadatos locales configurables, no atribución personal |
| Fecha | 2026-12-15 17:20:36 -06:00 | Metadatos de commit |
| Mensaje | `15-dic-` | Metadatos de commit |
| Rama/HEAD local | `main` en `cf2f4ba` | Consulta local |
| `origin/main` local | `cf2f4ba` | Referencia local; no se hizo consulta GitHub en esta fase |
| Estado de cambios local antes de este informe | limpio | `git status --short` |
| Diferencias contra 5c | 3 documentos, +221 líneas | `git diff --name-status/stat 5c..cf` |
| Migraciones dentro del delta | ninguna | lista/diff de paths |

El estado `Live`, el commit desplegado `cf2f4ba` y el resultado “despliegue manual exitoso” son datos del Dashboard entregados por el usuario. No se consultó el historial de Render. Por ello no se atribuye a logs propios el éxito informado ni se confirma la hora, build SHA completo, health-check interno, proceso anterior, deploy posterior o commit servido por cada réplica. No hubo commit/push/fetch por esta fase; se observó localmente un commit ya existente y no se reescribió.

## Despliegue, comandos y migraciones al iniciar

Revisión estática del commit local desplegado:

- Render reportado: runtime Docker y Pre-Deploy Command vacío. El usuario reporta manual deploy exitoso.
- `Dockerfile`: copia el repo; instala dependencias; ejecuta `composer install --no-dev --optimize-autoloader`; `CMD ["start-apache"]`.
- `docker/start-apache.sh`: configura Apache/puerto y termina con `exec apache2-foreground`; no invoca Artisan.
- `render.yaml` versionado declara Dockerfile, health `/up`, servicio con nombre blueprint `laravel-api` y `autoDeployTrigger: commit`. El usuario informa que el servicio efectivo se llama `uber-aviones` y tiene Auto-Deploy `OFF`. Se observa **diferencia entre blueprint local y servicio efectivo reportado** (nombre/auto-deploy); no se modificó Render.
- `composer.json` incluye un script explícito `setup` que sí corre `@php artisan migrate --force`, y `post-create-project-cmd` tiene otro migrate. El Dockerfile no invoca `composer setup` ni `composer create-project`. El evento `post-autoload-dump` invocado por Composer llama package discovery; no es migrate.
- No se encontró invocación de migrate en el `Dockerfile`, `docker/start-apache.sh` o `render.yaml`. El Pre-Deploy efectivo está reportado vacío. Con esa evidencia, **no hay ruta automática de migración en el build/inicio versionado revisado**. No se puede excluir un comando distinto/sobrescrito en el servicio si no se muestra Start/Docker Command efectivo y sus logs.
- `routes/console.php` programa expiración de apartados, reintentos de reembolso, outbox/notificaciones y recordatorios cada minuto, además de tareas Charter. El blueprint local solo declara servicio web y el inicio es Apache; no se observan servicios cron/worker en esos archivos. Su existencia/configuración efectiva en Render no está confirmada.
- `config/queue.php` da `database` como default cuando `QUEUE_CONNECTION` está ausente; el valor efectivo no fue consultado.

**Conclusión sobre ejecución histórica de migraciones:** no determinable mediante los datos del Dashboard compartidos. El despliegue puede ser exitoso aunque el esquema se haya aplicado manualmente antes. La afirmación del usuario de que ya se migró es evidencia declarativa; hace falta `migrations` en PostgreSQL o log del comando autorizado para confirmar cada una. No repetir migraciones.

## Migraciones cuyo estado debe verificarse (no ejecutadas)

Los 11 nombres obtenidos directamente del árbol de migraciones son:

1. `2026_12_09_000001_create_empty_legs_table`
2. `2026_12_09_000002_create_empty_leg_publications_table`
3. `2026_12_09_000003_create_empty_leg_bookings`
4. `2026_12_09_000004_protect_empty_leg_aircraft_windows`
5. `2026_12_11_000001_add_empty_leg_payment_infrastructure`
6. `2026_12_11_000002_add_empty_leg_refund_retry_state`
7. `2026_12_11_000003_add_empty_leg_financial_controls`
8. `2026_12_11_000004_create_charter_payment_exceptions`
9. `2026_12_11_000005_add_charter_payment_review_statuses`
10. `2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries`
11. `2026_12_12_000002_create_empty_leg_operational_records`

No se ejecutó `php artisan migrate:status` ni consulta equivalente. Las migraciones históricas ajenas a este grupo que estuvieran pendientes tampoco quedan verificadas por esta lista.

## Inventario derivado de las migraciones; existencia productiva no confirmada

Tablas nuevas definidas por código:

`empty_legs`; `empty_leg_publications`; `empty_leg_bookings`; `empty_leg_passengers`; `empty_leg_payment_attempts`; `empty_leg_refunds`; `empty_leg_financial_exceptions`; `empty_leg_payment_reconciliations`; `empty_leg_financial_audits`; `charter_payment_exceptions`; `empty_leg_event_outbox`; `empty_leg_notification_deliveries`; `empty_leg_operational_completions`; `empty_leg_reschedule_proposals`.

Tablas preexistentes alteradas/protegidas:

- `aircraft_availability_blocks`: columna `empty_leg_id` nullable, FK restrictiva e índice único; trigger `empty_leg_guard_blocks`.
- `aircraft_availability`: trigger `empty_leg_guard_legacy_availability` para proteger la agenda compartida.
- `reservations`, `flight_requests`: CHECKs de estados modificados por la migración `2026_12_11_000005_add_charter_payment_review_statuses`.
- `empty_leg_bookings`, `empty_leg_refunds`, `empty_leg_financial_exceptions`: ampliaciones/checks a través de migraciones financieras.

Los nombres anteriores son **nombres declarados por migraciones locales**, no resultados de un catálogo productivo. No se comprobó si existen, si su estructura coincide o si existen tablas/esquemas parciales.

## Preparación de consultas PostgreSQL solo lectura

En Fase 8B.2.2.2 el usuario autorizó condicionalmente ejecutar exclusivamente siete migraciones en la base PostgreSQL de producción de `uber-aviones`, tras confirmar destino, respaldo recuperable y prevalidaciones. Esa autorización no elimina esas condiciones ni autoriza migraciones adicionales, borrar datos, ni compartir credenciales. En esta sesión no se abrió conexión: faltan evidencia del destino/versión y respaldo, un perfil seguro de conexión de solo lectura para prevalidar y acceso controlado al ejecutor productivo para migrar. No usar `.env` habitual ni incluir URL/credenciales en chat o argumentos visibles. La autorización de la fase nueva queda pendiente de cumplir sus condiciones.

En la sesión PostgreSQL autorizada, confirmar primero que se trata del destino previsto y que el servidor impone read-only. Iniciar transacción read-only y abortar si no queda confirmado:

```sql
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '10s';

SELECT current_database() AS database_name,
       current_user AS read_role,
       current_setting('server_version') AS postgres_version,
       current_setting('transaction_read_only') AS transaction_read_only,
       current_setting('search_path') AS search_path,
       current_schema() AS current_schema;

-- Debe retornar true. Si no, ROLLBACK inmediato y detenerse.
SELECT current_setting('transaction_read_only') = 'on' AS read_only_confirmed;
```

Verificar la tabla de migraciones antes de consultar sus filas y usar el schema de Laravel confirmado (no asumir `public`):

```sql
SELECT to_regclass('migrations') AS migrations_relation;

SELECT migration, batch
FROM migrations
WHERE migration = ANY (ARRAY[
 '2026_12_09_000001_create_empty_legs_table',
 '2026_12_09_000002_create_empty_leg_publications_table',
 '2026_12_09_000003_create_empty_leg_bookings',
 '2026_12_09_000004_protect_empty_leg_aircraft_windows',
 '2026_12_11_000001_add_empty_leg_payment_infrastructure',
 '2026_12_11_000002_add_empty_leg_refund_retry_state',
 '2026_12_11_000003_add_empty_leg_financial_controls',
 '2026_12_11_000004_create_charter_payment_exceptions',
 '2026_12_11_000005_add_charter_payment_review_statuses',
 '2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries',
 '2026_12_12_000002_create_empty_leg_operational_records'
]::text[])
ORDER BY migration;
```

Si `to_regclass('migrations')` es NULL, localizar la relación en `pg_catalog`/schema esperado antes de ajustar la consulta. La verificación exige que estén las 11 filas; no insertar faltantes ni inferirlas desde el número de lote.

Inventario de existencia y columnas (tras confirmar el schema):

```sql
WITH expected(table_name) AS (VALUES
 ('empty_legs'), ('empty_leg_publications'), ('empty_leg_bookings'), ('empty_leg_passengers'),
 ('empty_leg_payment_attempts'), ('empty_leg_refunds'), ('empty_leg_financial_exceptions'),
 ('empty_leg_payment_reconciliations'), ('empty_leg_financial_audits'), ('charter_payment_exceptions'),
 ('empty_leg_event_outbox'), ('empty_leg_notification_deliveries'),
 ('empty_leg_operational_completions'), ('empty_leg_reschedule_proposals'),
 ('aircraft_availability_blocks'), ('aircraft_availability'), ('reservations'), ('flight_requests')
)
SELECT e.table_name, to_regclass(format('%I.%I', current_schema(), e.table_name)) AS relation
FROM expected e ORDER BY e.table_name;

SELECT table_name, ordinal_position, column_name, data_type, udt_name, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name IN (
   'empty_legs','empty_leg_publications','empty_leg_bookings','empty_leg_passengers',
   'empty_leg_payment_attempts','empty_leg_refunds','empty_leg_financial_exceptions',
   'empty_leg_payment_reconciliations','empty_leg_financial_audits','charter_payment_exceptions',
   'empty_leg_event_outbox','empty_leg_notification_deliveries',
   'empty_leg_operational_completions','empty_leg_reschedule_proposals',
   'aircraft_availability_blocks','aircraft_availability','reservations','flight_requests'
  )
ORDER BY table_name, ordinal_position;
```

Inspección de constraints/FKs, índices válidos y triggers habilitados:

```sql
SELECT n.nspname AS schema_name, c.relname AS table_name, con.conname,
       con.contype, con.convalidated, con.condeferrable,
       pg_get_constraintdef(con.oid, true) AS definition
FROM pg_constraint con
JOIN pg_class c ON c.oid = con.conrelid
JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = current_schema()
  AND (c.relname LIKE 'empty!_leg%' ESCAPE '!'
       OR c.relname IN
       ('aircraft_availability_blocks','aircraft_availability','reservations','flight_requests'))
ORDER BY c.relname, con.conname;

SELECT t.schemaname, t.tablename, t.indexname, i.indisvalid, i.indisready, t.indexdef
FROM pg_indexes t
JOIN pg_class idx ON idx.relname = t.indexname
JOIN pg_namespace idxns ON idxns.oid = idx.relnamespace AND idxns.nspname = t.schemaname
JOIN pg_index i ON i.indexrelid = idx.oid
WHERE t.schemaname = current_schema()
  AND (t.tablename LIKE 'empty!_leg%' ESCAPE '!'
       OR t.tablename IN ('aircraft_availability_blocks','aircraft_availability','reservations','flight_requests'))
ORDER BY t.tablename, t.indexname;

SELECT ns.nspname AS schema_name, cls.relname AS table_name, trg.tgname,
       trg.tgenabled, p.proname AS function_name,
       pg_get_triggerdef(trg.oid, true) AS trigger_definition,
       pg_get_functiondef(p.oid) AS function_definition
FROM pg_trigger trg
JOIN pg_class cls ON cls.oid = trg.tgrelid
JOIN pg_namespace ns ON ns.oid = cls.relnamespace
JOIN pg_proc p ON p.oid = trg.tgfoid
WHERE NOT trg.tgisinternal AND ns.nspname = current_schema()
  AND cls.relname IN ('aircraft_availability_blocks','aircraft_availability')
ORDER BY cls.relname, trg.tgname;

-- FKs NOT VALID no prueban integridad de las filas existentes; cualquier fila es un bloqueo.
SELECT n.nspname, c.relname, con.conname, pg_get_constraintdef(con.oid, true)
FROM pg_constraint con
JOIN pg_class c ON c.oid = con.conrelid
JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE con.contype = 'f' AND NOT con.convalidated
  AND n.nspname = current_schema()
  AND (c.relname LIKE 'empty!_leg%' ESCAPE '!'
       OR c.relname IN ('aircraft_availability_blocks','charter_payment_exceptions'));
```

La salida de índices debe revisar `indisvalid=true` e `indisready=true`. La salida de constraints debe concordar con el DDL exacto de migraciones, incluyendo checks Charter. Los triggers deben aparecer habilitados (`O`/`A`) y asociados a sus funciones esperadas.

Conteos iniciales de bajo impacto y conteos exactos, por etapas:

```sql
-- Estimaciones estadísticas; no equivalen a conteo exacto.
SELECT schemaname, relname, n_live_tup, n_dead_tup, last_analyze, last_autoanalyze
FROM pg_stat_user_tables
WHERE schemaname = current_schema()
  AND (relname LIKE 'empty!_leg%' ESCAPE '!'
       OR relname IN ('aircraft_availability_blocks','reservations','flight_requests'))
ORDER BY relname;

-- Solo tras revisar estimaciones y fijar timeout apropiado: conteos exactos, sin datos personales.
SELECT 'empty_legs' AS table_name, count(*) AS row_count FROM empty_legs
UNION ALL SELECT 'empty_leg_publications', count(*) FROM empty_leg_publications
UNION ALL SELECT 'empty_leg_bookings', count(*) FROM empty_leg_bookings
UNION ALL SELECT 'empty_leg_passengers', count(*) FROM empty_leg_passengers
UNION ALL SELECT 'empty_leg_payment_attempts', count(*) FROM empty_leg_payment_attempts
UNION ALL SELECT 'empty_leg_refunds', count(*) FROM empty_leg_refunds
UNION ALL SELECT 'empty_leg_financial_exceptions', count(*) FROM empty_leg_financial_exceptions
UNION ALL SELECT 'empty_leg_payment_reconciliations', count(*) FROM empty_leg_payment_reconciliations
UNION ALL SELECT 'empty_leg_financial_audits', count(*) FROM empty_leg_financial_audits
UNION ALL SELECT 'charter_payment_exceptions', count(*) FROM charter_payment_exceptions
UNION ALL SELECT 'empty_leg_event_outbox', count(*) FROM empty_leg_event_outbox
UNION ALL SELECT 'empty_leg_notification_deliveries', count(*) FROM empty_leg_notification_deliveries
UNION ALL SELECT 'empty_leg_operational_completions', count(*) FROM empty_leg_operational_completions
UNION ALL SELECT 'empty_leg_reschedule_proposals', count(*) FROM empty_leg_reschedule_proposals;
```

Ejecutar conteos exactos solo después de confirmar existencia de todas las relaciones y estimaciones/carga; ajustar schema según lo observado. Si excede timeout/carga aceptable, detenerse y conservar la estimación. No listar folios, nombres de pasajeros, emails, datos financieros individuales ni filas completas.

Compatibilidad Charter y agenda compartida, exclusivamente agregada:

```sql
-- Histograma agregado para comprobar que estados existentes caben en los CHECK de la migración.
SELECT 'reservations.status' AS field, status, count(*) AS rows
FROM reservations GROUP BY status
UNION ALL
SELECT 'flight_requests.status', status, count(*)
FROM flight_requests GROUP BY status
UNION ALL
SELECT 'flight_requests.workflow_status', workflow_status, count(*)
FROM flight_requests GROUP BY workflow_status
ORDER BY field, status;

-- Conflictos activos en bloques cuando al menos uno es Empty Leg; no muestra IDs.
SELECT count(*) AS overlapping_shared_blocks
FROM aircraft_availability_blocks a
JOIN aircraft_availability_blocks b
  ON b.aircraft_id = a.aircraft_id AND b.id > a.id
 AND (a.empty_leg_id IS NOT NULL OR b.empty_leg_id IS NOT NULL)
 AND a.start_datetime < b.end_datetime AND a.end_datetime > b.start_datetime
WHERE (a.status IN ('active','booked') OR (a.status='held' AND a.hold_expires_at > now()))
  AND (b.status IN ('active','booked') OR (b.status='held' AND b.hold_expires_at > now()));

-- Solapamiento de bloque Empty Leg con agenda histórica.
SELECT count(*) AS overlapping_legacy_windows
FROM aircraft_availability_blocks b
JOIN aircraft_availability a ON a.aircraft_id = b.aircraft_id
 AND a.start_datetime < b.end_datetime AND a.end_datetime > b.start_datetime
WHERE b.empty_leg_id IS NOT NULL
  AND (b.status IN ('active','booked') OR (b.status='held' AND b.hold_expires_at > now()))
  AND lower(a.status) IN ('occupied','blocked','maintenance','inspection','repositioning','booked','held');
```

Validar primero tipos de fecha/status vistos en `information_schema` y contrastar estas consultas contra `guard_empty_leg_aircraft_window()`; cualquier conflicto se reporta para análisis, nunca se corrige ni elimina automáticamente. `convalidated=true` en las FKs demuestra validación hecha por PostgreSQL al crear/validar la restricción, pero hay que comprobar todas las FKs esperadas y su definición.

Cerrar la sesión con `ROLLBACK` (aunque la transacción sea read-only). No usar `SET ROLE` a un rol con escritura, funciones custom no revisadas, `CALL`, `DO`, `COPY`, ni sentencias DDL/DML.

## Flags y API

Flags definidos en `config/empty_legs.php` (defaults de código, no valor productivo):

| Variable | Default local de código | Estado efectivo Render |
|---|---:|---|
| `EMPTY_LEG_BOOKINGS_ENABLED` | false | No proporcionado/no confirmado |
| `EMPTY_LEG_PAYMENTS_ENABLED` | false | No proporcionado/no confirmado |
| `EMPTY_LEG_NOTIFICATIONS_ENABLED` | false | No proporcionado/no confirmado |
| `EMPTY_LEG_PUSH_ENABLED` | false | No proporcionado/no confirmado |
| `EMPTY_LEG_EMAIL_ENABLED` | false | No proporcionado/no confirmado |

No se identificó flag independiente para exposición del catálogo público. No asumir desactivación por los defaults. Antes de cualquier activación, aportar evidencia del estado de esos cinco nombres sin valores secretos y sin editar Environment.

GET de health ejecutados una vez después del despliegue reportado (respuesta actual durante esta fase): `/up` **200** (0,375 s hasta primer byte) y `/health` **200**, `status=ok`, `environment=production`, DB/storage/mail `ready=true`. No se capturaron encabezados ni cookies. Esto no demuestra el esquema ni un flujo autenticado.

No se realizaron pruebas autenticadas: no se proporcionaron sesiones/cuentas explícitamente autorizadas. Rutas GET locales para validación posterior; ejecutar una por vez con credenciales autorizadas fuera del chat, limitando la respuesta a código, resultado agregado y latencia:

| Rol | GET a usar | Qué observar |
|---|---|---|
| Proveedor aprobado | `/api/v1/operator/empty-legs`; `/api/v1/operator/empty-legs/{leg}`; `/api/v1/operator/empty-legs/{leg}/bookings`; `/api/v1/operator/empty-leg-bookings/{booking}`; `/api/v1/operator/empty-legs/financial-summary`; `/api/v1/operator/empty-legs/{leg}/financial-summary`; `/api/v1/operator/empty-leg-bookings/{booking}/payments`; `/api/v1/operator/empty-leg-bookings/{booking}/refunds`; `/api/v1/operator/empty-leg-bookings/{booking}/reschedule-proposals`; `/api/v1/operator/empty-leg-completions`; `/api/v1/operator/empty-leg-notifications` | aislamiento del proveedor, listado/detalle, reservas, lecturas financieras y operativas |
| Cliente autorizado | `/api/v1/client/empty-legs`; `/api/v1/client/empty-legs/{leg}`; `/api/v1/client/empty-leg-bookings`; `/api/v1/client/empty-leg-bookings/{booking}`; `/api/v1/client/empty-leg-bookings/{booking}/reschedule-proposals`; `/api/v1/client/empty-leg-bookings/{booking}/payment-availability`; `/api/v1/client/empty-leg-bookings/{booking}/payments`; `/api/v1/client/empty-leg-notifications` | catálogo elegible y solo las reservaciones propias; lecturas financieras sin crear intents |
| Administrador autorizado | `/api/v1/admin/empty-legs`; `/api/v1/admin/empty-legs/{leg}`; `/api/v1/admin/empty-leg-bookings`; `/api/v1/admin/empty-leg-bookings/{booking}`; `/api/v1/admin/empty-leg-reschedule-proposals`; `/api/v1/admin/empty-leg-completions`; `/api/v1/admin/empty-legs/financial-summary`; `/api/v1/admin/empty-leg-payments`; `/api/v1/admin/empty-leg-refunds`; `/api/v1/admin/empty-leg-financial-exceptions`; `/api/v1/admin/charter-payment-exceptions`; `/api/v1/admin/empty-leg-notifications` | scope administrador, estado consolidado y no exposición de client secrets/PII |

Rutas verificadas únicamente en el source local; antes de consultarlas comprobar parámetros válidos usando registros autorizados, sin publicar valores/IDs en el informe. Nunca enviar POST/PUT/PATCH/DELETE durante esta fase. Las rutas de finanzas listadas son GET. Para validar Charter, usar únicamente endpoints GET de lectura ya existentes y cuentas de rol autorizadas, sin consultar objetos de pasajeros ni cambiar estados; su cobertura real queda pendiente.

## Charter, integridad, logs y respaldos

- La migración `2026_12_11_000005_add_charter_payment_review_statuses` reemplaza CHECKs de `reservations.status`, `flight_requests.status` y `flight_requests.workflow_status`, permitiendo `payment_review_required` además de los valores enumerados. Que sus tres constraints estén aplicadas y validadas, y que los estados históricos sean compatibles, no se ha comprobado en producción.
- `2026_12_09_000004_protect_empty_leg_aircraft_windows` añade protección sobre las dos tablas de disponibilidad compartidas con Charter. Los triggers/función, estado `tgenabled`, filas y solapamientos no se inspeccionaron en DB.
- No se proporcionaron logs de deploy/runtime. Errores SQLSTATE, 500, workers, scheduler y fallos Charter quedan sin revisar; no se provocaron errores.
- No se proporcionaron datos del recurso PostgreSQL, versión, plan, backups, fecha/resultado del último respaldo ni prueba de restauración. No se hizo backup. El status Live/health no informa de un backup restaurable.
- Integridad referencial, claves huérfanas, índices inválidos, CHECKs no validados, duplicados, conteos exactos e integridad Charter quedan pendientes de consulta read-only autorizada.

## Estado Git actual y límites de cambios

Laravel se observó limpio en `cf2f4ba` antes de crear este informe. Este informe queda nuevo/no staged. Los estados y cambios locales de Vue/Flutter no se modificaron y se conservan según sus manifiestos 8B.1.2; sus HEAD locales siguen siendo `68d7e34` y `f991dcb` en la última verificación, sin consulta GitHub repetida. No se repitieron pruebas locales, no se reconstruyó AAB y no se cambió su SHA.

No hubo conexión DB, migraciones, Artisan, cambios de estructura/datos, credenciales, transacciones, llamadas de escritura HTTP, variables, reinicios, deploy, rollback, commit o push. Los únicos accesos productivos ejecutados fueron GET `/up` y `/health`; no se inició sesión. La configuración Live/commit/exitoso es información del Dashboard provista por el usuario. No se divulga secreto alguno.

## Evaluaciones y autorización necesaria

| Decisión | Dictamen |
|---|---|
| Verificación de commit desplegado | Coincide `cf2f4ba` según Dashboard informado por el usuario; SHA local completo es `cf2f4bae...`. Diff funcional contra `5c1bf1f`: ninguno. |
| Confirmar migraciones y esquema | Pendiente: **no conectado**; la afirmación de migración realizada no sustituye los catálogos/filas. |
| Estado de flags | **No confirmado**, faltan valores/estados redactados del Dashboard. |
| Charter y operaciones | **No confirmados**; requieren catálogos y GET autenticados autorizados. |
| Consolidar/publicar Vue y Flutter | **NO-GO para release/integración productiva** hasta comprobar contrato/API, esquema y scopes; la preparación local por grupos puede mantenerse separada. |
| Activar Empty Legs, apartados, finanzas | **NO-GO** hasta verificar flags, datos, protección Charter, scheduler/worker y flujos autenticados. Pagos/reembolsos permanecen apagados. |
| Preparar siguiente verificación DB (solo lectura) | **GO condicionado** a autorización explícita, identificación del recurso correcto y perfil de conexión dedicado read-only. |
| Desplegar, migrar, cambiar flags o hacer backup | **NO-GO en esta fase**; no se solicita ni ejecuta. |

Para avanzar con las consultas SQL de este documento, se requiere autorización expresa como: **“Autorizo una conexión directa exclusivamente de solo lectura al PostgreSQL de producción asociado al servicio `uber-aviones`, limitada a las consultas de verificación del documento 8B.2.2; no autorizo escrituras, migraciones, backups, cambios, ni operaciones de aplicación.”** La conexión debe llegar mediante un perfil local seguro de rol read-only, nunca pegando credenciales en el chat ni reutilizando el `.env` habitual. También hacen falta los valores de estado de los cinco flags (solo nombre y enabled/disabled/absent, sin revelar ningún otro valor) y una cuenta de prueba por rol autorizada si se desea verificación API autenticada. La fase se detiene aquí.
