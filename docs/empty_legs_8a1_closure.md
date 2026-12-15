# Empty Legs 8A.1 — cierre y matriz local

Fecha: 14 de diciembre de 2026. Esta verificación fue solo local. No se accedió a Render ni a producción; no hubo cobros, reembolsos, correo o push reales.

## Local Driver

`tests/Support/empty_legs_local_driver.php` es un coordinador de integración separado de las rutas Laravel. Se sirve con `php -S 127.0.0.1:8791`; el launcher `tests/Support/start_empty_legs_local_driver.py` valida entorno, PostgreSQL local, manifiesto y modo privado. Solo escucha loopback y requiere `X-Empty-Leg-Local-Driver-Key`. La API objetivo queda fijada a `http://127.0.0.1:8765/api/v1`. Rechaza hosts externos, query strings, etapas desconocidas, manifiestos no privados y cualquier entorno/base que no sea `testing` / `empty_legs_8a_tests`. No expone comandos arbitrarios, pagos ni acciones de borrado.

`tests/Support/configure_empty_legs_flutter.py --scenario=listing|bookings --manifest=<ruta privada>` cambia la selección de fixture y las defines Flutter de forma atómica, conservando la clave privada existente. Exige el mismo allowlist local, modo `0600` y que el manifiesto sea sintético y coincida con el escenario. No imprime credenciales.

Contrato: solicitudes `GET /{etapa}`, sin query string, con el header secreto. Para cada ejecución el driver inicia sesión usando cuentas sintéticas del manifiesto y verifica/transiciona el dominio por endpoints Laravel autenticados; responde `200` vacío cuando cumple, `403` sin clave, `404` por ruta/etapa no autorizada, `503` por entorno/configuración inseguros y `409` si falla la aserción. Etapas de catálogo: `catalogo`, `detalle`, `pause`, `pausado`, `resume`, `cancel`, `cancelado`. Etapas de apartados: `catalogo`, `pasajeros`, `resumen`, `cliente-b`, `liberacion`, `vencimiento`, `vuelo`, `perdida`, `pause`, `cancel`, `cancelado`, `historial`. En `vuelo` devuelve el ID de la fixture como texto. Los tests móviles son los consumidores y contienen los cuerpos de acciones de apartado, pasajeros y cancelación.

Ejemplo real de contrato del driver: `GET http://127.0.0.1:8791/catalogo` con `X-Empty-Leg-Local-Driver-Key: <clave del archivo privado>` respondió `200` (cuerpo vacío); la misma petición sin header respondió `403`.

El launcher y manifiestos privados residen bajo `storage/app/private` con permisos `0600`; no se versionan. Para iniciar en terminales separadas, usando el manifiesto seleccionado en el archivo privado de configuración:

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=empty_legs_8a_tests DB_USERNAME=sky_legs_7a_local DB_URL= DATABASE_URL= PGOPTIONS='-c timezone=UTC' EMPTY_LEG_BOOKINGS_ENABLED=true EMPTY_LEG_PAYMENTS_ENABLED=false EMPTY_LEG_NOTIFICATIONS_ENABLED=true EMPTY_LEG_PUSH_ENABLED=false EMPTY_LEG_EMAIL_ENABLED=false php artisan serve --host=127.0.0.1 --port=8765

APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=empty_legs_8a_tests DB_USERNAME=sky_legs_7a_local DB_URL= DATABASE_URL= PGOPTIONS='-c timezone=UTC' python3 tests/Support/start_empty_legs_local_driver.py
```

El preparador aditivo exige `EMPTY_LEG_8A1_FIXTURES=1`, `--execute`, APP_ENV testing y la base/rol local permitidos:

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=empty_legs_8a_tests DB_USERNAME=sky_legs_7a_local DB_URL= DATABASE_URL= PGOPTIONS='-c timezone=UTC' EMPTY_LEG_8A1_FIXTURES=1 php artisan skygroup:prepare-empty-legs-8a1-fixtures --scenario=bookings --execute
```

Después de crear una fixture, configurar de forma privada el consumidor correspondiente y reiniciar el driver para que cargue su manifiesto:

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=empty_legs_8a_tests DB_USERNAME=sky_legs_7a_local DB_URL= DATABASE_URL= PGOPTIONS='-c timezone=UTC' python3 tests/Support/configure_empty_legs_flutter.py --scenario=bookings --manifest=storage/app/private/<manifiesto>.json
```

El proceso conservó el `APP_TIMEZONE` configurado por el proyecto porque el trigger de protección compara esa zona con la instalada. Se observó que una sesión PostgreSQL `America/Mexico_City` interpretaba ciertos valores `now('UTC')` enviados a `timestamptz` seis horas adelante y dejaba eventos fuera de la ventana procesable. La sesión local se fijó en UTC mediante `PGOPTIONS`; no se cambió el trigger ni una migración histórica. Al probar `APP_TIMEZONE=UTC`, la API rechazó un apartado con 503 porque dejó de coincidir con el trigger existente. No se repitió ese override.

## Pruebas reales de Flutter contra Laravel y driver

Con iPhone 17 Pro Simulator, `API_BASE_URL=http://127.0.0.1:8765/api/v1`, `EMPTY_LEGS_LOCAL_DRIVER=http://127.0.0.1:8791` y defines privadas:

- `flutter test --no-pub integration_test/empty_legs_local_test.dart -d 8F661DCB-2BC1-4559-BBD2-16A841F01978 --dart-define-from-file=<archivo privado> --reporter expanded`: **1/1 aprobado**. Catálogo, detalle, precio/anticipo, pausa, reanudación y cancelación.
- `flutter test --no-pub integration_test/empty_leg_bookings_local_test.dart -d 8F661DCB-2BC1-4559-BBD2-16A841F01978 --dart-define-from-file=<archivo privado> --reporter expanded`: **1/1 aprobado**. Apartado de dos asientos, pasajeros, total, separación entre clientes, cancelación y liberación de inventario, segundo apartado, pausa con hold, cancelación desde UI e historial.

Los dos tests pasan por la API Laravel real; el driver no devuelve fixtures como respuestas de negocio. Se corrigieron selectores para listas virtualizadas y se enlazó el recorrido de apartado al ID de fixture en lugar del primer vuelo. En ambas ejecuciones Xcode compiló/instaló la app; `flutter analyze --no-pub`: sin issues. `flutter test --no-pub`: **327 aprobadas, 1 omitida**. Se conservan de 8A los builds iOS Simulator y Android Debug correctos; no se ejecutó Android Emulator en esta fase. El caso llamado `vencimiento` valida que no permanece un hold vivo después de cancelarlo; no esperó el TTL real y no prueba vencimiento cronológico.

## Circuito financiero HTTP simulado

`app/Servicios/EmptyLegs/LocalFileEmptyLegPaymentGateway.php` persiste estado sintético idempotente en archivo privado con `flock` y permisos `0600`. Se enlaza solo con `APP_ENV=testing` y `EMPTY_LEG_LOCAL_PAYMENT_GATEWAY=file`; Stripe continúa siendo el gateway por defecto fuera de esa condición. La clave `client_secret` simulada se genera solo en memoria y no se escribe al archivo. El arnés cambia únicamente el estado del gateway local por Tinker; conciliación y actualizaciones de booking/pago/reembolso recorren servicios Laravel reales por HTTP. No se usa PaymentSheet con el gateway simulado.

`tests/Support/empty_legs_financial_http_smoke.py` pasó en PostgreSQL local (fixture booking 88): dos pasajeros, tarifa 2,450 MXN por asiento, total 4,900 MXN, anticipo 2,450 MXN, confirmación y saldo 2,450 MXN, proveedor/admin de consulta, reembolso parcial financiero y conciliación. Resultado: bruto `490000`, reembolsado `122500`, neto `367500` unidades menores; reembolso `succeeded`, sin crear deuda automática nueva. Admin solo lectura recibió 403 al reembolsar; rol cliente/proveedor no pudo consultar capabilities admin; usuario cliente ajeno obtuvo 404.

El test confirmó outbox y entrega interna de `booking.confirmed` al cliente y `payment.verified` al proveedor, contador unread, marcado como leído y disminución del contador. Email y push quedaron false. Recuperación HTTP del intento existente aceptó al titular sin Idempotency-Key local, devolvió el mismo secreto no persistido, conservó el mismo ID de intento; usuario ajeno recibió 404; tras conciliar éxito, otra recuperación respondió 409 `payment_attempt_not_actionable`. No se creó otro intento.

Comando exacto (el manifiesto de esa ejecución es privado y está dentro del backend):

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=empty_legs_8a_tests DB_USERNAME=sky_legs_7a_local DB_URL= DATABASE_URL= PGOPTIONS='-c timezone=UTC' EMPTY_LEG_LOCAL_PAYMENT_GATEWAY=file EMPTY_LEG_BOOKINGS_ENABLED=true EMPTY_LEG_PAYMENTS_ENABLED=true EMPTY_LEG_NOTIFICATIONS_ENABLED=true EMPTY_LEG_PUSH_ENABLED=false EMPTY_LEG_EMAIL_ENABLED=false EMPTY_LEG_BALANCE_DUE_DAYS=2 EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS=242 python3 tests/Support/empty_legs_financial_http_smoke.py storage/app/private/empty-legs-8a1-f7079b3b-a962-485d-9828-49b582ece91f.json
```

Extracto real de lectura HTTP de `GET /api/v1/client/empty-leg-bookings/88` (token omitido):

```json
{
  "booking": {
    "id": 88,
    "status": "confirmed",
    "quantity": 2,
    "total_minor": 490000,
    "deposit_minor": 245000,
    "financial": {
      "status": "partially_refunded",
      "paid_minor": 490000,
      "refunded_minor": 122500,
      "net_paid_minor": 367500,
      "outstanding_minor": 0
    }
  }
}
```

El recorrido de recuperación usó `POST /api/v1/client/empty-leg-bookings/{booking}/payments/{payment}/recover` con `{}` y sin Idempotency-Key; el titular recibió el mismo intento (secreto omitido), el cliente ajeno recibió 404 y el intento ya exitoso recibió 409. La respuesta real final del arnés fue: `{"http_financial_circuit":"passed","booking_id":88,"deposit_minor":245000,"balance_minor":245000,"gross_paid_minor":490000,"refunded_minor":122500,"net_minor":367500,"refund_status":"succeeded","attempt_recovery":"owner_passed_foreign_and_succeeded_rejected"}`.

Una primera versión de la prueba no drenaba la cola outbox y por eso el unread count era cero; se incorporó el despacho/worker real. La corrida inicial posterior falló al alterar `APP_TIMEZONE`; se dejó intacta esa zona y se corrigió solo la zona de sesión PostgreSQL del proceso local. La corrida final pasó. Los archivos de gateway y fixtures anteriores se preservaron; no se almacenan client secrets en ellos.

## Pruebas Laravel y Vue

- `vendor/bin/phpunit -c phpunit.empty-legs.xml`: **27 tests / 350 assertions aprobadas** contra `empty_legs_8a1_profile` (PostgreSQL local aislado).
- `vendor/bin/phpunit -c phpunit.empty-legs-concurrency.xml`: **12 / 201 aprobadas**.
- `php -d memory_limit=512M vendor/bin/phpunit --filter PhpUnitDatabaseIsolationTest`: **1 / 4 aprobadas**.
- El perfil PHPUnit normal usa SQLite en memoria y no refresca PostgreSQL. La corrida completa registrada produjo **472 tests, 2,841 assertions, 23 fallos, 3 errores y 34 omitidas**. No se atribuyen como heredados ni se presentan como aprobados; siguen siendo bloqueo hasta analizar y resolver uno por uno.
- Vue: **91 archivos / 622 tests aprobados** en dos ejecuciones completas posteriores a corregir los diez fallos y dos teardown errors; build y ESLint dirigidos aprobados. Se conserva la advertencia `PortalOperador` 596.80 kB.

Los 10 fallos reproducidos y corregidos en Vue (siete archivos): `AdminSubscriptionsSectionPlans.spec.js` (2 selectores de texto obsoleto), `App.spec.js` (etiqueta de menú obsoleta), `CrewNotificationCenter.spec.js` (espera antes de abrir panel con carga diferida), `RegisterClientStep.spec.js` (formulario actual separa nombre comercial/razón social), `providerFlightNotifications.spec.js` (ID esperado distinto al payload), `CrewEvidence.spec.js` (3 errores mostraban objeto JSON; vista ahora usa el mensaje seguro), y `RegisterView.spec.js` (email empresarial inválido no mostraba campo). No se retiraron aserciones válidas. `vi.dynamicImportSettled()` en teardown evita la carrera del componente async; suite completa dos veces sin errores de teardown.

Detalle de la corrida PHPUnit normal: fallos en `AeronaveDocumentoS3Test` (3), `AeronaveImagenS3Test` (1), `AircraftHoldFlowTest` (1), `AircraftRepositioningServiceTest` (1), `ClientPhaseOneHardeningTest` (1), `CrewWorkflowHardeningTest` (3), `FlightBriefEndpointTest` (5), `ModeloRelacionesYNormalizacionTest` (1), `OperatorDynamicRegistrationTest` (1), `PlataformaVuelosApiTest` (5) y `ProviderCompanyDocumentMetadataTest` (1). Los tres errores fueron `EmptyLegOutboxNotificationsTest` por falta de tablas en SQLite en memoria (`empty_leg_event_outbox` / `users`); esa suite sí pasó en el perfil PostgreSQL dirigido. Entre los fallos restantes hay respuestas 500/403/410 y campos/valores distintos a lo esperado. Sin una corrida de baseline limpia no se determina aquí si corresponden a aplicación, expectativa o integración externa; se dejan abiertos y no se atribuyen a la fase como regresiones demostradas.

## Matriz y pendientes

| Escenario | Resultado y evidencia |
|---|---|
| Driver local protegido y API Laravel | Aprobado mediante HTTP real local; sin clave 403, etapas válidas por test móvil |
| Catálogo/detalle/pausa/reanuda/cancelación | Aprobado mediante interfaz real iOS + Laravel |
| Apartado/pasajeros/inventario/aislamiento/cancelación | Aprobado mediante interfaz real iOS + Laravel |
| Vencimiento por TTL | No ejecutado; el driver solo verifica que el hold cancelado ya no existe |
| Pago, saldo, conciliación, reembolso | Aprobado mediante HTTP local y gateway simulado; nunca Stripe Test Mode |
| Recuperación, propietario/ajeno/intento exitoso | Aprobado mediante HTTP real local; mismo intento, ajeno 404, estado exitoso 409 |
| Notificaciones internas | Aprobado para eventos de pago/confirmación, destinatarios, contador y leído; otros tipos operativos no verificados E2E |
| Propuesta/respuesta de reprogramación en Vue y Flutter | No ejecutado E2E en esta fase |
| Finalización operativa con auditoría y conservación financiera | No ejecutado E2E en esta fase |
| Browser visual autenticado Vue (provider/admin) | Bloqueado por ausencia de Playwright/navegador automatizado autenticado en este entorno; pruebas Vue no equivalen a visual |
| Stripe Test Mode, PaymentSheet, webhooks firmados | Bloqueado: no se encontraron credenciales autorizadas; no se pidieron claves en chat ni se usó Live |
| FCM/APNs reales | No disponible: sin archivos/credenciales autorizados; push/email desactivados |
| Android Emulator | No ejecutado en 8A.1; builds Android Debug previos pasaron. No se aceptaron licencias Android en nombre del usuario |

## PostgreSQL, Git y límites

La consulta final a `pg_database` confirmó que siguen presentes `empty_legs_7a_local_20261212`, `empty_legs_8a_tests`, `empty_legs_8a_concurrency`, `empty_legs_8a1_profile`, `empty_legs_5a_concurrency`, `empty_leg_payments_phase6a_20261211`, `uberaviones_concurrency_test`, `uberaviones_phase1_concurrency_test_20260911` y `uberaviones_phase1_concurrency_test_20260912`. Los manifiestos nuevos son aditivos en la base de test autorizada; se conservaron todos los lotes anteriores. No se ejecutaron `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP DATABASE`, `DROP TABLE` ni `TRUNCATE`; no se hizo limpieza masiva. No hubo migraciones a Render, cambios de producción, commit, push o deploy.

Stripe Test Mode y Firebase/APNs reales siguen pendientes antes de evaluar activación. Las 23 fallas / 3 errores del perfil normal, el E2E de reprogramación/finalización y la verificación visual autenticada siguen pendientes. Por ello: **GO solo para los recorridos locales efectivamente aprobados; NO-GO para declarar toda la Fase 8A.1 cerrada, preparar despliegue o activar pagos**. No se avanzó a Fase 8B.

Archivos nuevos de soporte de 8A.1: `app/Servicios/EmptyLegs/LocalFileEmptyLegPaymentGateway.php`, `app/Consola/Comandos/PrepararEmptyLegs8a1FixturesComando.php`, `tests/Support/empty_legs_local_driver.php`, `tests/Support/start_empty_legs_local_driver.py`, `tests/Support/configure_empty_legs_flutter.py`, `tests/Support/empty_legs_financial_http_smoke.py` y `tests/Unit/EmptyLegPaymentGatewayBindingTest.php`. Se ajustaron el binding de gateway/lectura de readiness, registro del comando y perfiles PHPUnit; se conservaron los cambios previos de concurrencia, aislamiento y fases 7D/8A.

`vendor/bin/pint --test` sobre todo el backend sigue reportando formato en numerosas migraciones, rutas y archivos heredados no relacionados. No se aplicó formato global para evitar cambios colaterales. `vendor/bin/pint --test` sobre los archivos PHP modificados de esta fase/concurrencia pasó. PHP lint y AST de los tres scripts Python pasaron.
