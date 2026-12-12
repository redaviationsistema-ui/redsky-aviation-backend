# Empty Legs Fase 7A — eventos, notificaciones y operación

Este contrato describe las rutas y el procesamiento implementados en Laravel. Las rutas están bajo `/api/v1`. No cambia las aplicaciones Vue ni Flutter. Los pagos, apartados, correo y push permanecen desactivados en la configuración local de Fase 7A.

## Entorno local aislado

La configuración de desarrollo de esta fase está en `.env.testing`, excluido de Git. No reemplaza `.env`. Laravel se verificó con `APP_ENV=testing`, PostgreSQL `127.0.0.1:5432`, base `empty_legs_7a_local_20261212`, rol `sky_legs_7a_local` sin privilegios de administración y aislamiento `read committed`. `DB_URL` y `DATABASE_URL` están vacíos en este archivo, por lo que no hay fallback a Render.

Comandos locales:

```sh
APP_ENV=testing php artisan --env=testing migrate:status
APP_ENV=testing php artisan --env=testing serve --host=127.0.0.1 --port=8000
```

La cola está configurada como `sync` en `.env.testing`; no hace falta un worker local. Para probar un worker real en un entorno aislado, usar una cola local persistente (`database` o Redis) antes de ejecutar `queue:work`. Los canales externos tienen flags falsos y credenciales vacías.

## Esquema persistente

Las migraciones aditivas nuevas son:

- `2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries`: `empty_leg_event_outbox` conserva el evento de dominio, agregado, clave idempotente, estado, intentos, disponibilidad, fecha de proceso y error técnico saneado. `empty_leg_notification_deliveries` conserva un registro por evento, usuario, canal y dispositivo, con clave idempotente, intentos y estado.
- `2026_12_12_000002_create_empty_leg_operational_records`: `empty_leg_operational_completions` conserva el cierre operativo explícito sin alterar estados financieros. `empty_leg_reschedule_proposals` conserva propuesta, horario original/propuesto, motivo, autor y decisión del cliente.

No hay claves foráneas que puedan eliminar registros de fases anteriores. No se modificaron migraciones históricas. Las dos migraciones se ejecutaron únicamente en la base local recién creada, que no contenía datos de usuarios. La migración histórica de aeropuertos que elimina columnas también se ejecutó sobre esa base vacía como parte de la construcción del esquema; no se ejecutó sobre una base preexistente ni sobre producción.

## Flujo de eventos

`EmptyLegEventOutbox::record()` debe llamarse dentro de la transacción que cambia el estado comercial/operativo. Persiste el evento en la misma transacción y programa `EmptyLegDomainEventOccurred` después del commit. La cola procesa los eventos persistidos, incluso si el proceso cae después del commit. `idempotency_key` es única; una solicitud/webhook repetido no agrega otro evento para la misma transición.

Eventos conectados a transiciones: publicación publicada/pausada/reanudada/cancelada; apartado creado/vencido/cancelado; pasajeros actualizados; pago verificado; reservación confirmada; saldo liquidado; devolución solicitada/completada/requiere revisión; excepción financiera; propuesta de reprogramación y respuesta; vuelo próximo y vuelo completado. Los eventos de pago exitoso solo se emiten desde el procesamiento de estados verificados de Stripe. El mero intento de crear un PaymentIntent no emite un aviso de dinero recibido.

`skygroup:process-empty-leg-notifications` coloca outbox pendientes en la cola `empty-legs-notifications`, limita el lote a 500 y conserva errores. El job limita intentos, espera antes de reintentar y no llama a Firebase ni a Mail dentro de una transacción. Los fallos definitivos permanecen en las tablas para revisión; el comando informa los fallos definitivos existentes.

## Feature flags

Valores de ejemplo/locales, todos apagados:

```dotenv
EMPTY_LEG_BOOKINGS_ENABLED=false
EMPTY_LEG_PAYMENTS_ENABLED=false
EMPTY_LEG_NOTIFICATIONS_ENABLED=false
EMPTY_LEG_PUSH_ENABLED=false
EMPTY_LEG_EMAIL_ENABLED=false
EMPTY_LEG_NOTIFICATION_MAX_ATTEMPTS=6
EMPTY_LEG_HOLD_REMINDER_MINUTES=
EMPTY_LEG_BALANCE_REMINDER_HOURS=
EMPTY_LEG_FLIGHT_REMINDER_HOURS=
FIREBASE_PROJECT_ID=
FIREBASE_CREDENTIALS=
```

Los umbrales vacíos significan que no se crean recordatorios. No se definió una política de saldo ni una frecuencia comercial por defecto. `EMPTY_LEG_NOTIFICATIONS_ENABLED` controla entregas; apagarlo mantiene los eventos persistidos pendientes. Push y correo requieren además el flag independiente y credenciales/configuración válidas.

FCM usa HTTP v1 y una cuenta de servicio JSON (contenido o ruta privada) en `FIREBASE_CREDENTIALS`. Los tokens inválidos `UNREGISTERED` se desvinculan del dispositivo sin borrarlo. El payload push lleva identificadores mínimos y destino lógico, nunca nombres de pasajeros, importes, credenciales ni URLs arbitrarias. El correo usa Laravel Mail y una plantilla Sky Group genérica bilingüe. Los proveedores pueden desactivar correo general, alertas operativas y alertas de pago con las preferencias existentes `email_notifications`, `ops_alerts` y `payment_alerts`. El esquema actual no ofrece preferencia de idioma de usuario ni preferencia push por usuario; se toma un atributo `locale` si existe (`en` o `es_MX`) y, en caso contrario, `APP_LOCALE`/locale Laravel. No se creó un sistema paralelo de traducciones.

Una respuesta positiva del proveedor externo puede perderse antes de llegar al proceso; por ello la base garantiza una sola fila de entrega y deduplicación interna, no exactamente una entrega de correo/push. El receptor FCM usa collapse id por evento.

## Notificaciones internas

Se amplió el controlador existente y se reutiliza `notifications`. El usuario autenticado se determina desde `auth.token`; las consultas y cambios de lectura pasan por `Notificacion::visibleTo()`. Los endpoints dedicados son:

| Rol | Lista | No leídas | Marcar leída |
|---|---|---|---|
| Cliente | `GET /client/empty-leg-notifications` | `GET /client/empty-leg-notifications/unread-count` | `POST /client/empty-leg-notifications/{notification}/read` |
| Proveedor aprobado | `GET /operator/empty-leg-notifications` | `GET /operator/empty-leg-notifications/unread-count` | `POST /operator/empty-leg-notifications/{notification}/read` |
| Administrador | `GET /admin/empty-leg-notifications` | `GET /admin/empty-leg-notifications/unread-count` | `POST /admin/empty-leg-notifications/{notification}/read` |

La API histórica también funciona con `?domain=empty_legs`, por ejemplo `GET /cliente/notificaciones?domain=empty_legs`, `GET /proveedor/notificaciones?domain=empty_legs` y `GET /admin/notifications?domain=empty_legs`. Se admite `per_page` (1–100) y `types[]`; todas las listas están paginadas. Para marcar todo como leído se conserva el endpoint común: `PATCH /{rol}/notificaciones/read-all?domain=empty_legs` o `PATCH /admin/notifications/read-all?domain=empty_legs`.

Ejemplo de lista:

```http
GET /api/v1/client/empty-leg-notifications?per_page=20
Authorization: Bearer <token>
```

```json
{
  "success": true,
  "notifications": {
    "current_page": 1,
    "data": [{
      "id": 481,
      "user_id": 72,
      "provider_id": null,
      "type": "empty_legs.booking.confirmed",
      "title": "Reservación Empty Leg confirmada",
      "message": "Tu reservación Empty Leg está confirmada.",
      "payload": {
        "domain": "empty_legs",
        "event_uuid": "d5df7e3f-9cd0-4b01-96ca-b0a8d51c29d0",
        "type": "empty_legs.booking.confirmed",
        "booking_id": 155,
        "publication_id": 39,
        "empty_leg_id": 39,
        "destination": "client.empty_leg_booking",
        "occurred_at": "2026-12-12T18:35:00+00:00",
        "locale": "es_MX"
      },
      "data": {
        "domain": "empty_legs",
        "event_uuid": "d5df7e3f-9cd0-4b01-96ca-b0a8d51c29d0",
        "type": "empty_legs.booking.confirmed",
        "booking_id": 155,
        "publication_id": 39,
        "empty_leg_id": 39,
        "destination": "client.empty_leg_booking",
        "occurred_at": "2026-12-12T18:35:00+00:00",
        "locale": "es_MX"
      },
      "read_at": null,
      "created_at": "2026-12-12T18:35:00.000000Z",
      "updated_at": "2026-12-12T18:35:00.000000Z"
    }],
    "first_page_url": "http://localhost:8000/api/v1/client/empty-leg-notifications?page=1",
    "from": 1,
    "last_page": 1,
    "last_page_url": "http://localhost:8000/api/v1/client/empty-leg-notifications?page=1",
    "links": [
      {"url": null, "label": "&laquo; Previous", "active": false},
      {"url": "http://localhost:8000/api/v1/client/empty-leg-notifications?page=1", "label": "1", "active": true},
      {"url": null, "label": "Next &raquo;", "active": false}
    ],
    "next_page_url": null,
    "path": "http://localhost:8000/api/v1/client/empty-leg-notifications",
    "per_page": 20,
    "prev_page_url": null,
    "to": 1,
    "total": 1
  },
  "unread_count": 1
}
```

Los IDs de navegación son sugerencias de destino, no autorización; al abrir un recurso, la aplicación debe consultarlo por API y Laravel vuelve a verificar propiedad/permisos. No se aceptan destinos proporcionados por el cliente.

## Capacidades financieras

`GET /api/v1/admin/empty-legs/financial-capabilities` requiere `auth.token` y `role:admin`. No devuelve la lista de usuarios allowlisted ni valores de entorno. Las escrituras permanecen deshabilitadas en producción en esta fase; además, la capacidad requiere usuario autorizado y pagos habilitados en el backend. Cada escritura continúa protegida por `empty-leg.financial-admin`.

```json
{
  "success": true,
  "capabilities": {
    "can_view_financials": true,
    "can_request_refunds": false,
    "can_reconcile_payments": false,
    "can_reconcile_refunds": false,
    "can_resolve_exceptions": false,
    "can_view_charter_exceptions": true
  },
  "availability": {
    "financial_writes": "disabled_or_not_authorized",
    "production_financial_writes_enabled": false
  }
}
```

## Operación, cancelaciones y propuestas

- El flujo existente del proveedor permite publicar, pausar y cancelar una publicación. La cancelación bloquea si hay reservaciones confirmadas; apartados no pagados/vigentes se cancelan o vencen dentro de la transacción y se generan eventos. No se automatiza una devolución ni se libera la protección de una reservación confirmada.
- `POST /api/v1/operator/empty-leg-bookings/{booking}/reschedule-proposals` permite al proveedor propietario proponer nuevas fechas para una reservación confirmada. El cliente puede responder en `POST /api/v1/client/empty-leg-bookings/{booking}/reschedule-proposals/{proposal}/accept` o `/reject`. Fechas UTC, motivo obligatorio, una propuesta pendiente por reservación. Aceptar registra consentimiento, pero no cambia el tramo, la aeronave, itinerario, precio ni obligación financiera. La aplicación material de una reprogramación queda pendiente de política y de autorización sobre todas las reservaciones afectadas; no se soportan aquí cambios de aeronave/ruta.
- Las propuestas se consultan con `GET` en la misma ruta del proveedor o cliente; administración las supervisa con `GET /api/v1/admin/empty-leg-reschedule-proposals?status=proposed`.
- `POST /api/v1/operator/empty-legs/{leg}/complete` permite al proveedor aprobado y propietario marcar servicio realizado; la ruta administrativa equivalente es `POST /api/v1/admin/empty-legs/{leg}/complete`. Se exige `service_performed=true`, nota de 15–2000 caracteres, fecha de salida ya alcanzada y ausencia de apartados vigentes. El cierre es explícito, auditable e idempotente; no se calcula automáticamente por el paso del tiempo, no altera pagos/saldos y no confirma vuelos no realizados.
- Los cierres se consultan en `GET /api/v1/operator/empty-leg-completions` (propias) y `GET /api/v1/admin/empty-leg-completions` (todos).

Ejemplo de propuesta:

```http
POST /api/v1/operator/empty-leg-bookings/155/reschedule-proposals
Authorization: Bearer <token>
Content-Type: application/json
```

```json
{
  "proposed_departure_at": "2026-12-20T16:00:00-06:00",
  "proposed_arrival_at": "2026-12-20T18:30:00-06:00",
  "reason": "Ajuste operativo solicitado por el proveedor."
}
```

La respuesta contiene `proposal` con fechas serializadas en UTC, `status: proposed` y `operation_changed: false`. Un cierre exitoso responde `completion` y `financial_obligations_changed: false`.

## Recordatorios

`skygroup:scan-empty-leg-reminders` revisa cada minuto los umbrales explícitamente configurados y crea eventos idempotentes:

- Apartado: solo `held`, vigente, sin pago de estado activo y con estado financiero `unpaid`; respeta `expires_at`, no lo extiende.
- Saldo: solo `confirmed`, con `balance_due_at` futuro, saldo efectivo pendiente y sin estados de revisión/devolución terminales. No crea cargos ni cancela la reserva.
- Vuelo: solo reservas confirmadas y salida futura. No se activa por defecto ni cambia una fecha.

Cada umbral tiene una clave estable con reserva, instante operativo y umbral, por lo que una ejecución repetida no duplica eventos.

## Permisos y seguridad

- Proveedor: `role:provider`, `operator.verified` y verificación de propiedad por `resolvedProviderId()`.
- Cliente: `role:client`; la reserva debe pertenecer al usuario autenticado.
- Administrador: `role:admin`; acciones financieras de escritura además requieren el middleware financiero.
- Lecturas de notificaciones y `read_at` solo afectan notificaciones visibles para el usuario. Marcar como leída no cambia ningún estado de vuelo, reserva o finanzas.
- Los payloads internos y FCM no contienen nombres de pasajeros. Las transacciones de negocio registran el evento outbox; ningún envío externo ocurre bajo bloqueo PostgreSQL.

## Verificación realizada y límites

Se migró la base local vacía aislada; se verificaron rutas y scheduler; `EmptyLegOutboxNotificationsTest` usa `DatabaseTransactions`, no `RefreshDatabase`, y cubre idempotencia del outbox, filtro y propiedad de notificaciones, eventos pendientes con flag apagado y capacidades financieras deshabilitadas. No se enviaron correos/push, no se hicieron cobros/devoluciones y no se accedió a Render.

Pendiente antes de habilitar canales: credenciales FCM privadas, SMTP/entrega de correo de prueba, worker de cola persistente, preferencias push/idioma de cliente si se requieren. Pendiente para reprogramación real: política comercial, disponibilidad validada en el momento de aplicación, aceptación de todas las reservas afectadas y flujo explícito de aplicación. La cancelación comercial de vuelos confirmados y sus reembolsos requieren reglas aprobadas.

Fase siguiente de frontend (no incluida): consumir los endpoints de notificaciones, interpretar `domain`, `type` y los destinos lógicos, consultar cada recurso de nuevo en Laravel y usar el endpoint de capacidades para mostrar controles financieros; el backend sigue siendo la autoridad de permisos.
