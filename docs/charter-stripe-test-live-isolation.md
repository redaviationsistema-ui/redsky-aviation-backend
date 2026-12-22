# Aislamiento Charter Stripe TEST/LIVE

## Configuración

La selección la decide Laravel a partir de `reservations.is_test`, del marcador sintético `flight_requests.is_test`, de `reservation_contracts.is_test` y de una fila activa en `charter_test_payment_authorizations`. No se acepta un modo enviado por Flutter o Vue.

Variables requeridas:

```dotenv
CHARTER_PAYMENT_WRITES_ENABLED=false
CHARTER_LIVE_PAYMENTS_ENABLED=true
CHARTER_TEST_PAYMENTS_ENABLED=false
CHARTER_TEST_PAYMENT_ADMIN_USER_IDS=
STRIPE_SECRET_KEY=
STRIPE_PUBLISHABLE_KEY=
STRIPE_WEBHOOK_SECRET=
STRIPE_WEBHOOK_SECRET_MODE=live
STRIPE_TEST_SECRET_KEY=
STRIPE_TEST_PUBLISHABLE_KEY=
STRIPE_TEST_WEBHOOK_SECRET=
STRIPE_TEST_WEBHOOK_SECRET_MODE=test
```

Para un flujo TEST deben existir `sk_test_`, `pk_test_` y un secreto de firma de webhook TEST con modo explícito `test`. TEST no acepta `rk_test_`. LIVE usa exclusivamente las variables estándar y requiere `sk_live_` o `rk_live_`, `pk_live_` y webhook LIVE. No se usa `APP_ENV` para decidir el modo y no existe fallback entre conjuntos de credenciales.

## Rutas administrativas

Requieren `auth.token`, rol `admin` y el allowlist `CHARTER_TEST_PAYMENT_ADMIN_USER_IDS`:

| Método | Ruta | Uso |
| --- | --- | --- |
| GET | `/api/v1/admin/charter-test-payment-authorizations` | Listar autorizaciones y su estado actual. |
| PUT | `/api/v1/admin/charter-test-payment-authorizations/{user}` | Autorizar o reautorizar una cuenta `client`; JSON `{ "reason": "..." }`. |
| DELETE | `/api/v1/admin/charter-test-payment-authorizations/{user}` | Revocar; JSON `{ "reason": "..." }`. |

Las acciones quedan en `audit_logs`. La revocación impide adquirir nuevas generaciones TEST. No borra la autorización histórica asociada a una operación ya persistida.

## Barreras financieras

- Las operaciones se insertan con `stripe_mode`, `livemode`, referencia de autorización, importe, moneda e idempotency key antes de llamar a Stripe.
- Metadata incluye `financial_product=charter_reservation`, modo, livemode, IDs de reserva/solicitud/pago/operación y fingerprint financiero.
- PaymentIntent, Checkout, recuperación, reembolsos y conciliaciones usan el ámbito persistido. Modo nulo/ambiguo exige revisión.
- El webhook valida firma, livemode, modo persistido, ámbito de producto, metadata, IDs, importe, moneda y ledger de eventos. Un choque va a revisión.
- Webhooks de una operación TEST liquidan solo sus filas sintéticas, sin bloquear/liberar aeronaves ni notificar al proveedor. Los contratos TEST no generan documentos ni llamadas DocuSign.
- Las métricas y listados financieros productivos excluyen `reservations.is_test=true`; los pagos históricos sin modo permanecen sin clasificar y continúan incluidos en reportes de reservas LIVE no marcadas.

## Migración y A1

Estado histórico: esta migración sí fue aplicada al PostgreSQL A1 preparado (batch 3 en el baseline confirmado de Fase 5C.5.2D.3C.1). Añade marcadores con default `false`, autorización de cuentas, ámbito opcional en filas financieras y ledger, checks/índices PostgreSQL. Los registros Stripe existentes conservan `stripe_mode=NULL` y `livemode=NULL`; no hubo backfill de modo. `down()` es forward-only para no borrar trazabilidad financiera. Esto no confirma estado ni autorización de producción.

Lectura realizada en esta MacBook: `skygroup_a1_charter_test_fresh`, usuario `skygroup_a1_test`, `127.0.0.1:55433`, PostgreSQL 18.3, directorio `/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data`. La migración nueva no figura en el ledger y las tablas Charter de operaciones, pagos, excepciones y reembolsos tenían cero filas. Huellas de solo lectura de esta comprobación: ledger `9729ff810438d1a5a17907cb22cb6d69`; esquema `bad12f4940a3375e30eb514dbab7c8d2`; datos `21e8f0c82693781d165251217f17afe75124a38db2e2466593cf07a44058e29a`.

> Nota histórica: esas huellas son anteriores a que la migración Charter `2026_12_22_000002_add_charter_stripe_mode_isolation` se registrara en A1 y no representan el baseline aprobado más reciente. La referencia confirmada antes de la migración financiera fue ledger `e114bb95bf5c74885b0443e45aaa3ad6`, esquema `c0e254aa96ba961e61d09246481e775f` y datos `c074ddd85ddda1d58272301d729686c80aa7115cbd2e2466593cf07a44058e29a`.

Antes de aplicar la migración, se debe solicitar autorización expresa y guardar identidad, ledger, huella del esquema y huella de datos. Usar exclusivamente `.env.integration` con el runner A1 existente y una operación de migración limitada a la ruta exacta:

```sh
scripts/testing/run-a1-prepared-tests.sh
```

Este runner solo ejecuta PHPUnit contra el esquema preparado y bloquea si cambia identidad, ledger, esquema o filas; no aplica migraciones. La aplicación de la migración requiere un procedimiento A1 separado con comprobación previa de identidad y `php artisan migrate --path=database/migrations/2026_12_22_000002_add_charter_stripe_mode_isolation.php --force`, ejecutado únicamente después de la autorización pendiente. No usar `.env` normal, conexión Render ni `migrate` sin `--path`.

## Bloqueo de habilitación

Este cambio no incluye un mecanismo que cree/autorice una reservación Charter, solicitud de vuelo y contrato sintéticos. Los endpoints de autorización solo permiten autorizar cuentas; no convierten reservaciones existentes. La ruta de pago TEST queda cerrada hasta que un flujo administrativo de fixtures sintéticos cree de forma explícita esas entidades marcadas. La generación contractual real para una reservación TEST responde `409` deliberadamente. Por ello, no habilitar pagos TEST ni producción con este cambio aislado.
