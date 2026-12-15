# Empty Legs 8B.1 — readiness local

Fecha: 15 de diciembre de 2026. Estado revisado en tres repositorios `main`; únicamente local. No hubo acceso a Render, despliegue, commit, push, cobro, refund, correo o push externo.

## Estado y pruebas

- Backend HEAD `28db840ad38790731d6f86a5ed7cc2a2d6ac9310`; 26 archivos modificados y 22 nuevos; nada staged/deleted; `git diff --check` limpio. PHPUnit final: 471 pruebas, 2.990 aserciones, 36 omitidas, cero fallos. PHPUnit PG Empty Legs sobre DB nueva: 30/417, cero fallos. Concurrencia reejecutada en DB separada `empty_legs_8b1_concurrency`: 12/201, cero fallos.
- Vue HEAD `68d7e34bbde69ead43144d5bc1ff9e1b5e82b9fb`; 22 modificados, 25 nuevos (incluye capturas); nada staged/deleted; diff check limpio. Vitest: 622 pruebas/91 archivos, cero fallos. ESLint dirigido: exit 0. Build Vite: exit 0; advertencia `PortalOperador` 596.80 kB.
- Flutter HEAD `f991dcb12bfc7209bcb9b1888bfc1d9abfadd81`; 4 modificados, 10 nuevos (docs/capturas); nada staged/deleted; diff check limpio. `flutter analyze --no-pub`: sin issues. `flutter test --no-pub`: 327 aprobadas, 1 omitida, exit 0. La integración visible CTA en simulador iOS pasó 1/1 contra el servidor local aislado; el test local se analizó sin issues.
- `composer validate --no-check-publish`: válido, con advertencias de constraints Composer existentes. Migraciones completas en PG local nuevo 18.3: exit 0. Detalle: `empty_legs_8b1_migration` está creado y debe conservarse como evidencia sintética.
- Flutter iOS Simulator build y Android Debug build pasan; Android Release falla por `IntegrationTestPlugin` en registrante generado (detalle en reporte Flutter), bloqueando verificación de ese artefacto.
- La DB sintética `empty_legs_8b1_migration` quedó con 150 migraciones, 13 tablas `empty_leg_*` y dos triggers Empty Legs. Conserva deliberadamente los tres registros creados por la prueba UI: dos reservas sintéticas `held` y una `cancelled`, una plaza cada una, `paid_minor=0` y `refunded_minor=0`; no se borraron. Una petición autenticada local canceló una de ellas para respetar el tope de apartados vigentes.
- Concurrencia se ejecutó en `empty_legs_8b1_concurrency` recién creada y migrada, no en `empty_legs_8a_concurrency` histórica.

## Git y clasificación

Ramas observadas: `main` en los tres repos. Remotes son repositorios GitHub de backend, Vue y Flutter; no se hicieron llamadas de red. No hay cambios staged. Ningún archivo borrado/renombrado. No se tocó el contenido preexistente para limpiar.

| Proyecto | Código de producto / integración | Pruebas | Herramientas locales | Documentación/evidencia | Ajenos a Empty Legs |
|---|---|---|---|---|---|
| Laravel | autenticación/proveedores/administración, pagos/webhooks Empty Legs, privacidad, CORS/bootstrap/rutas | E2E Empty Legs, concurrency/financial/operational, pruebas generales de aeronaves/crew/registro | `Preparar*FixturesComando`, driver HTTP, gateway de archivo, trace middleware, perfiles PHPUnit y scripts Python | contratos/cierres 7D y 8A; este informe y los otros 2 documentos 8B.1 | Crew operational metrics, privacidad y hardening de registro; varios tests de Charter/crew/aircraft/registro modificados |
| Vue | roles/rutas, portales proveedor/admin, bookings/finanzas/operaciones/notificaciones | Vitest Admin Empty Legs, bookings, finanzas, operations y pruebas generales ajustadas | APIs y componentes auxiliares de operaciones/reprogramación | informes 7C/7D/8A, capturas UI; `docs/empty_legs_8b1_vue.md` | Admin subscriptions, registro, Crew, notificaciones de vuelos y errores genéricos |
| Flutter | ApiClient/sesión, catálogo y reservas por integración existente | integration tests de reserva/sesión y catálogo | defines de pruebas locales en harness existente | cierres 7D/8A y capturas; `docs/empty_legs_8b1_flutter.md` | tema global y tests heredados de Empty Legs también afectados por integración general |

Lista exacta de rutas por proyecto: `git status --short`/`git ls-files --others --exclude-standard` al corte y salida completa conservada localmente en esta sesión. No incluir automáticamente todo en staging. Excluir siempre `.env`, archivos privados `storage/app/private`, tokens/secretos, logs, artefactos de build (`dist`, `build`, `DerivedData`, Pods generados), cachés y archivos de manifiesto con passwords. Capturas/documentación pueden incluirse tras revisión visual de datos personales.

### Paths backend

Modificados: `app/Http/Controladores/AutenticacionControlador.php`; `app/Http/Controladores/RedAviation/AdminControlador.php`; `app/Http/Controladores/RedAviation/ClienteControlador.php`; `app/Http/Intermediarios/CorsIntermediario.php`; `app/Proveedores/ProveedorServicioAplicacion.php`; `app/Servicios/EmptyLegs/EmptyLegPaymentService.php`; `app/Servicios/EmptyLegs/EmptyLegPaymentWebhookService.php`; `app/Servicios/Privacidad/ClientPublicRepresentation.php`; `app/Servicios/Sobrecargo/CrewOperationalMetricsService.php`; `bootstrap/app.php`; `phpunit.xml`; `routes/api_v1_autenticacion.php`; `routes/api_v1_empty_legs.php`; `tests/Feature/AeronaveDocumentoS3Test.php`; `tests/Feature/AeronaveImagenS3Test.php`; `tests/Feature/AircraftHoldFlowTest.php`; `tests/Feature/AircraftRepositioningServiceTest.php`; `tests/Feature/CrewWorkflowHardeningTest.php`; `tests/Feature/EmptyLegBookingTest.php`; `tests/Feature/EmptyLegConcurrencyTest.php`; `tests/Feature/EmptyLegFinancialPhase6DTest.php`; `tests/Feature/ModeloRelacionesYNormalizacionTest.php`; `tests/Feature/OperatorDynamicRegistrationTest.php`; `tests/Feature/PlataformaVuelosApiTest.php`; `tests/Feature/ProviderCompanyDocumentMetadataTest.php`; `tests/Support/empty_leg_concurrency_worker.php`.

Nuevos: `app/Consola/Comandos/PrepararEmptyLegs8a1FixturesComando.php`; `app/Consola/Comandos/PrepararIntegracionEmptyLegsComando.php`; `app/Http/Intermediarios/EmptyLegLocalTraceIntermediario.php`; `app/Servicios/EmptyLegs/LocalFileEmptyLegPaymentGateway.php`; `docs/empty_legs_7d_integration.md`; `docs/empty_legs_8a1_closure.md`; `docs/empty_legs_8a2_final_validation.md`; `docs/empty_legs_8a3_e2e_closure.md`; `docs/empty_legs_8a_stabilization.md`; `docs/empty_legs_8b1_deployment_plan.md`; `docs/empty_legs_8b1_migration_inventory.md`; `docs/empty_legs_8b1_release_readiness.md`; `phpunit.empty-legs-8a32.xml`; `phpunit.empty-legs-concurrency.xml`; `phpunit.empty-legs.xml`; `tests/Feature/EmptyLegOperationalE2ETest.php`; `tests/Support/configure_empty_legs_flutter.py`; `tests/Support/empty_legs_financial_http_smoke.py`; `tests/Support/empty_legs_local_driver.php`; `tests/Support/start_empty_legs_local_driver.py`; `tests/Unit/EmptyLegPaymentGatewayBindingTest.php`; `tests/Unit/PhpUnitDatabaseIsolationTest.php`.

## Secretos y herramientas de pruebas

Backend `.env` está ignorado/no rastreado y reporta `APP_ENV=production`, PostgreSQL remoto (host/credenciales omitidos); no se inició Artisan ni se conectó a ese destino. Config cache no existe. PHPUnit standard fuerza SQLite `:memory:` y DB URLs vacías. Se confirmó que los nueve esquemas históricos protegidos existen localmente y todos tienen filas; no se usaron para suites. La auditoría de patrones en cambios no encontró claves Stripe, Bearer, private keys, Firebase service accounts ni credenciales; dos coincidencias `DATABASE_URL` eran instrucciones/documentación, sin valor secreto. `.gitignore` ignora `.env*` excepto templates, logs y framework storage.

Local Driver no es una ruta Laravel: es un script del servidor CLI local. Requiere IP loopback, `APP_ENV=testing`, clave >=32 chars, fixture privado modo 0600, scenario/database allowlist, PostgreSQL local/UTC/rol fijo y base específica; API solo `127.0.0.1`. Los preparadores rechazan otros entornos/DB y exigen flag explícito. La prueba negativa `APP_ENV=production php artisan skygroup:prepare-empty-legs-7d-fixtures --execute` rechazó el uso antes de conectar a DB. Se encontró que el gateway local inicialmente no comprobaba destino de DB; se endureció para exigir PostgreSQL loopback, puerto/rol/base allowlistados, sin URLs ni config cache. Prueba negativa con target remoto sintético: rechazo antes de archivo/conexión; producción también rechaza. El trace middleware exige `testing`, allowlist, loopback y bandera. Docker `.dockerignore` excluye `tests/`, incluido Local Driver; los comandos fixture, middleware y gateway bajo `app/` se copian al contenedor, aunque sus guards los bloquean en producción. Excluirlos del artefacto sería hardening adicional antes del release. El binding solo selecciona el gateway en target local aprobado.

## CTA / financiación / evidencia

El tutorial de primera visita es `SharedPreferences` y tiene botón visible **Omitir**. La integración local atravesó el cierre visible del tutorial, **Explorar vuelos**, **Ver vuelo**, el detalle y la CTA **Apartar lugares**, y creó una reserva desde la app contra Laravel/PostgreSQL local. Pasó 1 integración. Captura real del simulador: `2Movilskyg/docs/screenshots/empty-legs-8b1-flutter-cta-visible.png`; muestra el botón y disponibilidad, aunque el encuadre conserva contenido de fondo parcialmente visible en los bordes. El intento intermedio recibió HTTP 409 al alcanzar correctamente el límite de apartados vigentes; se canceló una reserva sintética por API para liberar cupo, sin borrar historia, y la repetición pasó. `dart analyze integration_test/empty_leg_bookings_local_test.dart` no reportó issues. El test generó una advertencia no fatal de `dragUntilVisible` por hit-test durante el onboarding; la navegación continuó y el flujo terminó aprobado.

La referencia financiera histórica simulada fue bruto 490000, refund 122500, neto 367500 (ver cierre 8A.3.3); no se repitió escenario con DB histórica. No hubo Stripe/transferencia real, correo o push externo. El gateway simulado es local y no certifica Test Mode.

## Deploy, migraciones y flags

Se creó `docs/empty_legs_8b1_migration_inventory.md` y `docs/empty_legs_8b1_deployment_plan.md`. No se modificaron migraciones existentes. Todos los `up()` Empty Legs aplicaron en PG18.3 sobre DB nueva; 8D.5 reemplaza checks Charter y necesita prevalidar todos los valores existentes/medir locks. Triggers PostgreSQL se instalaron; las pruebas PG pasan; no se verifican filas Render. Blueprint Render observado tiene `autoDeployTrigger: commit`; push podría desplegar. No se hizo push. Plan de backup, restore separado, despliegue y recuperación en el documento dedicado.

Flags Laravel `EMPTY_LEG_BOOKINGS_ENABLED`, `EMPTY_LEG_PAYMENTS_ENABLED`, `EMPTY_LEG_NOTIFICATIONS_ENABLED`, `EMPTY_LEG_PUSH_ENABLED`, `EMPTY_LEG_EMAIL_ENABLED` default `false`. No se identificó flag separado de catálogo/publicaciones; revisar exposición. Stripe Test Mode y Firebase/APNs faltan de validar con entornos autorizados. Persisten políticas comerciales pendientes detalladas en plan de despliegue.

## Plan Git sugerido

1. Backend: separar por dependencias integradas (contratos/modelos/esquema Empty Legs; reserva/inventario; finanzas/refunds/auditoría; outbox/operaciones; pruebas/herramientas locales/docs). Excluir `.env`, fixture privado, output/logs, driver si no es necesario para CI. Los cambios generales de Charter, crew, registro, CORS y privacidad necesitan revisión/commits propios, no colarse en un commit Empty Legs.
2. Vue: componentes/API por proveedor, administración, bookings/reprogramaciones, finanzas y operaciones; tests/documentación relacionados en el mismo commit funcional. Revisar cambios globales de registro/crew/notificaciones aparte. Capturas como artefactos de evidencia con aprobación.
3. Flutter: ApiClient/sesión y feature de Empty Legs con tests juntos; no incluir automáticamente capturas o configuración privada.
4. Validar cada grupo con `git diff --check`, revisar staged name-status antes del commit, confirmar compatibilidad entre commits y nunca usar `git add -A`.

## Dictámenes GO / NO-GO

| Decisión | Dictamen | Motivo |
|---|---|---|
| Cierre técnico local | **GO parcial** | PHPUnit general, subset PostgreSQL, concurrencia aislada y CTA Flutter→HTTP local pasan. Android Release sigue bloqueado por el registrante generado `IntegrationTestPlugin`; no promover artefacto de tienda hasta corregirlo. |
| Consolidar commits | **NO-GO** | Árbol sucio amplio, cambios no Empty Legs mezclados y sin commit candidato revisado. |
| Preparar despliegue, funciones apagadas | **GO para preparación documental** | Plan y migración sintética disponibles; commit/config Render real aún sin verificar. |
| Migraciones de producción | **NO-GO** | Sin acceso/datos/versión de Render, respaldo/restauración no ejecutados y status Charter pendiente de prevalidar. |
| Apartados reales | **NO-GO** | El CTA se probó solo con fixture local. Operación real no autorizada; mantener flags apagados hasta política, configuración y despliegue aprobados. |
| Pagos reales | **NO-GO** | Stripe Test Mode no validado ahora, sin secretos/autoridad, políticas comerciales pendientes; Live prohibido. |

## Conservación

Se preservaron todas las DB históricas nombradas (comprobadas presentes y con filas), todo el árbol de Git preexistente, capturas e historial. Las únicas nuevas DB locales son `empty_legs_8b1_migration` y `empty_legs_8b1_concurrency`, creadas vacías para migraciones/pruebas; la primera retiene tres registros sintéticos documentados. No se borró información, no se alteró producción, y no hubo transacción financiera, email o push real. Vue/Flutter no recibieron cambios de producto en esta fase; Flutter recibió únicamente el test de integración y documentos/captura locales. No hay despliegue.
