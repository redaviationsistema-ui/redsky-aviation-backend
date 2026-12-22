# Generador administrativo de fixtures Charter TEST

## Endpoint

`POST /api/v1/admin/charter-test-fixtures`

Requiere `auth.token`, rol `admin` y middleware `charter.financial-admin:test_payment_admin` (allowlist `CHARTER_TEST_PAYMENT_ADMIN_USER_IDS`). Además, `CHARTER_TEST_FIXTURES_ENABLED` debe ser `true`; permanece deshabilitada por defecto.

Cabecera requerida: `Idempotency-Key` (8 a 200 caracteres).

JSON:

```json
{
  "client_id": 123,
  "origin": "MMMX",
  "destination": "KORD",
  "departure_at": "2030-01-15T10:00:00Z",
  "passengers": 2,
  "amount_minor": 250000,
  "currency": "USD",
  "reason": "Prueba sintética autorizada"
}
```

Respuesta `201` (o `200` en replay): `fixture` contiene `payment_mode=test`, IDs, código, monto menor, moneda, `replayed` y `payment_intent_created=false`. No devuelve credenciales ni secretos. El generador no crea PaymentIntents.

## Garantías

- Exige cliente activo y autorización TEST vigente bloqueada con `FOR UPDATE` durante la transacción.
- HMAC lógico de idempotencia (SHA-256) por cliente, comparación de huella del payload y rechazo `409` si se reutiliza la clave con parámetros distintos.
- Crea un usuario/proveedor sintético suspendido e inactivo, aeronave inactiva, vuelo, cotización, reservación y evidencia contractual sin envelope DocuSign.
- Todas las entidades nuevas quedan marcadas `is_test=true`; los importes y la moneda se fijan en cotización, solicitud, reservación y snapshot contractual.
- La auditoría se escribe en la misma transacción. Si falla, todo revierte.
- No se crean pagos, bloqueos de aeronave, eventos, notificaciones ni trabajos; no se contactan servicios externos.
- El resolver de pagos exige ámbito TEST coherente en reservación, solicitud, cotización, aeronave, proveedor y contrato, autorización activa y credenciales TEST configuradas.

## Migración pendiente

Se amplió `2026_12_22_000002_add_charter_stripe_mode_isolation.php` con `is_test` (predeterminado `false`) en proveedores, aeronaves y cotizaciones, más `fixture_fingerprint` nullable en solicitudes. No se añade migración separada ni se ejecuta ninguna migración en esta fase.

## A1: procedimiento futuro (requiere autorización explícita)

Identidad esperada del A1 local previamente preparado: PostgreSQL en `127.0.0.1:55433`, base `skygroup_a1_charter_test_fresh`, usuario `skygroup_a1_test`, directorio `/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data`. Antes de migrar, volver a verificar identidad con el runner protegido y asegurar respaldo lógico exclusivo de esa base.

En una copia de trabajo separada del commit base elegido, después de autorización específica, cargar el `.env.integration` local ignorado (credenciales sintéticas de A1) y ejecutar primero una consulta de identidad de solo lectura. No usar Render ni `.env` productivo. Comandos previstos:

```sh
set -a
source .env.integration
set +a
export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433 DB_DATABASE=skygroup_a1_charter_test_fresh DB_USERNAME=skygroup_a1_test DB_PERSISTENT=false DB_URL= DATABASE_URL=
export PGPASSWORD="$DB_PASSWORD"
psql -X -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc "select current_database()||'|'||current_user||'|'||host(inet_server_addr())||'|'||inet_server_port()||'|'||(select setting from pg_settings where name='data_directory')"
pg_dump -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh --format=custom --no-owner --no-privileges -f /tmp/skygroup-a1-before-charter-scope.dump
php artisan migrate --env=testing --database=pgsql --path=database/migrations/2026_12_22_000002_add_charter_stripe_mode_isolation.php
```

La primera salida debe coincidir exactamente con la identidad indicada arriba; revisar también ledger, huellas de esquema y filas antes de la migración. Si no coincide, detenerse. El comando se documenta pero no fue ejecutado.
2. Confirmar en el ledger la única migración nueva, verificar columnas `providers.is_test`, `aircraft.is_test`, `quotes.is_test`, `flight_requests.fixture_fingerprint` y `is_test` restante, índices/constraints, y comparar el conteo de tablas comerciales con la huella previa.
3. Ejecutar el perfil A1 protegido solo tras confirmar que su guard reconoce todas las columnas nuevas; repetir consulta de identidad y conteos.

Este archivo describe el procedimiento; no se ejecutó ningún comando de migración. Como la migración existente es forward-only, restauración ante error significa restaurar respaldo de A1, no ejecutar `down()`.
