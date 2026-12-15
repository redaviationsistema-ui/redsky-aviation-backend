# Fase 8B.2.0 — Verificación remota de solo lectura

Consulta ejecutada el 15-dic-2026, entre 17:13 y 17:15 America/Mexico_City (UTC−06:00). Alcance: ramas de GitHub por `git ls-remote`, metadatos públicos del commit y GET únicos a health/rutas protegidas. No hubo conexión a PostgreSQL, acceso al Dashboard/API privada de Render, comandos Artisan, migraciones, transacciones, staging, commit, push, fetch, cambio de referencias, reinicio ni deploy.

## Resumen ejecutivo

- Las ramas remotas `main` de los tres repositorios coinciden con los respectivos HEAD locales en el momento de la consulta. La rama Laravel de GitHub sí contiene `5c1bf1fb955a7aad5a2d80573276e5311abb72eb`.
- La API pública de GitHub informó para ese commit mensaje `15-dic`, autor/committer fechados `2026-12-15T22:53:56Z` y `verification.verified=false`. La consulta inicial al nombre local del repo recibió 301; GitHub redirigió al ID de repo 1220975420. La consulta GET final al objeto retornó 200. No se usaron ni imprimieron credenciales.
- Render Dashboard/Management API no estaba disponible: no hay CLI Render ni conector Render conectado en esta sesión. Por eso no se pudo confirmar ID/nombre de servicio, repo/rama configurados, auto-deploy efectivo, commit desplegado, historial, build/pre-deploy/start efectivos, logs, variables, scheduler/workers ni base asociada.
- El servicio público contestó `/up` 200 y `/health` 200. El JSON de salud reportó ambiente `production`, checks database/storage/mail listos. Estos GET no validan esquema de Empty Legs, migraciones, pagos ni ejecución de tareas. `/health` además respondió con `Set-Cookie` de sesión/CSRF; los valores se descartaron y no se documentan. No se hizo ninguna solicitud con credenciales.
- GET sin autenticación a `/api/v1/operator/empty-legs`, `/api/v1/admin/empty-legs` y `/api/v1/client/empty-legs` devolvió 401 `Unauthenticated.`; esto confirma protección/ruteo compatible a nivel HTTP, no la lógica autenticada.
- Flags efectivos no confirmados. El código versionado define defaults `false` para bookings, payments, notifications, push y email; eso no confirma variables productivas. No se identificó flag de catálogo público en `config/empty_legs.php`. No se cambió ningún flag.
- Dictamen: **GitHub remoto: confirmado en `5c1bf1f` para backend y en los hashes esperados de Vue/Flutter. Render/despliegue/migraciones/flags: NO CONFIRMADOS. No-go para cualquier push, migración, activación o despliegue hasta completar revisión del Dashboard/logs bajo autorización.**

## Git local y ramas remotas

Remotos efectivos leídos de la configuración local (URLs sin credenciales):

| Proyecto | `origin` local | `main` remoto (ls-remote) | HEAD local | `origin/main` local | Resultado |
|---|---|---|---|---|---|
| Laravel | `https://github.com/redaviationsistema-ui/uber-aviones.git` (GitHub API redirigió al repo ID 1220975420) | `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` | `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` | `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` | coincide |
| Vue | `https://github.com/redaviationsistema-ui/UBER-AVIONES-WEB-VUE.git` | `68d7e34bbde69ead43144d5bc1ff9e1b5e82b9fb` | `68d7e34bbde69ead43144d5bc1ff9e1b5e82b9fb` | `68d7e34bbde69ead43144d5bc1ff9e1b5e82b9fb` | coincide |
| Flutter | `https://github.com/redaviationsistema-ui/2Movilskyg.git` | `f991dcb12bfc7209bcb9b1888b8fc1d9abfadd81` | `f991dcb12bfc7209bcb9b1888b8fc1d9abfadd81` | `f991dcb12bfc7209bcb9b1888b8fc1d9abfadd81` | coincide |

Se consultó cada rama con `git ls-remote --heads origin main`; no se hizo fetch/pull ni se actualizaron referencias. HEAD/estado completos quedaron observados localmente al inicio y conservan los cambios descritos en los manifiestos 8B.1.2. Backend tiene el informe 8B.1.2 nuevo y la nota local modificada 8B.1.1; Vue y Flutter mantienen sus fuentes/docs/capturas pendientes más los manifiestos 8B.1.2 nuevos. No hay staged nuevos ni archivos eliminados por este trabajo. Los detalles y paths exactos permanecen en los manifiestos vinculados al final.

### Metadatos GitHub de `5c1bf1f`

| Campo | Evidencia de API GitHub pública |
|---|---|
| SHA | `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` |
| Mensaje | `15-dic` |
| Fecha author/committer UTC | `2026-12-15T22:53:56Z` |
| Firma | `verified=false` |
| Presencia en `main` | Sí, porque `ls-remote` devolvió ese SHA para `refs/heads/main` |

El autor y committer Git configurados se documentaron en 8B.1.2; no se atribuye el push a una persona por esos metadatos. El hash remoto confirma el objeto en la rama durante la consulta, no cuál commit sirve Render.

## Render y cronología del despliegue

| Dato requerido | Estado | Evidencia/limitación |
|---|---|---|
| Servicio por `uber-aviones.onrender.com` (nombre e ID) | No confirmado | Sin sesión/conector/CLI de administración Render; el host público no expone ID ni proyecto. |
| Repo conectado y rama efectiva | No confirmado | El `render.yaml` local define auto-deploy por commit, pero no prueba la configuración efectiva del servicio. |
| Auto-deploy activo/inactivo | No confirmado | `render.yaml` versionado dice `autoDeployTrigger: commit`; Dashboard no consultado. |
| Historial alrededor del 15-dic 16:54 -06:00 | No accesible | No se obtuvieron eventos de deploy. El reflog local reportó `update by push` a esa hora; no es evidencia de Render. |
| Deploy disparado por `5c1bf1f` | No confirmado | El commit está en GitHub `main`, pero el vínculo de servicio/deploy y eventos son privados. |
| Estado/resultado, build, pre-deploy, start, health-check Render | No confirmado | Health público actual da respuesta, no reemplaza historial del deploy ni el estado del rollout. |
| Commit actualmente activo | No confirmado | Los endpoints no exponen SHA/versión desplegada. |
| Deploy posterior o servicio previo activo | No confirmado | Requiere historial/logs del Dashboard. |

No se usó API de administración porque requeriría una sesión/token que no está disponible; no se solicitaron credenciales por chat. `command -v render` y `command -v gh` no localizaron esas CLIs. La consulta de GitHub se hizo con Git de solo lectura y una petición GET pública. El hostname operativo confirmó que el endpoint está atendiendo, pero no identifica instancia, despliegue o commit.

## Health checks y rutas HTTP

Solicitudes únicas `GET`, sin Authorization/Cookies proporcionados, entre 17:13:32 y 17:13:33 local, timeout 20 s:

| URL path | Código | Respuesta sanitizada |
|---|---:|---|
| `/up` | 200 | Página HTML Laravel: “Application up”; respuesta servida en ~163 ms. |
| `/health` | 200 | JSON: `status=ok`, `app=UberAviones`, `environment=production`; `database.ready=true`, `storage.ready=true`, `mail.ready=true`, `mailer=smtp`. Se excluyeron encabezados `Set-Cookie` y valores de sesión del informe. |
| `/api/v1/operator/empty-legs` | 401 | `{"success":false,"message":"Unauthenticated."}` |
| `/api/v1/admin/empty-legs` | 401 | `{"success":false,"message":"Unauthenticated."}` |
| `/api/v1/client/empty-legs` | 401 | `{"success":false,"message":"Unauthenticated."}` |

El 401 no demuestra el resultado con identidad/rol válidos. El health JSON indica que el check público de aplicación observó database/storage/mail listos en ese momento; no se hizo conexión SQL directa ni se verificaron versión de PostgreSQL, tablas, constraints o esquema Empty Legs. No se consultó `/health` repetidamente ni se usaron métodos que escriban datos de negocio.

## Comandos de despliegue, migraciones y esquema

La consulta de Render Dashboard/logs no estuvo disponible, por lo que el resultado efectivo del último deploy y la ejecución de migraciones quedan **indeterminados**. Revisión estática local ya documentada: el `Dockerfile` hace `COPY . .`, `composer install --no-dev` y copia `docker/start-apache.sh`; ese script configura Apache y arranca el proceso. `render.yaml` local configura Docker/health `/up`; no contiene `preDeployCommand` ni un `artisan migrate`. Esto solo describe archivos versionados, no sobrescrituras de servicio.

Commit `5c1bf1f` no contiene paths de migraciones. No se obtuvo el log de build, pre-deploy, start ni runtime para determinar si otra configuración/commit ejecutó comandos de esquema. No se ejecutó `migrate:status` ni ningún Artisan contra producción. El estado de las 11 migraciones del inventario 8B.1 no se deduce del health check ni del commit. La lista incluye creación de tablas Empty Legs/booking/outbox/operación, modificaciones financieras, checks Charter, índices y triggers sobre ventanas compartidas; requiere revisión del historial de migraciones y prequeries autorizadas antes de aplicar.

## Flags y rutas/servicios de Empty Legs

No se consultaron ni exportaron variables Render. Los únicos nombres revisados estáticamente en `config/empty_legs.php` son:

| Flag | Default en código | Valor efectivo Render |
|---|---|---|
| `EMPTY_LEG_BOOKINGS_ENABLED` | `false` | No confirmado |
| `EMPTY_LEG_PAYMENTS_ENABLED` | `false` | No confirmado |
| `EMPTY_LEG_NOTIFICATIONS_ENABLED` | `false` | No confirmado |
| `EMPTY_LEG_PUSH_ENABLED` | `false` | No confirmado |
| `EMPTY_LEG_EMAIL_ENABLED` | `false` | No confirmado |

`config/empty_legs.php` no define un flag separado para exposición del catálogo público. Los GET indicados se frenaron en middleware de autenticación; no se hicieron pruebas con cuentas reales. Hasta consultar valores redactados/flags en Dashboard, tratar los estados productivos como desconocidos, incluso cuando el default de fuente sea `false`.

Las protecciones locales del gateway de archivo, preparadores de fixtures y middleware trace están revisadas estáticamente en el informe 8B.1.2. Algunas clases en `app/` entran al Docker context por `COPY . .`; sus guards exigen `APP_ENV=testing`, loopback y base/puerto/rol allowlistados, además de flags según herramienta. El artefacto/deploy activo no se verificó y no se intentó ejecutar o activar ninguna herramienta. Recomendación previa permanece: excluir explícitamente estas herramientas del artefacto productivo y verificar el resultado antes de un próximo deploy.

## Scheduler, workers y notificaciones

El código local `routes/console.php` agenda expiración de apartados Empty Legs, retry de refunds, procesamiento de notificaciones y escaneo de recordatorios cada minuto, además de tareas Charter generales. `render.yaml` versionado solo declara un servicio web y no un cron/worker. La existencia de scheduler externo, worker, cola efectiva, cantidad de procesos/locks y ejecución de outbox en Render **no es verificable sin Dashboard/logs**. Ningún proceso o comando se inició y no se procesaron eventos ni se enviaron emails/push.

## PostgreSQL y respaldo

No hubo conexión directa ni consulta SQL, respaldo, exportación de datos ni restauración. El endpoint de salud reportó `database.ready=true` como check agregado. No hay metadatos verificables de PostgreSQL productivo (servicio asociado, versión, estado administrativo, plan o respaldos) en las respuestas públicas observadas. La inspección del Panel Render y prevalidaciones de esquema/datos quedan para una fase de DB separada y autorizada.

## Matriz consolidada

| Elemento | Estado | Fuente | Momento |
|---|---|---|---|
| HEAD Laravel | Confirmado: `5c1bf1f` | `git rev-parse HEAD` | inicio de sesión, 15-dic |
| `origin/main` local Laravel | Confirmado: `5c1bf1f` | ref local | inicio de sesión |
| `main` GitHub Laravel | Confirmado: `5c1bf1f` | `git ls-remote` | ~17:13 local |
| `main` GitHub Vue | Confirmado: `68d7e34` | `git ls-remote` | ~17:13 local |
| `main` GitHub Flutter | Confirmado: `f991dcb` | `git ls-remote` | ~17:13 local |
| Commit Render actual / último deploy | No confirmado | requiere Dashboard/management API | — |
| Estado efectivo de auto-deploy | No confirmado | blueprint local solamente dice commit-trigger | — |
| Deploy/migraciones ejecutadas | No confirmado | logs privados no accesibles; build local no migra | — |
| `/up`, `/health` | Confirmado 200 / 200 | GET público | 17:13:32–33 |
| 3 listados sin auth | Confirmado 401 / 401 / 401 | GET público | 17:13:32–33 |
| Flags Empty Legs efectivos | No confirmado | defaults de código únicamente | — |
| Scheduler/worker/queue efectivos | No confirmado | fuente local + servicios Render privados | — |
| Esquema y migraciones aplicadas | No confirmado | sin SQL ni historial de deploy | — |
| PostgreSQL version/backups | No accesible | requiere Dashboard; DB directo expresamente excluido | — |

## Acciones recomendadas y bloqueos

1. En Render Dashboard, revisar el servicio asociado al hostname: servicio/ID, repo y rama, auto-deploy, commit activo, historial de despliegues alrededor de 16:54 -06:00 y cualquier deploy posterior. Registrar estado/fecha sin modificar el servicio.
2. Revisar logs existentes de build, pre-deploy, inicio y runtime por `artisan migrate`, SQLSTATE, fallos HTTP 500, workers/scheduler/cache y fallos de health. Sanitizar antes de compartir.
3. Ver solo los nombres y estados booleanos requeridos de los cinco flags; no copiar/exportar variables completas. Confirmar `APP_ENV`, `APP_DEBUG`, gateway y cola sin exponer secretos.
4. Confirmar scheduler/cron, workers y proceso de outbox; no arrancar, reintentar ni enviar eventos durante esa consulta.
5. Registrar metadatos de PostgreSQL y respaldos disponibles en Dashboard sin abrir conexión SQL. La validación del esquema y prequeries del inventario requiere autorización y fase independiente.
6. No hacer nuevos pushes mientras el estado de auto-deploy y despliegue activo permanezca desconocido. No activar pagos/apartados/notificaciones ni ejecutar migraciones.

## Acciones no ejecutadas y conservación

No se accedió al Dashboard/API privada Render; no se consultó PostgreSQL; no se ejecutó Artisan, migración, backup, SQL, worker, scheduler, login o POST/PATCH/PUT/DELETE; no se cambió servicio, variable, referencia, archivo fuente, AAB ni configuración. No hubo pago, email o push. Todos los GET fueron diagnósticos y sin credenciales de usuario. `/health` emitió cookies de sesión/CSRF en su respuesta HTTP; se descartaron y no se reprodujeron en este archivo. No hay evidencia de alteración de datos de negocio; el posible almacenamiento técnico de sesión no puede verificarse desde fuera.

## Dictámenes GO/NO-GO

| Acción | Dictamen |
|---|---|
| Confirmar estado de ramas GitHub | **GO y confirmado**: tres ramas remotas coinciden con HEADs locales consultados. |
| Autorizar nueva consulta remota GitHub | **GO**, solo lectura. No hace falta repetir la misma consulta sin cambio de estado. |
| Confirmar estado de Render/commit desplegado | **NO CONFIRMADO** en esta sesión; falta acceso de solo lectura a Render Dashboard/management API. |
| Próximo push o consolidación | **NO-GO** hasta separar cambios, confirmar Render auto-deploy y acordar ventana/candidato. |
| Migraciones o consulta DB de producción | **NO-GO en esta fase**; fuera de alcance y sin esquema validado/respaldo. |
| Fase 8B.2 posterior | **GO solo para preparar un plan local**; no para modificar variables, activar funciones, respaldar o desplegar. |

Referencias: [reconciliación Git 8B.1.2](docs/empty_legs_8b12_git_reconciliation.md), [release candidate](docs/empty_legs_8b11_release_candidate.md), [readiness 8B.1](docs/empty_legs_8b1_release_readiness.md), [inventario de migraciones](docs/empty_legs_8b1_migration_inventory.md), [plan de despliegue](docs/empty_legs_8b1_deployment_plan.md), [manifiesto Vue](../../FRONTEND%20UBER-AVIONES-WEB-VUE/docs/empty_legs_8b12_commit_manifest.md), [manifiesto Flutter](../../2Movilskyg/docs/empty_legs_8b12_commit_manifest.md).
