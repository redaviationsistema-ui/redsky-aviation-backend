# Empty Legs: creación automática de inventario TEST

## Activación

La función está apagada de forma predeterminada. Para habilitarla en el servicio aislado de pruebas:

```dotenv
EMPTY_LEG_TEST_AUTO_INVENTORY_ENABLED=true
```

La habilitación no configura pagos. Las variables de pagos TEST y las autorizaciones persistidas existentes continúan siendo independientes. No habilitar esta variable en el servicio comercial LIVE.

## Un solo backend y PostgreSQL para TEST/LIVE

Empty Legs puede ejecutar TEST con `APP_ENV=production` sobre el backend y PostgreSQL habituales. No requiere `FINANCIAL_ENVIRONMENT=demo`, otro servicio Render ni otra base. `APP_ENV` no elige Stripe. Laravel obtiene el modo exclusivamente del ámbito persistido de la publicación/reservación y guarda el mismo valor en `empty_leg_bookings.is_test`, `empty_leg_payment_attempts.stripe_mode` y `financial_scope`. No se permite fallback entre credenciales TEST y LIVE.

Variables de configuración previstas (los secretos se cargan únicamente en el entorno de Render, nunca en repositorio ni respuestas API):

| Variable | Valor de habilitación | Efecto |
| --- | --- | --- |
| `EMPTY_LEG_BOOKINGS_ENABLED` | `true` | Permite crear reservaciones Empty Legs. |
| `EMPTY_LEG_PAYMENTS_ENABLED` | `true` | Switch maestro de pagos Empty Legs. |
| `EMPTY_LEG_TEST_PAYMENTS_ENABLED` | `true` | Permite nuevos pagos para reservaciones persistidas TEST. |
| `EMPTY_LEG_TEST_AUTO_INVENTORY_ENABLED` | `true` | Permite crear/reutilizar aeronaves sintéticas al guardar referencias autorizadas. |
| `EMPTY_LEG_LIVE_PAYMENTS_ENABLED` | `false` | Mantiene bloqueados nuevos pagos LIVE de Empty Legs. |
| `STRIPE_TEST_SECRET_KEY` | `sk_test_…` | Credencial secreta del gateway TEST. |
| `STRIPE_TEST_PUBLISHABLE_KEY` | `pk_test_…` | Clave publicable TEST. |
| `STRIPE_TEST_WEBHOOK_SECRET` | secreto `whsec_…` | Firma para eventos TEST. |
| `STRIPE_TEST_WEBHOOK_SECRET_MODE` | `test` | Obliga a que el modo del secreto webhook sea TEST. |

La disponibilidad del endpoint es informativa, no acredita conectividad. No se debe declarar Stripe operativo hasta completar un pago TEST y confirmar su efecto mediante el webhook TEST firmado. Mantener las variables Stripe LIVE ausentes o sin habilitar para Empty Legs; nunca copiar credenciales entre modos.

## Consulta de referencias y entorno financiero

`GET /api/v1/operator/empty-legs/test-inventory` usa `auth.token`, rol `provider` y la comprobación existente `operator.empty-leg-provider`. El endpoint requiere autorización TEST activa. Un proveedor LIVE o no autorizado recibe `403`; un proveedor TEST con autorización revocada recibe `404` por el middleware existente. La lista `source_aircraft` se consulta desde PostgreSQL y contiene únicamente aeronaves comerciales pertenecientes al proveedor autenticado (`is_empty_leg_test=false`). Un proveedor autorizado solo a TEST puede ver su flota de referencia aunque no tenga aprobación comercial.

HTTP `200`:

```json
{
  "success": true,
  "test_inventory": {
    "provider_authorized_scope": "test",
    "provider_authorized_scopes": ["test"],
    "source_aircraft_available": true,
    "source_aircraft_status": "available",
    "source_aircraft_count": 1,
    "feature_enabled": true,
    "traceability_schema_available": true,
    "generator_schema_available": true,
    "generator_available": true,
    "test_reference_aircraft_ids": [345],
    "generation_unavailable_reasons": [],
    "source_aircraft": [
      {
        "id": 345,
        "manufacturer": "Gulfstream",
        "model": "G280",
        "registration": "XA-ABC",
        "model_year": 2020,
        "category": "Midsize Jet",
        "capacity": 8,
        "range_km": 5000,
        "speed_kmh": 850,
        "base_airport_id": 1,
        "images": [{ "kind": "gallery", "image_url": "https://example.test/visible-aircraft-image.jpg", "is_main": true }],
        "test_reference_eligible": true,
        "publication_eligibility": { "aircraft_preflight_eligible": true, "reason_codes": [], "final_route_and_schedule_validation_required": true },
        "test_representation": null
      }
    ],
    "unavailable_reasons": [],
    "financial_environment": {
      "status": "available",
      "stripe_mode": "test",
      "product_configuration": { "product": "empty_legs", "bookings_enabled": true, "payments_enabled": true, "mode_payments_enabled": true },
      "credentials_compatible": true,
      "webhook_configured": true,
      "connectivity_verified": false,
      "payments_available": true,
      "unavailable_reasons": []
    }
  }
}
```

Each source item contains a whitelist of technical fields, the provider-owned registration, and only images marked visible to clients. `test_reference_eligible` is a preliminary TEST preflight and does not guarantee route or publication approval. `test_representation` is either `null` or a compact description of the reusable isolated synthetic aircraft traced to that source. No documents, subscriptions, credentials, hidden images or other-provider data are returned.

`source_aircraft_available/status/count` describe only the authenticated provider's fleet read. `traceability_schema_available` and `generator_schema_available` describe creation prerequisites separately. If `aircraft.test_source_aircraft_id` is missing, Laravel still returns owned real aircraft, marks TEST generation unavailable, and includes `empty_leg_test_schema_unavailable` in `generation_unavailable_reasons`. Stripe credentials, webhook or payment switches do not control fleet visibility. Financial availability is a separate diagnostic and does not guarantee that a future reservation is payable. Booking-specific amounts and actions are determined by the existing payment availability endpoint after a booking exists. `charter_test_payments_disabled` is a Charter-only reason and is excluded from this Empty Legs response.

Con el flag apagado la consulta devuelve `200`, `feature_enabled: false`, `generator_available: false` y `unavailable_reasons: ["empty_leg_test_auto_inventory_disabled"]`. También informa `empty_leg_test_schema_unavailable` si faltan tablas o columnas de aislamiento, idempotencia o auditoría. El estado financiero se informa por separado.

## Endpoint existente

`POST /api/v1/operator/empty-legs` usa la autenticación normal del proveedor. Se exige `Idempotency-Key` de 8 a 128 caracteres cuando se manda `aircraft_reference_id`.

Para LIVE, el contrato no cambia: se manda `aircraft_id` de una aeronave propia y Laravel crea una publicación comercial LIVE.

Para TEST, el proveedor debe tener autorización TEST activa en Laravel. Se manda `aircraft_reference_id` con el ID de una aeronave real que aparece en `source_aircraft`; `aircraft_id` y `aircraft_reference_id` son mutuamente excluyentes. Laravel vuelve a validar la propiedad y crea o reutiliza una aeronave sintética separada, inactiva, sin aprobación operativa, documentos ni suscripción. El cliente no elige un modo Stripe ni envía datos técnicos para la aeronave sintética.

El origen, destino, horarios, vencimiento de reservas, plazas, precio, moneda y anticipo se validan con las reglas del dominio Empty Legs. Publicar la borrador sigue siendo una transición existente: `POST /api/v1/operator/empty-legs/{id}/publish`.

## Solicitud TEST

```json
{
  "aircraft_reference_id": 345,
  "origin_airport_id": 1,
  "destination_airport_id": 2,
  "departure_at": "2027-01-15T16:00:00Z",
  "arrival_at": "2027-01-15T18:00:00Z",
  "booking_deadline_at": "2027-01-15T12:00:00Z",
  "offered_seats": 4,
  "price_per_seat_minor": 245000,
  "currency": "MXN",
  "deposit_percent": 50
}
```

Header requerido: `Idempotency-Key: <clave-estable-del-escenario-de-creación>`; los reintentos idénticos deben conservar la misma clave.

## Respuesta de creación

HTTP `201`:

```json
{
  "success": true,
  "empty_leg": {
    "id": 123,
    "aircraft": { "id": 456, "model": "G280 TEST", "category": "Midsize Jet", "capacity": 8 },
    "publication": { "status": "draft", "offered_seats": 4, "price_per_seat_minor": 245000, "currency": "MXN", "deposit_percent": 50 },
    "is_test": true,
    "financial_scope": "test",
    "provider_id": 77
  },
  "financial_scope": "test",
  "test_inventory": {
    "source_aircraft_id": 345,
    "aircraft_id": 456,
    "aircraft_created": true,
    "synthetic": true,
    "operationally_approved": false,
    "documents_created": false,
    "subscriptions_created": false
  }
}
```

`empty_leg` conserva el representador existente; campos no mostrados arriba, como rutas y horas, se devuelven igual que para el flujo actual. Repetir igual clave y cuerpo devuelve el resultado almacenado. La misma clave con un cuerpo distinto devuelve `409 IDEMPOTENCY_KEY_REUSED`.

## Listado y detalle del operador

El listado existente `GET /api/v1/operator/empty-legs` y el detalle `GET /api/v1/operator/empty-legs/{id}` conservan sus envolturas y añaden `is_test` y `financial_scope` en cada `empty_leg`. Ambos campos proceden del ámbito persistido `empty_legs.is_test`, nunca del modelo, nombre o matrícula:

```json
{
  "success": true,
  "empty_legs": {
    "current_page": 1,
    "data": [
      {
        "id": 123,
        "is_test": true,
        "financial_scope": "test",
        "aircraft": { "id": 456, "model": "G280 TEST", "category": "Midsize Jet", "capacity": 8 },
        "origin_airport": { "id": 1, "iata": "MEX", "icao": "MMMX", "name": "Aeropuerto TEST origen", "city": "Ciudad de México", "country": "MX", "timezone": "America/Mexico_City", "catalog_timezone": "America/Mexico_City" },
        "destination_airport": { "id": 2, "iata": "GDL", "icao": "MMGL", "name": "Aeropuerto TEST destino", "city": "Guadalajara", "country": "MX", "timezone": "America/Mexico_City", "catalog_timezone": "America/Mexico_City" },
        "origin_timezone": "America/Mexico_City",
        "destination_timezone": "America/Mexico_City",
        "departure_at": "2027-01-15T16:00:00.000000Z",
        "arrival_at": "2027-01-15T18:00:00.000000Z",
        "deleted_at": null,
        "provider_id": 77,
        "publication": {
          "status": "draft",
          "display_status": "draft",
          "archived_at": null,
          "offered_seats": 4,
          "price_per_seat_minor": 245000,
          "currency": "MXN",
          "deposit_percent": 50,
          "booking_deadline_at": "2027-01-15T12:00:00.000000Z",
          "published_at": null,
          "held_seats": 0,
          "confirmed_seats": 0,
          "available_seats": 4,
          "availability_status": "off_sale",
          "allowed_actions": ["edit", "publish", "pause", "cancel", "delete", "force_delete"],
          "cancelled_at": null,
          "cancellation_reason": null
        }
      }
    ],
    "first_page_url": "https://api.example.test/api/v1/operator/empty-legs?page=1",
    "from": 1,
    "last_page": 1,
    "last_page_url": "https://api.example.test/api/v1/operator/empty-legs?page=1",
    "links": [
      { "url": null, "label": "&laquo; Previous", "active": false },
      { "url": "https://api.example.test/api/v1/operator/empty-legs?page=1", "label": "1", "active": true },
      { "url": null, "label": "Next &raquo;", "active": false }
    ],
    "next_page_url": null,
    "path": "https://api.example.test/api/v1/operator/empty-legs",
    "per_page": 20,
    "prev_page_url": null,
    "to": 1,
    "total": 1
  }
}
```

El objeto `empty_leg` de la respuesta de detalle tiene la misma forma, sin envoltura de paginación. La respuesta de detalle completa es `{"success":true,"empty_leg":{...objeto de data...}}`. En LIVE se devuelve `is_test: false` y `financial_scope: "live"`.

## Publicación

La creación devuelve un borrador. El operador autorizado publica con:

```http
POST /api/v1/operator/empty-legs/123/publish
Authorization: Bearer <token del proveedor>
Accept: application/json
```

HTTP `200` devuelve `{"success":true,"empty_leg":{...}}`; el objeto lleva `publication.status: "published"`, `is_test: true` y `financial_scope: "test"` para un tramo TEST. Esta es la transición existente `/{leg}/{action}` con `action=publish`. Laravel vuelve a comprobar ámbito, elegibilidad sintética, capacidad, ruta, horarios, disponibilidad y solapamientos. No se llama a DocuSign ni se habilitan operaciones aéreas reales.

Errores de transición: `404` si el tramo no pertenece al proveedor o su autorización TEST está revocada; `409` si la transición no es válida o falla elegibilidad/disponibilidad; `401/403` para token, rol o autorización inválidos.

## Errores

- `403 EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED`: sin autorización TEST vigente.
- `404 EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED`: proveedor previamente clasificado TEST cuya autorización fue revocada.
- `503 EMPTY_LEG_TEST_AUTO_INVENTORY_DISABLED`: feature flag apagada.
- `422` de validación: referencia no permitida, valores o reglas de publicación inválidos.
- `409`: clave de idempotencia reutilizada con otro cuerpo o reglas de dominio.

Ejemplo de autorización denegada (`403`):

```json
{
  "success": false,
  "code": "FORBIDDEN",
  "message": "EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED"
}
```

Una clasificación TEST revocada devuelve `404` con `code: "RESOURCE_NOT_FOUND"`. Validación de campos devuelve `422`:

```json
{
  "success": false,
  "message": "Datos invalidos.",
  "errors": {
    "aircraft_reference_id": ["The selected source aircraft is invalid or does not belong to this provider."]
  }
}
```

Una clave idempotente reutilizada con un cuerpo distinto devuelve `409`:

```json
{
  "success": false,
  "code": "IDEMPOTENCY_KEY_REUSED",
  "message": "La clave de idempotencia ya fue utilizada con otros datos."
}
```

Con el generador deshabilitado, la creación TEST responde `503` sin exponer configuración interna; la consulta GET permanece disponible e informa el flag apagado. Los errores no incluyen credenciales ni otros datos de proveedor.

Respuesta 503 filtrada por el manejador global de excepciones:

```json
{
  "success": false,
  "code": "INTERNAL_ERROR",
  "message": "Error interno del servidor."
}
```

Un proveedor TEST puede administrar únicamente su catálogo TEST. El middleware comercial existente sigue exigiendo aprobación para LIVE; rutas de finalización operacional y procesos financieros conservan sus guardas y no convierten inventario LIVE a TEST.
