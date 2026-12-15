# Fase 7D — evidencia de integración local

Fecha de verificación: 14 de diciembre de 2026. Alcance: integración de Laravel, Vue 3 y Flutter contra la PostgreSQL local `empty_legs_7a_local_20261212`. No se usó Render, producción ni Stripe. No se ejecutaron migraciones.

## Seguridad del entorno

Antes de iniciar Laravel se verificó `APP_ENV=testing`, PostgreSQL en loopback `127.0.0.1`, base `empty_legs_7a_local_20261212`, rol `sky_legs_7a_local`, sin `DB_URL`/`DATABASE_URL` ni configuración cacheada. El `.env` normal apunta a Render, por lo que no se utilizó. Las flags persistentes de `.env.testing` quedaron apagadas: bookings, payments, notifications, push y email. El servidor HTTP aislado de la prueba habilitó bookings y notificaciones internas solo en su proceso; payments, push y email siguieron desactivados.

Los fixtures son registros sintéticos aditivos creados por `skygroup:prepare-empty-legs-7d-fixtures`. El comando requiere `--execute`, `EMPTY_LEG_7D_FIXTURES=1`, testing y una lista cerrada de conexión local. No borra ni modifica datos existentes y ahora reutiliza un lote de prueba que ya existe en la misma base en vez de duplicarlo. Las credenciales aleatorias viven únicamente en `storage/app/private/empty-legs-7d-<batch>.json` (0600); no incluir ese archivo en Git ni copiar contraseñas a logs. No ejecutar `migrate:fresh`, `migrate:reset` o `db:wipe`.

Para preparar en una base vacía aprobada, después de revisar `php artisan --env=testing about` y la conexión efectiva:

```sh
APP_ENV=testing EMPTY_LEG_7D_FIXTURES=1 php artisan --env=testing skygroup:prepare-empty-legs-7d-fixtures --execute
```

La prueba de HTTP se realizó con `http://127.0.0.1:8765/api/v1`. Las excepciones de flags se pasaron solo al proceso local del servidor y no se guardaron en `.env.testing`:

```sh
APP_ENV=testing EMPTY_LEG_BOOKINGS_ENABLED=true EMPTY_LEG_PAYMENTS_ENABLED=false \
EMPTY_LEG_NOTIFICATIONS_ENABLED=true EMPTY_LEG_PUSH_ENABLED=false EMPTY_LEG_EMAIL_ENABLED=false \
EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS=<id-admin-finanzas-local> \
php artisan --env=testing serve --host=127.0.0.1 --port=8765
```

`EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` recibió el ID del admin sintético de finanzas. Se omitieron claves y secretos.

## Corrección técnica

La resolución HTTP de pagos fallaba porque `EmptyLegPaymentGateway` no tenía binding en el contenedor. Se añadió el binding a `StripeEmptyLegPaymentGateway` en `ProveedorServicioAplicacion` y una prueba de contenedor. La resolución está arreglada; pagos reales no se ejercitaron porque la flag y las credenciales Stripe permanecieron apagadas.

Se registró el comando de fixtures en `bootstrap/app.php`. El primer intento de creación se revirtió por completo al fallar la validación de tipo de fecha. Se corrigió la aceptación de `DateTimeInterface`; una segunda ejecución creó el lote local. Se corrigió también el rol de tres usuarios sintéticos antes de iniciar el recorrido HTTP y se corrigió el parámetro de búsqueda para reutilizar una publicación HTTP previa en la suite de repetición.

## Resultado de HTTP real contra Laravel

El script temporal de integración usó `urllib` contra el servidor Laravel local y mantuvo tokens en memoria. Pasaron 41 comprobaciones de estado HTTP:

- Preflight CORS desde `http://localhost:5173`: 204; petición sin autenticación: 401.
- Login y `/auth/me` de dos proveedores aprobados, tres clientes y dos administradores: 200.
- El proveedor A consultó el listado: 200, creó una publicación: 201 y la publicó: 200.
- El proveedor B no pudo leer ni editar la publicación de A: 404 en ambos casos.
- El administrador leyó publicaciones: 200; catálogo y detalle de cliente: 200.
- Apartados de 2 y 3 asientos: 201; intento adicional de 4: 409; 3 restantes: 201; disponibilidad resultante: 0.
- Pasajeros excedentes: 422; listas válidas: 200.
- El cliente B no leyó la reserva de A y el proveedor B no leyó una reserva de A: 404.
- Cancelación de apartado impago: 200; dos asientos liberados y disponibilidad restaurada: 200.
- Capacidades de administradores: 200, pero reembolsos siguieron no disponibles con pagos apagados; un cliente recibió 403 en API financiera.
- Logout: 200; token posterior: 401.

La reserva del cliente A fue cancelada; las reservas de los clientes B y C quedaron como registros sintéticos locales en estado `held`. No se borraron. Por esto la base de integración conserva inventario consumido hasta expirar esos apartados.

## Outbox y aislamiento de notificaciones

Con notificaciones internas habilitadas solo para el proceso local, `skygroup:process-empty-leg-notifications --limit=100` encoló 11 eventos del lote. La cola de testing los procesó sin push ni correo externo. El proveedor A listó y marcó su notificación (200); el proveedor B no pudo marcar la notificación de A (403), y su listado quedó vacío. El cliente y el administrador consultaron sus endpoints (200) y no recibieron notificaciones ajenas.

No se configuraron ni simularon Firebase, APNs, correo electrónico, Stripe Live/Test, cargos ni reembolsos externos.

## Pruebas automatizadas

| Proyecto | Comando | Resultado |
|---|---|---|
| Laravel | `APP_ENV=testing php artisan test --env=testing --compact tests/Feature/EmptyLegBookingTest.php tests/Feature/EmptyLegPaymentTest.php tests/Feature/EmptyLegFinancialPhase6DTest.php tests/Feature/EmptyLegOutboxNotificationsTest.php` | Antes de crear fixtures: 26 pasaron, 349 aserciones. Al repetir después del HTTP, 25 pasaron y 2 fallaron porque los registros persistentes del lote afectan la expiración y el resumen financiero. No borrar el lote para forzar el verde. |
| Vue | `npx vitest run src/__tests__/emptyLegOperationsWorkspace.spec.js src/__tests__/emptyLegBookings.spec.js src/__tests__/emptyLegFinancialWorkspace.spec.js src/__tests__/adminEmptyLegs.spec.js src/__tests__/emptyLegPortal.spec.js --reporter=dot` | 5 archivos, 55 pruebas pasaron. |
| Vue | `npm test -- --reporter=dot` | 84 archivos pasaron; 7 fallaron; 612/622 pruebas pasaron, 10 fallaron y Vitest informó 2 errores de teardown. Fallos en suites existentes de crew, registro y notificaciones de vuelos, fuera de Empty Legs. |
| Vue | `npm run build` | Correcto, Vite produjo `dist`. |
| Flutter | `flutter test test/empty_legs/empty_legs_test.dart test/empty_legs/empty_leg_booking_test.dart test/empty_legs/empty_leg_notifications_7b_test.dart test/empty_legs/empty_leg_payment_test.dart` | 28 pasaron y 1 falló con incompatibilidad del shader `ink_sparkle.frag` del SDK. |
| Flutter | `flutter test` | 308 pasaron antes del fallo; 9 fallaron, 1 omitida. El error visible del shader `ink_sparkle.frag` también afecta pruebas ajenas a Empty Legs. |
| Flutter | `flutter analyze --no-pub` | Terminó con dos advertencias existentes en `lib/core/app_theme.dart` (`cupertino.dart` no usado y símbolo no exportado). |
| Laravel | `tests/Unit/EmptyLegPaymentGatewayBindingTest.php` | 1 pasó al añadir el binding. En la última ejecución combinada quedó incluido: 25 pasaron, 2 fallaron por contaminación de datos persistentes descrita arriba. |

La ejecución de concurrencia no se lanzó: el test existente está protegido por la base distinta `empty_legs_5a_concurrency`, no por la base de integración aprobada. No se creó ni migró otra base durante esta fase.

## Límite de integración visual y móvil

Vue se validó mediante su suite dirigida y build; no hubo inspección visual ni captura con navegador automatizado en esta sesión. Flutter detectó un iPhone Simulator disponible, pero la integración de UI requiere `EMPTY_LEGS_LOCAL_DRIVER` (servicio de etapas) y contraseñas por dart-defines. Este repositorio no incluye ese driver. Los tests de integración se dejaron sin ejecutar para no inventar un endpoint de control. Por ello se confirma integración HTTP Laravel y cobertura de contratos/UI automatizada, pero no un recorrido visual Flutter contra API desde emulador ni una captura.

## Estado de fuentes

No se modificó Flutter. Los cambios de Vue preexistentes de Fase 7C se conservaron; en esta fase solo se añadirá su referencia documental. No se hicieron commits, pushes ni despliegues. No se ejecutaron operaciones contra producción.
