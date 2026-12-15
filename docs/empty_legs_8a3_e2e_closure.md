# Fase 8A.3.1 — Diagnóstico y cierre del bloqueo TTL

Fecha: 15 de diciembre de 2026. Ejecución sólo en `APP_ENV=testing`, PostgreSQL local `127.0.0.1:5432`, base `empty_legs_8a1_profile`, rol `sky_legs_7a_local`, zona UTC. No se conectó a Render, no se ejecutaron migraciones y no se eliminaron ni limpiaron fixtures.

## Dictamen

**GO para el bloqueo de identidad/inventario/TTL de 8A.3.1 en entorno local. NO-GO para 8B, pagos reales o producción.** La reserva B inesperada provenía del Local Driver anterior. Se corrigió la selección de etapa; se ejecutó una publicación limpia desde Flutter, se esperó el TTL real, se venció con el comando Laravel, se procesó el evento interno de expiración y B reservó después sin sobreventa.

El E2E UI de propuestas y finalización sigue pendiente. No se afirma aceptación integral de cada flujo visual ni cierre de 8A.3 completa.

## Causa raíz de las reservas B anteriores

El driver tenía las ramas `ttl-held`, `ttl-expired` y un `else` que creaba una reserva para B. La etapa `catalogo` también llegaba a ese `else`; así, una lectura de catálogo generaba un POST de apartado como B antes de que Flutter actuara. La respuesta HTTP quedaba en `idempotency_keys` como `empty_leg_booking.create`, usuario B, HTTP 201, con el ID de la reserva en el cuerpo. Los tiempos coinciden con las ejecuciones de catálogo de esos lotes. Los registros antiguos no conservaban cabeceras de procedencia, por lo que esa atribución histórica se sustenta en la rama determinista del driver y su correlación temporal, no en un header retroactivo.

Evidencia histórica conservada: lote `9841`, reservas 258–261, cliente 557; `e995`, reserva 262, cliente 562; `c6`, reserva 263, cliente 567; `7cd`, reserva 264, cliente 572. Cada reserva tiene cantidad 2, propietario B, registro idempotente HTTP 201 y evento outbox `empty_legs.booking.held`. El modo `catalogo` corregido (lote `b718bb11-4b9d-4276-8ed4-236e74e181b1`, publicación 236) fue verificado antes del nuevo test: listó A y B, obtuvo el catálogo, no hizo POST y terminó con 0 reservas y 3 disponibles.

El comando real de expiración es global. Además del fixture objetivo, venció esas siete retenciones sintéticas antiguas porque sus `expires_at` ya habían pasado; actualizó su estado de `held` a `expired` y agregó eventos `empty_legs.booking.expired`. No se borró ninguna fila ni se cambió su propietario. Esos eventos antiguos permanecen en outbox `pending`: se evitó procesar el outbox global y notificar otros fixtures; sólo se procesó el evento de la publicación validada.

La relación se comprobó en PostgreSQL: `empty_leg_bookings.client_id` tiene FK a `users.id`; el modelo apunta a `Usuario`. No existe FK de reserva a un perfil distinto. Los usuarios fixture no tienen perfil separado (`profile_id` de trazabilidad nulo); no se infirió igualdad por nombre de campo: la identidad autenticada y la FK persistida se compararon por sus IDs reales.

## Correcciones

- `tests/Support/empty_legs_local_driver.php`: `catalogo` ahora sólo verifica que A y B sigan sin reservas y que la publicación tenga 3/3 lugares; `ttl-held` sólo valida la reserva única de A; `ttl-client-b` es la única etapa que crea para B. Etapas desconocidas se rechazan. En `ttl-expired`, el listado de reservas ya no se usa como fuente de la retención vencida (el endpoint puede omitirla al pasar su plazo); el driver local consulta únicamente la fila exacta de publicación/cliente fixture, comprueba cantidad y vencimiento real y luego ejecuta el comando de expiración. No modifica `expires_at`.
- `app/Http/Intermediarios/EmptyLegLocalTraceIntermediario.php`, `routes/api_v1_empty_legs.php`, `routes/api_v1_autenticacion.php`: trazabilidad sólo con `APP_ENV=testing`, bandera explícita, PostgreSQL loopback y bases de prueba permitidas. Registra fuente permitida, request/run IDs, ruta, método, usuario efectivo, publicación/reserva, cantidad, dueño/estado persistidos, huella de idempotencia y HTTP. No guarda tokens, claves completas, contraseñas ni pasajeros.
- El trace de detalle corregido resuelve la publicación por la relación Empty Leg; no consulta una columna inexistente.
- `tests/Support/configure_empty_legs_flutter.py`, `2Movilskyg/lib/core/cliente_api.dart` y `2Movilskyg/integration_test/empty_leg_bookings_local_test.dart`: configuración privada por lote; la app sólo emite traza en build debug, con define local y host loopback; el test comprueba la sesión real A, exactamente dos lugares, pasajeros, estado vencido y B sólo después.

El primer reintento falló en `ttl-expired` con 409 `ttl_initial_hold_missing`: era una precondición defectuosa del driver que buscaba la reserva en un listado que deja de mostrarla al vencer, no una discrepancia de identidad. Se corrigió sin mutar esa fila y se usó una publicación nueva para la corrida válida.

## Evidencia cronológica

Los IDs de perfiles son nulos porque los usuarios sintéticos no tienen perfil separado. `available` se contrastó en PostgreSQL/API y las etapas del driver exigen cada valor esperado.

| Etapa | Lote / publicación | Solicitud / usuario | Reserva / propietario | Cantidad | Disponibles | HTTP / resultado |
|---|---|---|---|---:|---:|---|
| API aislada, antes de crear | `640271be-bad9-436a-98dc-26fac649d019` / 237 | `/auth/me`, A=581 | ninguna | — | 3 | 200, A confirmado |
| API aislada, crear | misma / 237 | `POST /client/empty-legs/237/bookings`, A=581 | 267 / 581 | 2 | 1 | 201 |
| API aislada, replay | misma / 237 | mismo POST y clave, A=581 | 267 / 581 | 2 | 1 | 201, mismo ID |
| API aislada, payload alterado | misma / 237 | misma clave, cantidad 1, A=581 | sin nueva reserva | 1 | 1 | 409 `IDEMPOTENCY_KEY_REUSED` |
| API aislada, aislamiento | misma / 237 | B=582 lee reserva 267 | 267 / 581 | — | 1 | 404 |
| API aislada, misma clave desde B | misma / 237 | B=582 POST con clave idéntica | 268 / 582 | 1 | 0 | 201; clave limitada al usuario, sin sobreventa |
| Preparar TTL | `371bdc6d-2ce5-4308-be38-6ac87b964a3c` / 240 | Preparador local | ninguna; cero reservas | — | 3 | base previa al test verificada |
| Login y catálogo Flutter | mismo / 240 | login y `/auth/me`, A=596; catálogo/detalle A=596 | ninguna | — | 3 | 200; no hubo POST de B |
| Apartado desde Flutter | mismo / 240 | `POST /client/empty-legs/240/bookings`, A=596 | 272 / 596 | 2 | 1 | 201, estado `held` |
| Lectura y pasajeros | mismo / 240 | GET reserva y PUT pasajeros, A=596 | 272 / 596 | 2 | 1 | 200; dueño y estado persistidos coinciden |
| TTL vencido, antes del scheduler | mismo / 240 | Flutter espera 66 s reales; `expires_at` vencido | 272 / 596 | 2 | 3 efectivos al liberar | vence sin cambiar fecha manualmente |
| Scheduler | mismo / 240 | `skygroup:expire-empty-leg-bookings` | 272 / 596 | 2 | 3 | código de comando 0; estado `expired` |
| Pago vencido | mismo / 240 | `POST .../272/payment-intents`, token A | ninguna | — | 3 | 409; no se creó intento de pago |
| Outbox/notificación | mismo / 240 | evento 1090, reserva 272 | outbox `processed`, attempts=1 | — | 3 | notificación interna `empty_legs.booking.expired` a A=596 y proveedor=595; ambas entregas in-app `sent` |
| Reserva posterior B | mismo / 240 | etapa Local Driver `ttl-client-b`, `POST /client/empty-legs/240/bookings`, B=597 | 273 / 597 | 2 | 1 | 201; A sigue `expired`, no se sobrevende |

La consulta de pago-availability del arnés HTTP aislado fue realizada por A y respondió 200; el cliente UI no necesitó solicitarla en la pantalla de apartados. En el E2E Flutter, las trazas para login, `/auth/me`, catálogo, detalle, POST, lectura y pasajeros usan siempre el mismo usuario autenticado 596; el POST persistió `client_id=596`. Las trazas del Local Driver identifican por separado el login de B=597 y su único POST posterior al vencimiento, que creó 273 como B. El POST de payment-intent del driver respondió 409 y no dejó fila en `empty_leg_payment_attempts`. `expires_at` de A fue `2026-12-15 11:42:08-06`; el test dejó transcurrir 66 segundos reales.

Idempotencia inspeccionada: Laravel busca por usuario autenticado + operación + clave; el hash del request contiene `empty_leg_id` y `quantity`. Por ello, B no puede recuperar una respuesta privada de A y reutilizar la clave de A contra otro Empty Leg del mismo cliente produce conflicto por payload distinto. La prueba HTTP ejercitó replay de A, payload alterado y mismo texto de clave desde B; otro `empty_leg_id` con la misma clave no se ejercitó como solicitud separada. En Flutter, AuthProvider borra el token local al salir y notifica la limpieza de sesión; los providers de reserva/pago reinician estado por cambio de cuenta y el journal de pago está keyeado por cuenta, reserva y propósito. No se ejecutó un cambio de cuenta con solicitudes pendientes durante este E2E.

El evento de outbox se procesó de forma dirigida mediante `ProcessEmptyLegOutboxEvent::dispatchSync(1090)` con notificaciones in-app habilitadas, email y push deshabilitados. Se evitó ejecutar el procesador global, que habría incluido otros eventos pendientes ajenos al escenario. La notificación de expiración se persistió una vez por destinatario; el evento quedó procesado con un intento.

## Resultados y limitaciones

- Flutter iOS integration test: **1 aprobado, 1 omitido**, `All tests passed`, 1:20. El primer intento anterior terminó fallido por la precondición del driver descrita arriba; el segundo completó el flujo base en publicación 239; tras agregar la aserción de acciones de pago, el tercero pasó en publicación 240 con trazabilidad del Local Driver.
- `flutter analyze` sobre el test TTL y `lib/core/cliente_api.dart`: limpio. Xcode build completado.
- HTTP aislado: creación, propietario, replay, conflicto por payload alterado, aislamiento 404 y clave igual de B probados en publicación distinta de Flutter.
- Laravel previamente aprobado y conservado: suite general 470 pruebas/2,987 aserciones/36 omitidas; Empty Legs/PostgreSQL 29/414; concurrencia 12/201; aislamiento DB 1/4; operacional 2/64. No se repitió la estabilización general.
- Vue no se modificó y sus 622 pruebas aprobadas previamente siguen registradas. No se repitieron en esta continuación.
- La advertencia Flutter `drag()` fue no fatal; la prueba avanzó y aprobó.
- Android, UI Flutter de reprogramación/finalización y el flujo visual completo Flutter→Vue siguen pendientes. La captura posterior al test mostró SpringBoard y no se conserva como evidencia de producto.

## Protección y comandos

Las conexiones verificadas usaron APP testing, host `127.0.0.1`, puerto 5432, base `empty_legs_8a1_profile`, rol `sky_legs_7a_local`, `DB_URL`/`DATABASE_URL` vacías y timezone UTC; configuración sin cache. El API y Local Driver escucharon sólo en `127.0.0.1`. Gateway de pagos local; no Stripe, cobros, email ni push reales. No se accedió a Render, no hubo migraciones, borrados, rollback, truncate ni cambio manual de registros existentes.

Comandos relevantes ejecutados: `php artisan skygroup:prepare-empty-legs-8a1-fixtures --scenario=8a3-ttl --execute` (entorno local verificado), `tests/Support/configure_empty_legs_flutter.py --scenario=8a3-ttl`, Local Driver loopback, `flutter analyze --no-pub integration_test/empty_leg_bookings_local_test.dart lib/core/cliente_api.dart`, `flutter test --no-pub integration_test/empty_leg_bookings_local_test.dart -d 8F661DCB-2BC1-4559-BBD2-16A841F01978 --dart-define-from-file=...`, `php -l` de archivos PHP cambiados y `git diff --check`.

## Git y archivos

Archivos de esta continuación: `app/Http/Intermediarios/EmptyLegLocalTraceIntermediario.php` (nuevo), `routes/api_v1_empty_legs.php`, `routes/api_v1_autenticacion.php`, `tests/Support/empty_legs_local_driver.php`, `tests/Support/configure_empty_legs_flutter.py`, este informe; Flutter: `lib/core/cliente_api.dart`, `integration_test/empty_leg_bookings_local_test.dart` e informe Flutter actualizado. Hay cambios preexistentes y artefactos de fases anteriores en ambos repositorios; se conservaron. No hubo commit ni push. `git diff --check` pasó en ambos repositorios.

Todos los lotes e historiales permanecen en el PostgreSQL local. El fixture 238 del reintento fallido tampoco se borró; conserva su registro sin cambiar propietario ni fecha. Los fixtures válidos 239 y 240 conservan A vencido y B apartado para evidencia. Los siete holds anteriores vencidos por el comando permanecen como registros `expired` con eventos outbox pendientes.

## Fase 8A.3.2 — evidencia local adicional (15 de diciembre de 2026)

Se conservaron los cambios y registros previos. Todo lo siguiente utilizó únicamente PostgreSQL local `empty_legs_8a32_e2e`, `empty_legs_8a32_phpunit` o `empty_legs_8a32_mobile` (loopback, usuario `sky_legs_7a_local`); no se accedió a Render. Email y push estuvieron deshabilitados; pagos usaron el gateway local simulado. Las nuevas bases se crearon de forma aditiva y no se borró ni truncó ninguna base o fila.

- API de idempotencia: misma clave y mismo payload recuperaron la reserva X (HTTP 201, mismo ID); misma clave en Y y misma clave con cantidad distinta devolvieron HTTP 409 `IDEMPOTENCY_KEY_REUSED`; cliente B pudo usar su propio ámbito de clave; B no pudo leer la reserva de A (HTTP 404). No hubo duplicado en Y. Una reserva de prueba creada al probar configuración de pagos no disponible se canceló por endpoint autorizado y se conservó.
- Reprogramación: Vue autenticado creó una propuesta real en la DB móvil (`7310274b-8ad7-45e4-9041-50acc9249baf`); Flutter iOS la aceptó desde el centro de notificaciones. Después de la aceptación, otra propuesta (`772341e5-0271-408d-a7ba-a11d209af1e8`) fue creada desde Vue para ensayar el rechazo en Flutter. Ambos casos usan vuelo/reserva sintéticos y proveedor/cliente propietarios.
- Invariantes tras aceptación: la propuesta quedó `accepted`; reserva `confirmed`; total 245000, pagado 122500, reembolsado 0; horario original persistió. Aceptar una propuesta no ejecutó ni fingió aplicar el cambio comercial de horario. El outbox real procesó sólo dos eventos nuevos de esa DB móvil; la notificación de la decisión fue marcada leída por el cliente. Email/push permanecieron apagados.
- Suites: `vendor/bin/phpunit -c phpunit.empty-legs-8a32.xml` pasó 29 pruebas/414 assertions; `EmptyLegOperationalE2ETest` pasó 2/64. La regresión específica de reserva y pago en Flutter pasó 19 pruebas. La prueba iOS de aceptación de propuesta pasó previamente 1 caso (otros dos casos del archivo omitidos por el selector visual). `git diff --check` pasó en Vue; el resultado de los otros repositorios se registra al cierre.
- Vue real en Chrome autenticado: operaciones proveedor y administrador y envío de propuesta por interfaz. Capturas: `docs/screenshots/empty-legs-8a32-provider-operations.png`, `...admin-operations.png`, `...provider-proposal-created.png` (esta última captura representa la propuesta en estado propuesto, antes de la decisión móvil).
- La trazabilidad de rutas sólo se conecta explícitamente bajo `APP_ENV=testing`, bandera `EMPTY_LEG_8A3_TRACE`, PostgreSQL en loopback y allowlist fija de dos DB históricas. Registra huella de clave y datos operativos mínimos; no registra token, contraseña, client secret ni pasajeros. La configuración de servidores de prueba se pasó por proceso, no se escribió en `.env`.

**Cierre parcial, no certificación integral:** el rechazo Flutter terminó correctamente: la propuesta `772341e5-0271-408d-a7ba-a11d209af1e8` quedó `rejected`, con reserva `confirmed` y cifras sin cambios. No se ha probado con HTTP real retrasado un cambio de sesión A→B mientras quedan pendientes solicitudes de reserva/pago; las pruebas unitarias cubren descarte de respuestas viejas y aislamiento de estado, no sustituyen ese E2E requerido. Tampoco quedó demostrada la finalización operativa proveedor+admin+notificación al cliente ni la ruta de menú móvil. Se intentó desde Vue el vuelo fixture ID 3, pero el control de fecha correctamente lo mantuvo deshabilitado: su salida está todavía en el futuro respecto al reloj real. No se envió la solicitud de finalización ni se escribió una finalización falsa. La suite Vue general 622/622 y build exitoso pertenecen a la ejecución ya completada de esta fase; build advierte chunks grandes. No se repitieron TTL ni el arnés financiero completo porque usan bases antiguas/históricas y no era seguro procesar sus eventos globales. No se modificaron migraciones históricas; sin commit, push ni despliegue.

**Dictamen al corte:** NO-GO para declarar cerrada 8A.3, NO-GO para iniciar 8B y NO-GO para pagos reales. Los bloqueos pendientes se detallan en el entregable de cierre.

## Fase 8A.3.3 — ejecución operativa adicional (15 de diciembre de 2026)

Se crearon dos bases nuevas y vacías antes de migrarlas: `empty_legs_8a33_e2e` para cambio de sesión y `empty_legs_8a33_ops` para finalización/notificaciones. Sólo se aplicaron las migraciones a esas bases con `APP_ENV=testing`, PostgreSQL local por loopback, usuario `sky_legs_7a_local`, zona PostgreSQL UTC y `php artisan migrate --force`. No se consultó Render ni se conectó a producción. Se usaron usuarios, proveedores, aeronaves, aeropuertos, publicaciones y reserva sintéticos; no se borraron fixtures ni filas.

### Resultado operativo confirmado en Vue y Laravel

En `empty_legs_8a33_ops`, el proveedor sintético A (user 1/provider 1) autenticó en Vue local y abrió `/renta/operador/empty-legs/3`. Para corregir el entorno local, Vue se sirvió en `127.0.0.1:5177` con `VITE_API_URL`/`VITE_API_BASE_URL=http://127.0.0.1:8769/api/v1` y `VITE_USE_DEV_API_PROXY=false`; antes el proxy de Vite había enviado `/api/v1/auth/login` al propio servidor frontend y devolvía 403 `Origin not allowed`. Laravel se reinició sólo con CORS limitado a ese origen local. No se cambió archivo de entorno.

La UI mostró la finalización y exigió nota de 15 caracteres. Con la casilla confirmada y nota operativa válida, Vue envió `POST /api/v1/operator/empty-legs/3/complete`; Laravel contestó HTTP 200 con completion id 1, `empty_leg_id=3`, `completed_by_user_id=1` y `financial_obligations_changed=false`. El replay autorizado del proveedor A devolvió HTTP 200 y el mismo id 1. Proveedor B contra ese leg recibió HTTP 404; el cliente recibió HTTP 403. Listado de proveedor y administrador devolvió HTTP 200, una finalización. Los valores de booking fixture después de completar fueron total 245000, pagado 122500 y reembolsado 0, estado `confirmed`; la respuesta del servicio declaró que las obligaciones financieras no cambiaron.

La validación HTML de nota vacía hizo cero solicitudes POST. Capturas reales del navegador: `docs/screenshots/empty-legs-8a33-provider-before.png` (detalle antes del envío), `...provider-after.png` (HTTP 200 y mensaje de invariantes) y `...admin-completion.png` (tabla administrativa con #3, proveedor/actor, UTC y nota). La captura `provider-before.png` se tomó después de la salida, antes de enviar; el control previo a la salida no quedó capturado en este recorrido. La corrida de captura separada para el leg futuro #1 no localizó el componente en 30 s y no se cuenta como evidencia.

### Outbox

Al completarse el vuelo se agregó evento id 9 `empty_legs.flight.completed`, agregado `booking` id 1. El consumidor local informó `Queued 9 Empty Leg outbox events`; el worker `queue:work --queue=empty-legs-notifications --stop-when-empty --tries=1` terminó. El consumidor procesó además eventos sintéticos previos de la misma base nueva. PostgreSQL mostró notificaciones internas para cliente C (user 5), proveedor y administradores; la notificación del cliente tiene tipo `empty_legs.flight.completed`. Push y email estuvieron apagados. No se generó correo, push ni cargo externo.

### Cambio de sesión con respuestas HTTP reales demoradas

La base `empty_legs_8a33_e2e` y el proxy de loopback mantuvieron en memoria, en dos etapas, respuestas reales de Laravel mientras se cambió de A a B. El test Flutter `respuesta HTTP real de A se descarta después de cambiar a B en reservas y finanzas` terminó `All tests passed` (1 prueba). La reserva de A se confirmó en Laravel con HTTP 201 y booking id 4, propietario user 3, estado `held`, publicación 2; el proxy verificó esa fila en PostgreSQL antes de liberar la respuesta. Después del cambio de cuenta, el historial de B no incluyó el id 4 y la respuesta antigua no abrió el flujo de pasajeros. Tras reautenticar A, el proxy retuvo el GET financiero HTTP 200 del booking 2; B obtuvo HTTP 404 al solicitar el historial de pagos de A. Liberada la respuesta de A, el proveedor financiero mantuvo disponibilidad/historial vacíos bajo B.

IDs generados por el proxy local: reserva `6b7a464a-a8fa-4154-b5ad-0c6b5f967384`, finanzas `13bee404-3087-45f6-a4c5-9be752b58762`. PostgreSQL informó para booking 2 un intento existente `succeeded`; el caso no creó ni capturó cargo adicional. La base conserva también booking sintético id 3 de un intento previo que alcanzó el HTTP 201 pero falló en la aserción del código HTTP del control de liberación; no se eliminó. La solicitud limpia aprobada del test es booking id 4. Otros dos intentos iniciales fallaron antes del POST por tutorial/selector y dejaron la base sin cambios; se corrigió el harness para usar el `EmptyLegBookingProvider.submit` que invoca la acción del catálogo, y el proxy pasó a comprobar HTTP y dueño persistido.

Un error de temporización anterior al recorrido Vue invocó la ruta de finalización en `empty_legs_8a33_e2e` cuando ya había pasado la salida sintética y creó una fila id 1 para el leg 6 (actor provider B); la fila se conserva, no se borró y no se usa como evidencia UI. Esta base se mantiene aislada de la evidencia operativa limpia descrita arriba.

### Comandos/resultados de esta fase

- Migraciones aditivas en ambas bases aisladas: completadas; no se ejecutó comando destructivo.
- `skygroup:process-empty-leg-notifications --limit=100`: `Queued 9 Empty Leg outbox events` en la base nueva de operaciones.
- `queue:work --queue=empty-legs-notifications --stop-when-empty --tries=1`: terminó sin error visible.
- Verificación API local: proveedor A GET lista 200 (1); admin GET lista 200 (1); proveedor B POST recurso ajeno 404; cliente POST 403; replay proveedor A 200 mismo completion id 1; cliente C GET notificaciones 200 (5 en ese instante).
- Outbox id 9 terminó `processed`; las cuatro entregas `in_app` quedaron `sent`; notificación del cliente id 13 se marcó leída por Flutter en 14:28 local.
- `npm test -- src/__tests__/emptyLegOperationsWorkspace.spec.js`: 1 archivo y 6 pruebas pasadas. Prueba Flutter de notificación visible y apertura de reserva: 1 prueba, `All tests passed`. Prueba Flutter de cambio A→B con respuestas demoradas: 1 prueba, `All tests passed`. `dart analyze integration_test/empty_leg_bookings_local_test.dart`: `No issues found!`. `git diff --check` pasó en los tres repositorios.

**Dictamen 8A.3.3:** finalización proveedor→Laravel→admin, notificación interna→centro Flutter→detalle de reserva y aislamiento de respuestas reales con cambio A→B están demostrados en entornos locales nuevos. La prueba de apartar se disparó desde el `EmptyLegBookingProvider` de Flutter para aislar el control de sesión; el intento de activar su CTA visible quedó bloqueado por el tour/widget, así que ese recorrido visual de creación no se certifica en esta fase. Los dos hilos HTTP demorados sí son reales y la reserva resultante pertenece a A. GO local para cierre de los objetivos de 8A.3.3; detenerse aquí para revisión. No iniciar 8B ni pagos reales.
