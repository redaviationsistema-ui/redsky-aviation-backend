# Preparación de despliegue Laravel y transición financiera — Fase 5C.5.2D.3F.0

## Estado aprobado y baseline A1

La migración `2026_12_22_000003_create_financial_permissions` se aplicó en el PostgreSQL A1 autorizado. El catálogo tiene 18 filas y `user_financial_permissions` tiene cero filas. No se hizo bootstrap persistente ni se modificaron cuentas reales.

Baseline posterior a la migración:

| Huella | Valor |
|---|---|
| Ledger | `cf477ccecd74b885f21b8898529af3cf` |
| Esquema | `32d2f3384566f34796a6a4d21d8a344b` |
| Filas | `9663417f7bdcd8e1a1f005673144d867503d0cbb7209739e519e5d60f837a8be` |
| Suite A1 | 196 pruebas, 1,414 assertions, cero fallos |

La huella anterior aprobada (181 pruebas) ya incluía la migración Charter `2026_12_22_000002_add_charter_stripe_mode_isolation`. La financiera está ordenada como migración `000003` posterior a ella. El histórico más antiguo que documenta `000002` como pendiente no describe el baseline A1 más reciente.

## Inventario de variables y mapeo

No se consultó Render ni se leyeron valores productivos. Los nombres se verificaron en configuración, rutas y `.env.example`.

| Variable/configuración | Alcance actual | Transición |
|---|---|---|
| `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` | Empty Legs: antes protegía administración TEST, escrituras y capacidades; sigue en `config/empty_legs.php`, pero el middleware financiero nuevo no la consulta como fallback | Sustitución eventual por permisos persistidos; no retirarla de Render hasta transición aprobada |
| `CHARTER_TEST_PAYMENT_ADMIN_USER_IDS` | Charter: administración de autorización TEST y fixtures sintéticos | Mantener; no se sustituye en esta fase |
| `CHARTER_FINANCIAL_ADMIN_USER_IDS` | Charter finanzas generales y defaults de pago manual/evidencia/documentos | Mantener |
| `CHARTER_REFUND_ADMIN_USER_IDS` | Charter reembolsos y lectura financiera relacionada | Mantener |
| `CHARTER_MANUAL_REFUND_ADMIN_USER_IDS` | Charter reembolso manual/evidencia | Mantener |
| `CHARTER_MANUAL_PAYMENT_ADMIN_USER_IDS` | Charter pagos manuales; fallback de configuración al allowlist financiero general si la lista queda vacía | Mantener |
| `CHARTER_EVIDENCE_ADMIN_USER_IDS` | Charter evidencia; fallback de configuración al allowlist financiero general si la lista queda vacía | Mantener |
| `CHARTER_CONTRACT_DOCUMENT_ADMIN_USER_IDS` | Documentos de contrato Charter; fallback al allowlist financiero general si está vacío | Mantener |
| `CHARTER_RECONCILIATION_USER_IDS` | Conciliación Charter | Mantener |
| `CHARTER_FINANCIAL_AUDIT_USER_IDS` | Auditoría financiera Charter | Mantener |

No hay allowlist Empty Legs en código compartida con Charter; sí existen rutas antiguas de Charter con middleware propio. `CHARTER_PAYMENT_WRITES_ENABLED`, switches Charter de reembolsos/conciliación y los switches Empty Legs no son listas de usuarios: continúan siendo gates financieros independientes.

### Relación allowlist Empty Legs → permisos

El allowlist antiguo era una condición general, no guardaba qué capacidad tenía cada ID. En algunas rutas las lecturas solo exigían rol admin, mientras la misma lista se consultaba para mutaciones sensibles y autorización TEST. Por tanto, no se puede inferir la intención de mínimo privilegio por usuario a partir del ID.

| Permiso persistido | Candidato de revisión legacy | Decisión requerida |
|---|---|---|
| `empty_legs.financial_reports.read`, `payments.read`, `refunds.read`, `exceptions.read` | IDs admins del allowlist o administradores que ya operaban las vistas | Aprobar cada lectura individualmente; el allowlist no demuestra necesidad de todas |
| `test_access.accounts.read/authorize/revoke`, `test_access.providers.read/authorize/revoke`, `test_access.audit.read` | IDs que administraban el test access Empty Legs | Revisar funciones y otorgar cada acción por separado |
| `refunds.create` | IDs habilitados en la lista para el middleware financiero | Aprobar solo personal de reembolso |
| `payments.reconcile`, `refunds.reconcile`, `exceptions.resolve` | IDs que compartían la misma barrera general | Separar por responsabilidad; no conceder todas automáticamente |
| `financial_permissions.read/assign/revoke` | No hay equivalente legacy seguro | Permisos administrativos nuevos; inicializar deliberadamente y controlar autoasignación |

La migración no trasladó IDs ni asignó permisos. Las 18 filas son las 15 capacidades Empty Legs y tres de administración financiera. No existe permiso heredado de Empty Legs a Charter.

## Identificación de administradores productivos — consulta futura

No se ejecutaron consultas productivas ni se inventaron IDs. Cuando exista autorización de lectura y un canal Render aprobado, ejecutar solo consultas de lectura sin seleccionar hashes/password/tokens. Ejemplo SQL parametrizable, con el ID legacy pasado como parámetro privado y sin imprimir el valor de la variable en logs:

```sql
SELECT u.id, u.name, u.status, u.role,
       r.code AS active_role,
       fp.code AS persisted_permission,
       ufp.is_active, ufp.granted_at, ufp.revoked_at
FROM users u
LEFT JOIN user_roles ur ON ur.user_id = u.id
LEFT JOIN roles r ON r.id = ur.role_id AND r.is_active = TRUE
LEFT JOIN user_financial_permissions ufp ON ufp.user_id = u.id
LEFT JOIN financial_permissions fp ON fp.id = ufp.financial_permission_id AND fp.is_active = TRUE
WHERE r.code = 'admin'
ORDER BY u.id, fp.code;
```

Cruzar este resultado con un inventario autorizado de IDs legacy de forma local/segura, no escribiendo la lista en consola o tickets. Verificar status `active`, rol `admin` vigente, función aprobada y concesiones/revocaciones existentes. La consulta de lista y detalle de permisos no revela credenciales.

## Bootstrap y transición sin fallback

Comando revisado: `financial-permissions:bootstrap-admin {user_id} {--reason=}`. Requiere terminal interactiva, razón de 8–500 caracteres, usuario existente activo con rol admin activo y confirmación explícita. En transacción concede `financial_permissions.read/assign/revoke`, audita cada permiso y falla si ya existe bootstrap. Las pruebas A1 controladas pasan; no se ejecutó en Render.

Ejemplo solo de referencia (no es un ID real):

```sh
php artisan financial-permissions:bootstrap-admin 123456 --reason="Aprobación interna REF-XXXX, responsable y fecha"
```

El comando concede administración del catálogo, **no** permisos financieros Empty Legs. Por el rechazo de autoasignación, el primer administrador no puede concederse permisos operativos a sí mismo por la API. La propuesta operativa es:

1. Confirmar antes del despliegue una ventana breve de mantenimiento para las operaciones administrativas Empty Legs, si no se prepara una vía de concesión auditada con artefacto de release.
2. Respaldar producción y confirmar identidad/ledger por mecanismo autorizado; nunca ejecutar el runner A1 contra producción.
3. Aplicar únicamente migraciones revisadas y realmente pendientes, en orden, con respaldo comprobado. No asumir que A1 y producción comparten ledger.
4. Usar un one-off del mismo artefacto Laravel nuevo para el bootstrap interactivo antes de poner tráfico en el release nuevo, si Render permite ejecutar la tarea contra la misma DB sin activar el servicio. Si no, documentar/autorizar ventana de mantenimiento antes de activar código fail-closed.
5. Con un segundo administrador activo aprobado (o un operador de transición aprobado), conceder mediante la API el conjunto mínimo a cada persona; el bootstrap inicial no habilita cobros, autorizaciones TEST, reembolsos ni conciliación.
6. Verificar asignaciones, `audit_logs`, `/api/v1/admin/empty-legs/financial-capabilities` y los accesos permitidos/denegados. Confirmar que lecturas no habilitan escrituras y que Charter continúa con sus gates propios.
7. Mantener las variables legacy sin cambios durante validación. Retirar `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` en una fase posterior, tras verificar todas las rutas que todavía la consulten. No retirar listas Charter.

No hay hoy mecanismo de doble lectura ni fallback de la lista Empty Legs; una activación sin concesiones previas puede bloquear las rutas financieras. La opción de zero-downtime requiere preparar un mecanismo de importación explícito, limitado por un inventario aprobado y totalmente auditado, o ejecutar bootstrap/concesiones desde el nuevo artefacto antes de cambiar tráfico. Esta fase no modifica código para añadir ese mecanismo ni ejecuta la secuencia productiva.

## Stripe TEST/LIVE — matriz de configuración

Nombres confirmados por `config/empty_legs.php` y `config/services.php`. Un modo de pago se determina por clasificación persistida, no por `APP_ENV` ni payload de cliente.

| Control | TEST | LIVE |
|---|---|---|
| Catálogo/reservas | `EMPTY_LEG_BOOKINGS_ENABLED=true` | Igual; mantener el valor existente aprobado |
| Switch maestro de pagos | `EMPTY_LEG_PAYMENTS_ENABLED=true` | Igual; activar solo con evaluación de obligaciones pendientes |
| Gate de ámbito | `EMPTY_LEG_TEST_PAYMENTS_ENABLED=true` | `EMPTY_LEG_LIVE_PAYMENTS_ENABLED=true` |
| Secreto Stripe | `STRIPE_TEST_SECRET_KEY` con `sk_test_` | `STRIPE_SECRET_KEY` con `sk_live_` o `rk_live_` |
| Publicable | `STRIPE_TEST_PUBLISHABLE_KEY` con `pk_test_` | `STRIPE_PUBLISHABLE_KEY` con `pk_live_` |
| Webhook | `STRIPE_TEST_WEBHOOK_SECRET` y modo `test` | `STRIPE_WEBHOOK_SECRET` y `STRIPE_WEBHOOK_SECRET_MODE=live` |

Para probar solo TEST, mantener el gate LIVE en el estado aprobado y usar credenciales/endpoint test. Nunca copiar claves de un modo al otro. `STRIPE_WEBHOOK_SECRET_MODE` es requerido y debe coincidir con la clave/evento; el código verifica `event.livemode`. La disponibilidad también exige schema PostgreSQL, clasificación sintética coherente, autorización activa, pasajeros completos, estado pagable, importes y moneda válidos. No usar APP_ENV para decidir TEST/LIVE. Los defaults de `.env.example` mantienen Empty Legs deshabilitado; `EMPTY_LEG_LIVE_PAYMENTS_ENABLED` se consume en código aunque no esté listado en ese bloque de ejemplo.

Los switches y valores actuales de producción deben revisarse mediante acceso autorizado, en pantalla segura de Render, sin imprimir secretos. Esta fase no los consultó ni cambió. Para el escenario TEST el servicio exige conjuntamente los switches maestro, de booking y TEST, además de credenciales TEST coherentes; habilitar solo un switch no habilita PaymentSheet. LIVE también requiere los switches maestro, booking y LIVE. Conservar el estado operativo vigente de LIVE durante la preparación; revisar pagos/intentos pendientes antes de proponer cambios.

## Empty Legs TEST — flujo real

Rutas administrativas existentes, ahora protegidas por permiso persistido exacto:

1. Autorizar cliente: `POST /api/v1/admin/empty-legs/test-access/accounts`, body `{user_id, reason}`; usuario debe tener rol `client`.
2. Autorizar proveedor: `POST /api/v1/admin/empty-legs/test-access/providers`, body `{provider_id, reason}`; servicio rechaza proveedor con Empty Legs o aeronave productiva existente.
3. Preparar aeronave/publicación sintética mediante el flujo administrativo TEST existente, sin reutilizar activos comerciales. La clasificación persistida de aeronave/leg/publicación debe ser TEST y coincidir; el cliente debe mantener autorización activa.
4. Cliente crea reserva por `POST /api/v1/client/empty-legs/{leg}/bookings` bajo las reglas normales. No se envía un flag para escoger Stripe mode.
5. `GET /api/v1/client/empty-leg-bookings/{booking}/payment-availability` devuelve modo y acciones solo si todos los gates están listos.

La capacidad deposit requiere reserva `held` no expirada, publicación visible, pasajeros completos, depósito positivo dentro de límites Stripe y ninguna condición financiera de revisión/intento activo. `full` aplica si no se ha pagado y el total es válido. `balance` aplica en reserva confirmada parcialmente pagada/en proceso, antes de vencimiento del saldo y salida. Respuesta relevante: `payment_mode`, `payments_enabled`, `payments_available`, `stripe_publishable_key`, `currency`, importes `*_minor`, `actions` con `amount_minor`, `unavailable_reasons`, `financial_status`, `active_attempt`. Laravel vuelve a validar la acción, importe, moneda, modo, metadata y estado al crear y verificar el pago. No se debe suponer que `payments_enabled=true` implica disponibilidad.

Endpoints de autorización/revocación y consulta: `GET/POST /api/v1/admin/empty-legs/test-access/accounts`, `POST .../accounts/{account}/revoke`, `GET/POST .../providers`, `POST .../providers/{provider}/revoke`, `GET .../audit`. Cada acción exige permiso separado. No se creó reservación en esta fase. Booking 13 sigue intacta y no se reclasifica.

## Webhooks y conciliación

Las rutas registradas son `POST /api/v1/webhooks/stripe` y `POST /api/v1/stripe/webhook`; ambas usan el mismo controlador y validador. `/api/v1/webhooks/stripe` es la ruta canónica recomendada porque la usa el E2E local; la segunda se conserva como alias compatible. Verificar la URL pública real y la selección de endpoint en Stripe en una fase autorizada.

Checklist operativo (sin enviar eventos):

- Registrar endpoint/destinos TEST y LIVE de forma separada en Stripe; configurar los secretos de firma correspondientes y modo explícito.
- Confirmar que firma se valida con secretos configurados, que `event.livemode` coincide con el secreto que validó y que se rechaza mismatch.
- Confirmar idempotencia por proveedor/event ID, lock transaccional y detección de hash/product scope discordante.
- Empty Legs valida clasificación, modo persistido, metadata, importe/moneda, booking y PaymentIntent; revisa eventos duplicados, recupera intentos y mantiene reembolso/conciliación auditables.
- Charter conserva clasificación, operación y autorización Charter; no compartir permisos ni scopes.
- Probar webhooks solo con Stripe CLI/fixtures simulados autorizados, nunca con secretos ni pagos reales en esta fase.

## Contratos API y compatibilidad de clientes

La referencia de permisos, rutas administrativas, payloads, paginación y estados HTTP está en `docs/financial-permissions-phase-5c-5-2d-3b.md`. `financial-capabilities` distingue `can_view_financial_permissions`, `can_assign_financial_permissions` y `can_revoke_financial_permissions`; `can_manage_financial_permissions` requiere las tres. Los permisos de lectura, autorización, revocación y auditoría son distintos; `503 financial_permission_schema_unavailable` indica que la ruta no debe reintentarse como si fuera un rechazo de credenciales. `financial-capabilities` es solo guía UI, no autorización.

Flutter no requiere cambios para esta transición: Laravel sigue entregando `payment_mode`, `payments_enabled`, `payments_available`, `stripe_publishable_key`, `actions` (`deposit`, `full`, `balance` y `amount_minor`), `unavailable_reasons`, estado financiero y contrato. El cliente no puede elegir modo Stripe. El estado y confirmación contractual siguen siendo respuesta de Laravel. Esta fase no modifica Vue ni Flutter.

## Despliegue Render y recuperación — plan, no ejecución

El repositorio `render.yaml` define servicio Docker `laravel-api`, auto deploy por commit, health check de plataforma `/up` y servicio cron de outbox que ejecuta un comando acotado. Docker usa Apache y `docker/start-apache.sh`; instala Composer con `--no-dev --optimize-autoloader`. Composer scripts generales sí incluyen `migrate --force` en `setup`, pero el Dockerfile no ejecuta `composer setup`; verificar la configuración efectiva del servicio antes de aprobar cualquier migración. No usar ese setup contra una DB productiva.

- `/up` es el health check de Laravel/framework usado por Render/Docker; `/health` es un endpoint adicional que consulta DB, storage y estado mail y puede responder 503.
- Antes de release, revisar `git status`, branch, commit base, diff, migrations y `render.yaml`. No incluir cambios sin revisar.
- Verificar en build que el servicio usa el SHA aprobado y captura el SHA desplegado desde metadatos de release/log de build. Reportar SHA completo y resultado healthcheck; no imprimir variables.
- Preflight autorizado: confirmar backup restaurable por procedimiento independiente, ledger/DB identity, disponibilidad Stripe vigente, gates de negocios, rutas health y cron/servicios dependientes.
- Orden seguro: schema aditivo primero; ejecutar bootstrap/concesiones aprobados desde el mismo artefacto mientras el tráfico sigue en versión previa si la plataforma lo permite; verificar auditoría; después mover tráfico. Si eso no es posible, aprobar ventana de mantenimiento y comunicar bloqueo esperado; no desplegar en silencio con rutas bloqueadas.
- Post-deploy: comprobar SHA, `/up`, `/health`, ruta de capacidades/autorizaciones, un caso permitido y denegaciones de prueba controlada; revisar logs redactados e integridad de ledger. No generar pago real.
- Recovery: si health falla antes del tráfico, abortar activación. Si falla tras tráfico, revertir el release de aplicación solo si es compatible con esquema aditivo, conservar migración y datos, y mantener switches/Stripe sin modificación. No hacer rollback destructivo de migración forward-only. Restaurar DB solo con plan y autorización separados.

Este procedimiento no se ejecutó ni se configuró Render. Existe un riesgo de ventana de autorización si se activa el middleware persistido antes de conceder permisos; el mecanismo de importación auditada/ejecución pre-tráfico debe verificarse en un ensayo de despliegue antes del GO productivo.

## Pruebas, alcance y credenciales

El perfil `phpunit.a1-prepared.xml` incluye 196 pruebas. Baseline 3C.1: 1,414 assertions. Tras añadir la comprobación separada de capabilities en F.1A, el runner protegido pasó **196 pruebas/1,422 assertions**; verificó identidad, ledger, esquema y filas. `scripts/testing/run-a1-prepared-tests.sh` carga `.env.integration` y fuerza PostgreSQL A1. No se trasladó toda la suite general Laravel; las pruebas que declaran `sqlite` en perfiles generales todavía requieren inventario y adaptación progresiva a PostgreSQL. No se afirma equivalencia total.

No se leyó `.env` ni se imprimieron credenciales. El contexto de sesión incluyó previamente un valor con formato Stripe webhook secret; se debe tratar como expuesto y rotar el secreto de firma del endpoint/modo correspondiente desde el proveedor y actualizar solo su variable de ámbito correspondiente en una operación autorizada. No inferir si era TEST o LIVE por el valor. No rotar automáticamente. Para PostgreSQL, rotar credenciales coordinando API y cron. Stripe: rotar cada modo y webhook por separado. AWS, DocuSign y Pusher: revisar/renovar claves si se confirma exposición y actualizar consumidores coordinadamente. **No rotar `APP_KEY` como secreto ordinario:** puede invalidar datos cifrados, sesiones/cookies y payloads; primero identificar cifrados persistentes y compatibilidad Laravel previous keys, plan de re-encriptado/restauración y prueba. Ninguna rotación se ejecutó.

## Límites y decisión

- Archivos de consulta: solo backend; Vue y Flutter no se modificaron.
- Git: rama `main`, HEAD `9a26ed7` (`22dic3`). Git Apple devolvió exit 69 por licencia Xcode; Git Homebrew funcionó. El árbol local muestra cuatro archivos modificados: capabilities, prueba de capabilities y dos documentos. `git diff --check` pasó. No se hizo commit ni push; los cambios previos locales continúan tal como estaban antes de esta fase.
- Producción/Render/PostgreSQL productivo: no accedidos.
- **GO para 5C.5.2D.3F.1:** preparar ensayo y transición controlada. Antes de ejecutar: aprobación de inventario de administradores/permisos, procedimiento de concesiones pre-tráfico, backup productivo y ventana/orden de migración.
- **NO-GO para despliegue o transición productiva ahora:** no existe evidencia de inventario productivo ni ensayo de Render, y las variables Legacy no se retiraron.
