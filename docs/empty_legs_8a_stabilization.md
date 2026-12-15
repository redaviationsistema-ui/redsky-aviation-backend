# Empty Legs — estabilización 8A (corte local)

Fecha: 14 de diciembre de 2026. Este informe registra únicamente lo que se ejecutó en esta sesión. No es autorización para producción ni para activar cobros.

## Protección de datos y bases

Se verificaron `.env.testing`, la configuración efectiva de Laravel, variables heredadas, conexiones, URLs de base de datos y configuración cacheada. La integración persistente `empty_legs_7a_local_20261212` se conservó y no recibió migraciones ni limpieza en 8A. Sus conteos observados antes del trabajo fueron users 7, providers 2, airports 4, aircraft 2, empty_legs 5, publications 5, bookings 3, payment attempts 0, refunds 0, outbox 11 y notifications 1.

Se crearon dos bases PostgreSQL locales nuevas y vacías: `empty_legs_8a_tests` y `empty_legs_8a_concurrency`, propietarias de `sky_legs_7a_local`. Solo estas recibieron `php artisan migrate`; 150 migraciones terminaron correctamente. La conexión local observada era PostgreSQL 18.3 por loopback/socket local. Nunca se contactó Render. El servidor local previo en puerto 8000, que heredaría `.env` normal, se detuvo antes de usarlo.

## Aislamiento y pruebas Laravel

La causa de contaminación era que `phpunit.xml` declaraba SQLite `:memory:` sin `force=true`: `artisan test --env=testing` heredaba los valores PostgreSQL del proceso y los tests alcanzaban la base persistente. Ahora las variables del perfil PHPUnit fuerzan SQLite en memoria, y se añadieron perfiles explícitos para tests Empty Legs y concurrencia en las bases nuevas. El test `PhpUnitDatabaseIsolationTest` prueba el perfil predeterminado. Las pruebas que necesitan `DatabaseTransactions` se ejecutan en la base de tests dedicada; los procesos concurrentes reciben su base explícitamente.

Resultados: suite Empty Legs PostgreSQL **27 tests / 350 assertions aprobados**; prueba de aislamiento **1 / 4**; concurrencia **12 / 201**. Entre ellos pasan los escenarios de expiración/cancelación y resumen financiero que fallaban al convivir con datos globales. Ningún fixture previo fue eliminado.

Archivos de configuración añadidos: `phpunit.empty-legs.xml`, `phpunit.empty-legs-concurrency.xml`; cambio: `phpunit.xml`; guardas ajustadas en `tests/Feature/EmptyLegConcurrencyTest.php` y `tests/Support/empty_leg_concurrency_worker.php`; prueba nueva `tests/Unit/PhpUnitDatabaseIsolationTest.php`. El binding existente mantiene Stripe como implementación de aplicación; los tests inyectan explícitamente `FakeEmptyLegPaymentGateway`. No hay fallback automático a Stripe Live ni se llamó a Stripe.

## Integración móvil / limitación actual

Las dos pruebas `integration_test/empty_legs_local_test.dart` y `integration_test/empty_leg_bookings_local_test.dart` definen `EMPTY_LEGS_LOCAL_DRIVER` como URL HTTP loopback y hacen GET a etapas como `/catalogo`, `/detalle`, `/pause`, `/resume`, `/cancel`, `/pasajeros`, `/resumen`, `/cliente-b`, `/liberacion`, `/vuelo` y `/historial`. El repositorio no contiene el servicio conductor. No se añadió uno incompleto ni se simularon respuestas de Laravel, por lo que no se ejecutó el recorrido autenticado UI contra API y PostgreSQL. Se requiere driver local autenticado y fixtures aditivos compatibles con los casos de 3 asientos antes de declarar integración móvil.

## Migraciones Empty Legs

Inventario localizado (no se ejecutó ninguna en una base existente):

| Migración | Alcance identificado | Riesgo/observación |
|---|---|---|
| `2026_12_09_000001_create_empty_legs_table` | entidad de vuelo Empty Leg | tabla nueva |
| `2026_12_09_000002_create_empty_leg_publications_table` | publicación e inventario publicado | tabla nueva |
| `2026_12_09_000003_create_empty_leg_bookings` | apartados/reservas y pasajeros | tabla nueva; integridad de inventario |
| `2026_12_09_000004_protect_empty_leg_aircraft_windows` | protección de ventanas de aeronave mediante trigger | revisar en despliegue con la versión y el estado de datos PostgreSQL objetivo |
| `2026_12_11_000001_add_empty_leg_payment_infrastructure` | intents, pagos y ledger financiero | aditiva; índices/FK pueden bloquear según tamaño |
| `2026_12_11_000002_add_empty_leg_refund_retry_state` | estados de reintento de reembolso | aditiva |
| `2026_12_11_000003_add_empty_leg_financial_controls` | controles/capacidades financieras | aditiva |
| `2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries` | outbox y entregas | tablas nuevas; workers dependen de configuración |
| `2026_12_12_000002_create_empty_leg_operational_records` | propuestas/eventos operativos | tablas nuevas |

Esta tabla es un índice de archivos y propósito, no una certificación de plan de ejecución en producción. Antes de cualquier despliegue se debe revisar el SQL `up()` completo contra el esquema real, datos duplicados, FK, índices, triggers, locks, versión PostgreSQL y respaldo restaurable. Las migraciones históricas generales quedan fuera de esta lista y no se modificaron.

## Seguridad / pendientes

Las pruebas existentes cubren autorización, aislamiento, idempotencia y carreras de inventario, pagos, reembolsos, Charter y outbox mediante PostgreSQL y gateway simulado. No hubo cobros, reembolsos, correos ni push reales. No se verificó Stripe Test Mode, FCM, APNs, Render ni navegador. La configuración Firebase/APNs de prueba no está en el repositorio según documentación 7B. La integración autenticada entre pantallas y la conciliación HTTP extremo a extremo siguen pendientes. No se certifica ausencia total de vulnerabilidades.

GO/NO-GO: **NO-GO para 8B/despliegue o activar pagos** hasta implementar y ejecutar el driver móvil autenticado, completar validación HTTP financiera entre clientes/proveedor/admin y revisar migraciones contra una copia de esquema/datos de producción con procedimiento de respaldo y restauración.
