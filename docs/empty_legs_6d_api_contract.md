# Empty Legs 6D — reembolsos y conciliación

Base `/api/v1`. Todas las cantidades son enteros en unidades monetarias menores; monedas se procesan por separado (`MXN`, `USD`). Los timestamps son ISO-8601 UTC. Las rutas requieren `Authorization: Bearer <token>`.

## Permisos

- Cliente: solo puede recuperar su PaymentIntent mediante la ruta de recuperación de su propia reservación.
- Proveedor aprobado: lectura limitada a sus publicaciones y reservaciones. Los pagos y reembolsos no incluyen IDs Stripe ni secretos.
- Administrador: puede leer el historial Empty Legs y el resumen global.
- Escrituras financieras administrativas (solicitar reembolso, conciliar, resolver excepción) requieren además que el ID del usuario esté en `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS`. La lista está vacía por defecto; ser administrador por sí solo no autoriza operar dinero.
- Excepciones Charter se pueden leer con rol admin; su reconciliación requiere el permiso financiero. La reconciliación no confirma vuelos ni genera reembolsos.

## Proveedor

| Método y ruta | Respuesta |
|---|---|
| `GET /operator/empty-legs/financial-summary` | Totales por moneda de sus publicaciones |
| `GET /operator/empty-legs/{leg}/financial-summary` | Totales de una publicación propia; otra publicación responde 404 |
| `GET /operator/empty-leg-bookings/{booking}/payments` | Intentos de pago de una reservación propia |
| `GET /operator/empty-leg-bookings/{booking}/refunds` | Historial de reembolsos de una reservación propia |

Ejemplo de resumen:

```json
{
  "success": true,
  "currencies": {
    "MXN": {
      "booking_count": 12,
      "contracted_minor": 5880000,
      "received_minor": 2940000,
      "refunded_minor": 245000,
      "net_received_minor": 2695000,
      "outstanding_minor": 1470000,
      "pending_refund_obligations_minor": 50000,
      "open_exceptions": 1,
      "processing_payments": 2,
      "settled_bookings": 4
    },
    "USD": { "booking_count": 0, "contracted_minor": 0, "received_minor": 0, "refunded_minor": 0, "net_received_minor": 0, "outstanding_minor": 0, "pending_refund_obligations_minor": 0, "open_exceptions": 0, "processing_payments": 0, "settled_bookings": 0 }
  }
}
```

## Administración de Empty Legs

| Método y ruta | Autorización |
|---|---|
| `GET /admin/empty-legs/financial-summary` | Admin |
| `GET /admin/empty-leg-payments[?filters]` | Admin, paginado |
| `GET /admin/empty-leg-payments/{payment}` | Admin |
| `GET /admin/empty-leg-refunds[?filters]` | Admin, paginado |
| `GET /admin/empty-leg-refunds/{refund}` | Admin |
| `GET /admin/empty-leg-financial-exceptions[?filters]` | Admin, paginado |
| `GET /admin/empty-leg-financial-exceptions/{exception}` | Admin |
| `POST /admin/empty-leg-payments/{payment}/refunds` | Permiso financiero + `Idempotency-Key` |
| `POST /admin/empty-leg-payments/{payment}/reconcile` | Permiso financiero |
| `POST /admin/empty-leg-refunds/{refund}/reconcile` | Permiso financiero |
| `POST /admin/empty-leg-financial-exceptions/{exception}/resolve` | Permiso financiero |

Filtros admitidos: `provider_id`, `publication_id`, `booking_id`, `operational_status`, `financial_status`, `currency`, `purpose`, `payment_status`, `booking_from`, `booking_to`, `payment_from`, `payment_to`, `refund_status`, `refund_from`, `refund_to`, `exception_status`, `exception_type`, `per_page` (1–100). Cada lista pagina en servidor. `booking_from/to` usan fecha de creación; `payment_from/to`, fecha de pago; `refund_from/to`, fecha de éxito del reembolso. Los parámetros aplicables se validan y los filtros no aplicables al recurso se ignoran solo cuando no forman parte de su consulta.

Los totales incluyen todas las reservaciones existentes, incluso vencidas y canceladas, en contratos, cobros y devoluciones. El saldo pendiente efectivo suma reservaciones confirmadas y apartados aún vigentes, excluye vencidos/cancelados. No representa pago al proveedor, comisión ni saldo liquidable. Las obligaciones de reembolso incluyen `pending`, `processing` y `failed` hasta resolución verificable. “Liquidadas” significa `financial_status=paid`.

## Solicitar reembolso total o parcial

```http
POST /api/v1/admin/empty-leg-payments/{uuid}/refunds
Authorization: Bearer <token-financiero>
Idempotency-Key: refund-9f81d2a7-001
Content-Type: application/json
```

```json
{"amount_minor":25000,"reason":"Reembolso parcial autorizado por finanzas"}
```

Respuesta HTTP 202:

```json
{"success":true,"refund":{"id":"f7d77cbc-6a2d-4b6e-bffe-87cb782ac3c4","booking_id":531,"payment_id":"c0657a69-2079-4f98-91bc-8ea90e47ff6e","amount_minor":25000,"currency":"MXN","status":"succeeded","reason":"admin_requested","reason_details":"Reembolso parcial autorizado por finanzas","failure_code":null,"requested_at":"2026-12-11T20:00:00Z","refunded_at":"2026-12-11T20:00:02Z"}}
```

El servidor guarda primero la obligación, valida dinero efectivamente recibido y suma reembolsos exitosos más todas las obligaciones aún abiertas. Serializa solicitudes por reservación/pago en PostgreSQL. La misma clave y carga útil repite la misma obligación; usar la clave con otro pago, importe o motivo produce 409. El administrador debe enviar siempre el motivo. La devolución no modifica el número de pasajeros.

## Conciliación y recuperación del cliente

- La conciliación de pago solo consulta el PaymentIntent existente o lo busca por metadata del intento; nunca crea otro cobro. Una referencia externa no localizada produce `not_found` y deja evidencia de revisión.
- La conciliación de devolución solo consulta el Refund existente por ID o metadata UUID; nunca crea otra devolución. Una ausencia conserva la obligación y genera excepción abierta.
- PaymentIntents y Refunds sin asociación exacta generan una reconciliación/excepción, sin adjuntar automáticamente al último registro.
- `POST /client/empty-leg-bookings/{booking}/payments/{payment}/recover` es solo para el titular, hasta 6/minuto. Sin body. Devuelve el `client_secret` existente únicamente para un intento Test Mode `requires_action` con metadata, importe, moneda, dueño y vigencia verificados. Respuesta `Cache-Control: no-store, private`; no se crea PaymentIntent.

## Excepciones Charter

- `GET /admin/charter-payment-exceptions` lista obligaciones de pago Charter con conflicto operativo.
- `POST /admin/charter-payment-exceptions/{id}/reconcile` observa Stripe, escribe auditoría y mantiene la excepción abierta. Mientras no exista política aprobada de reembolso/operación, no activa la reservación ni inicia devolución.
- Ante choque después de éxito externo, se persiste `payments.status=paid`, el estado `payment_review_required` y una fila en `charter_payment_exceptions`. No se crea el bloqueo Charter si la aeronave ya está ocupada; no se libera ni modifica el bloqueo de Empty Legs.

## Auditoría y privacidad

`empty_leg_financial_audits` almacena actor, acción, recurso, correlación, motivo, estado anterior/posterior y resultado. Nunca persiste client secrets, claves privadas ni tarjetas. Las vistas de proveedor y administrador no muestran client secrets, ID de PaymentIntent, ID de Refund ni claves idempotentes.

Errores principales: 401 autenticación; 403 rol o permiso financiero; 404 recurso ajeno/no existente; 409 obligación no reembolsable, payload idempotente distinto o excepción aún no resoluble; 422 validación/importe excedido; 429 límite de frecuencia; 503 proveedor Stripe no disponible. Los cobros siguen protegidos por las banderas `EMPTY_LEG_BOOKINGS_ENABLED=false` y `EMPTY_LEG_PAYMENTS_ENABLED=false` por defecto. La pasarela Stripe solo acepta claves Test Mode.

## Integración Vue y Flutter

Vue puede reemplazar sus totales de página por `/admin/empty-legs/financial-summary` y usar los endpoints administrativos paginados para filtros e historial. Acciones de escritura deben mostrarse solo a usuarios autorizados por backend; no se debe asumir que todo admin tiene permiso financiero.

Flutter puede usar `/client/empty-leg-bookings/{booking}/payments/{payment}/recover` cuando perdió su clave idempotente local. Debe mantener el secreto solo en memoria y seguir considerando al backend/webhook como fuente autoritativa.

No se modificaron Vue ni Flutter durante esta fase.
