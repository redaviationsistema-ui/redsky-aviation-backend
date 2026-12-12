# Empty Legs 6A.1 — contratos financieros

Base: `/api/v1`. Todas las fechas son ISO-8601 UTC (`Z`). Montos están en unidades menores (centavos). Solicitudes autenticadas requieren `Authorization: Bearer <token>` de cliente; nunca enviar claves Stripe secret desde Flutter.

## Estados y reglas

- Propósitos: `deposit`, `full`, `balance`.
- Intentos: `creating`, `pending`, `requires_action`, `processing`, `succeeded`, `failed`, `cancelled`. Los primeros cuatro representan un intento activo.
- Estados financieros de la reserva: `unpaid`, `processing`, `partially_paid`, `paid`, `refund_pending`, `partially_refunded`, `refunded`, `review_required`.
- Solo `payment-intents` puede devolver `client_secret`, y solo al dueño autenticado de la reservación al crear o recuperar su intento autorizado. Nunca se persiste ni aparece en listados, detalle, proveedor o administrador.
- El servidor determina importe y moneda. Se aceptan MXN y USD. PaymentIntents usan `automatic_payment_methods` con redirecciones deshabilitadas; el conjunto permitido se configura en Stripe para mantener los métodos compatibles con la retención de 15 minutos. El servidor no fija `payment_method_types`.
- Flutter debe persistir localmente su `Idempotency-Key` hasta resolver el intento. Si cierra PaymentSheet o pierde conexión, primero consulta disponibilidad y pagos; si existe `active_attempt`, consulta su detalle y llama `reconcile`. No cree otro intento ni declare la reserva confirmada según la pantalla de PaymentSheet. Tras PaymentSheet vuelva a consultar el detalle y la reserva; Laravel y el webhook son autoritativos.

## Disponibilidad

`GET /client/empty-leg-bookings/{booking}/payment-availability`

```json
{
  "success": true,
  "availability": {
    "booking_id": 531,
    "booking_status": "held",
    "financial_status": "unpaid",
    "currency": "MXN",
    "total_minor": 490000,
    "paid_minor": 0,
    "refunded_minor": 0,
    "outstanding_minor": 490000,
    "next_payment_minor": 245000,
    "passengers_required": 2,
    "passengers_complete": true,
    "expires_at": "2026-12-11T20:15:00Z",
    "balance_due_at": null,
    "server_time": "2026-12-11T20:00:00Z",
    "actions": {
      "deposit": {"allowed": true, "amount_minor": 245000},
      "full": {"allowed": true, "amount_minor": 490000}
    },
    "unavailable_reasons": [],
    "active_attempt": null
  }
}
```

`next_payment_minor` es `null` cuando no hay acción permitida. `actions` contiene solo propósitos válidos. Razones comunes: `payments_disabled`, `bookings_disabled`, `production_payments_blocked`, `payment_migrations_missing`, `stripe_test_key_required`, `passengers_incomplete`, `publication_unavailable`, `hold_expired`, `balance_deadline_passed`, `payment_attempt_in_progress`, `financial_review_required`, `amount_below_or_above_stripe_limit`.

## Crear o recuperar PaymentIntent

`POST /client/empty-leg-bookings/{booking}/payment-intents`

Headers: `Idempotency-Key: <valor estable, 8–255 caracteres>`

```json
{"purpose":"deposit"}
```

Respuesta HTTP 201 (un replay de la misma clave/propósito devuelve el mismo intento):

```json
{
  "success": true,
  "payment": {
    "id": "c0657a69-2079-4f98-91bc-8ea90e47ff6e",
    "purpose": "deposit",
    "status": "requires_action",
    "stripe_status": "requires_payment_method",
    "currency": "MXN",
    "amount_requested_minor": 245000,
    "amount_received_minor": 0,
    "amount_received_currency": null,
    "failure_code": null,
    "paid_at": null,
    "created_at": "2026-12-11T20:00:00Z",
    "refunds": []
  },
  "client_secret": "pi_…_secret_…",
  "server_time": "2026-12-11T20:00:01Z"
}
```

El `client_secret` de arriba es ilustrativo; nunca guardarlo en logs, analítica o almacenamiento compartido. En una respuesta incierta HTTP 503 (`PAYMENT_CREATION_UNCERTAIN`), repetir exactamente la misma solicitud y clave o reconciliar; no crear otra clave. Después de 23 horas sin referencia Stripe, el servidor no crea otro intento automáticamente y responde `PAYMENT_CREATION_REQUIRES_REVIEW`.

## Listar pagos

`GET /client/empty-leg-bookings/{booking}/payments`

```json
{"success":true,"payments":[{"id":"c0657a69-2079-4f98-91bc-8ea90e47ff6e","purpose":"deposit","status":"succeeded","stripe_status":"succeeded","currency":"MXN","amount_requested_minor":245000,"amount_received_minor":245000,"amount_received_currency":"MXN","failure_code":null,"paid_at":"2026-12-11T20:01:00Z","created_at":"2026-12-11T20:00:00Z","refunds":[]}],"server_time":"2026-12-11T20:01:01Z"}
```

## Consultar pago

`GET /client/empty-leg-bookings/{booking}/payments/{payment}`

```json
{"success":true,"payment":{"id":"c0657a69-2079-4f98-91bc-8ea90e47ff6e","purpose":"deposit","status":"succeeded","stripe_status":"succeeded","currency":"MXN","amount_requested_minor":245000,"amount_received_minor":245000,"amount_received_currency":"MXN","failure_code":null,"paid_at":"2026-12-11T20:01:00Z","created_at":"2026-12-11T20:00:00Z","refunds":[]}}
```

Detalle y lista excluyen `client_secret`, PaymentIntent ID y claves de idempotencia. Un pago fuera del ámbito del cliente produce 404.

## Conciliar

`POST /client/empty-leg-bookings/{booking}/payments/{payment}/reconcile`

Sin cuerpo. HTTP 200 devuelve el intento bajo `payment`, además de `client_secret: null` y `server_time`:

```json
{"success":true,"payment":{"id":"c0657a69-2079-4f98-91bc-8ea90e47ff6e","purpose":"deposit","status":"succeeded","stripe_status":"succeeded","currency":"MXN","amount_requested_minor":245000,"amount_received_minor":245000,"amount_received_currency":"MXN","failure_code":null,"paid_at":"2026-12-11T20:01:00Z","created_at":"2026-12-11T20:00:00Z","refunds":[]},"client_secret":null,"server_time":"2026-12-11T20:01:01Z"}
```

Errores de dominio: 409 `PAYMENT_ATTEMPT_IN_PROGRESS`, `PAYMENT_NOT_AVAILABLE`, `IDEMPOTENCY_KEY_REUSED`, `PAYMENT_REFERENCE_NOT_READY`, `PAYMENT_CREATION_REQUIRES_REVIEW`; 422 `INVALID_IDEMPOTENCY_KEY` o validación; 503 `EMPTY_LEG_PAYMENTS_UNAVAILABLE`, `PAYMENT_CREATION_UNCERTAIN`, `STRIPE_CLIENT_SECRET_UNAVAILABLE`, `PAYMENT_RECONCILIATION_UNAVAILABLE`. Respuestas de error tienen `{ "success": false, "code": "…", "message": "…" }`, salvo validaciones Laravel que devuelven `errors`.

## Paneles Vue (contrato compartido)

La reserva incorpora `financial.status`, `paid_minor`, `refunded_minor`, `net_paid_minor`, `outstanding_minor` y `balance_due_at`. Recursos de proveedor/administrador pueden consultar folio, reserva, pasajeros según autorización, estados financieros y montos. Nunca incluyen `client_secret`, ID de PaymentIntent, claves de idempotencia o referencias privadas de Stripe. No existe endpoint financiero administrativo/proveedor en esta fase; estas superficies son campos del recurso de reservación disponible bajo sus rutas actuales.
