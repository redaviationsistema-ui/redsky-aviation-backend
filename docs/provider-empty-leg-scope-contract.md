# Contrato de ámbitos Empty Legs para proveedores

Todos los ámbitos se resuelven en Laravel para el proveedor autenticado. La aprobación comercial y la autorización TEST son concesiones independientes. Ningún correo, nombre o ID específico asigna acceso.

## Capacidades

`GET /api/v1/operator/empty-legs/provider-capabilities` requiere token de proveedor. Devuelve solo métricas del proveedor asociado al token:

```json
{
  "provider_capabilities": {
    "provider_id": 123,
    "commercial": { "status": "pending", "approved": false },
    "test": {
      "authorized": true,
      "authorization_revoked": false,
      "generator_enabled": true,
      "generator_available": true
    },
    "allowed_scopes": ["test"],
    "scope_selection_required": false,
    "inventory": {
      "commercial_aircraft_count": 0,
      "synthetic_test_aircraft_count": 1,
      "commercial_publication_count": 0,
      "test_publication_count": 1
    },
    "unavailable_reasons": { "live": ["provider_commercial_approval_required"], "test": [] }
  }
}
```

`GET /api/v1/operator/empty-legs/test-inventory` devuelve las plantillas técnicas permitidas y únicamente aeronaves sintéticas propias reutilizables. Requiere autorización TEST activa y generador habilitado. La respuesta contiene `provider_authorized_scope`, `feature_enabled`, `generator_available`, `references`, `unavailable_reasons` y `financial_environment`. No representa la disponibilidad de una reservación.

## Crear, listar y consultar

`POST /api/v1/operator/empty-legs` mantiene un contrato aditivo:

- LIVE: `aircraft_id` debe identificar una aeronave comercial propia (`is_empty_leg_test=false`) y el proveedor debe tener aprobación comercial.
- TEST: `aircraft_reference` debe coincidir con una referencia técnica permitida; `Idempotency-Key` es obligatorio; el proveedor debe tener autorización TEST activa y el generador habilitado.
- Si se envían ambos identificadores o el ámbito no corresponde al recurso, Laravel rechaza la solicitud. El cliente no selecciona credenciales Stripe.
- Campos comerciales compartidos: `origin_airport_id`, `destination_airport_id`, `departure_at`, `arrival_at`, `booking_deadline_at`, `offered_seats`, `price_per_seat_minor`, `currency`, `deposit_percent`.

El listado `GET /api/v1/operator/empty-legs?scope=live|test` acepta filtro opcional `scope`. Sin filtro devuelve los ámbitos autorizados. Listado, detalle y respuesta de creación exponen `is_test` y `financial_scope`, persistidos a partir de la aeronave, no derivados de su nombre.

La publicación se realiza con la transición existente `POST /api/v1/operator/empty-legs/{leg}/publish`. Laravel revalida propiedad, ámbito, autorización vigente y precondiciones de publicación; la UI no puede convertir un borrador LIVE a TEST ni a la inversa.

El catálogo de clientes mantiene la separación: las cuentas LIVE no reciben Legs TEST; clientes con autorización TEST activa reciben el catálogo TEST. Las reservas guardan el ámbito de la publicación. Stripe, contratos y notificaciones se resuelven a partir de ese ámbito persistido, sin fallback.

## Administración

En el módulo actual **Proveedores TEST**, consultar el directorio y autorizar o revocar al proveedor mediante los endpoints administrativos existentes:

- `GET /api/v1/admin/empty-legs/test-access/providers`
- `POST /api/v1/admin/empty-legs/test-access/providers` con `provider_id` y `reason`
- `POST /api/v1/admin/empty-legs/test-access/providers/{provider}/revoke` con `reason`
- `GET /api/v1/admin/empty-legs/test-access/audit`

Laravel requiere los permisos financieros administrativos existentes para cada acción. La decisión guarda actor, motivo y estado; no aprueba comercialmente, reclasifica ni altera aeronaves, publicaciones o reservaciones existentes. El flag `EMPTY_LEG_TEST_AUTO_INVENTORY_ENABLED` se habilita por separado y permanece apagado salvo configuración explícita.

## Sin migración nueva

La implementación usa `empty_leg_test_providers` y `aircraft.is_empty_leg_test` existentes. No agrega migraciones ni cambia el esquema de producción.
