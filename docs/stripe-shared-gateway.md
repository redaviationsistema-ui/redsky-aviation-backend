# Stripe gateway compartido

Charter y Empty Legs usan `App\Servicios\Pagos\StripePaymentGateway` para transporte Stripe y resolución de credenciales. El gateway recibe `test` o `live` únicamente de servicios del backend que ya validaron el alcance persistido de la reserva, pago u operación.

## Responsabilidades

- `CharterStripeModeResolver` conserva las reglas Charter y resuelve el modo desde `reservations.is_test`, las referencias sintéticas relacionadas y la operación existente.
- `EmptyLegPaymentService` conserva las reglas de anticipos, saldo, reservas y booking Empty Legs; su adapter `StripeEmptyLegPaymentGateway` delega llamadas Stripe al gateway compartido.
- El webhook `/api/v1/webhooks/stripe` valida firmas por secreto y modo mediante el mismo gateway. La confirmación continúa separada por módulo y verifica `livemode`, identidad, importe, moneda y alcance persistido.
- Las claves secretas solo se leen en Laravel. `publishableKey()` solo puede devolver la clave publicable del modo resuelto por el servidor.

## Configuración

Mantener los nombres existentes en el servicio Laravel de Render:

| Modo | Variables requeridas |
| --- | --- |
| LIVE | `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_WEBHOOK_SECRET_MODE=live` |
| TEST | `STRIPE_TEST_SECRET_KEY`, `STRIPE_TEST_PUBLISHABLE_KEY`, `STRIPE_TEST_WEBHOOK_SECRET`, `STRIPE_TEST_WEBHOOK_SECRET_MODE=test` |

Los gates de producto siguen independientes: `CHARTER_LIVE_PAYMENTS_ENABLED`, `CHARTER_TEST_PAYMENTS_ENABLED`, `CHARTER_PAYMENT_WRITES_ENABLED`, `EMPTY_LEG_LIVE_PAYMENTS_ENABLED`, `EMPTY_LEG_TEST_PAYMENTS_ENABLED` y `EMPTY_LEG_PAYMENTS_ENABLED`. No habilitar un gate por el mero hecho de tener credenciales configuradas.

## Comprobación antes de desplegar

1. Verificar la reserva y su alcance `is_test` en una base de datos de staging confirmada. No inferir el alcance desde IDs o del payload Flutter/Vue.
2. Confirmar que el grupo de credenciales y el secreto webhook coinciden con el modo persistido.
3. Desplegar el código con gates actuales intactos y ejecutar pruebas con mocks.
4. Revisar el `code` seguro de preflight y el log estructurado de una solicitud autorizada antes de cambiar cualquier gate.
5. Habilitar pagos solo mediante el proceso operativo autorizado. No reutilizar una operación existente con otro modo.
