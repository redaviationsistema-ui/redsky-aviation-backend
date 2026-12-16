# Fase 8B.2.2.2 — Migraciones de producción Empty Legs

Fecha: 15 de diciembre de 2026. **Migraciones no ejecutadas. No se estableció conexión a producción.** La autorización del usuario es explícita pero condicionada: ejecutar solo siete migraciones tras demostrar destino, respaldo recuperable, prevalidaciones y conservación de datos. Estas condiciones aún no están demostradas, por lo que la ejecución se detiene aquí.

## Resumen y decisión

- El usuario reporta que las cuatro migraciones base (9-dic) están `Ran` y solicita ejecutar exclusivamente las siete siguientes. Ese estado no se volvió a consultar.
- El commit local es `cf2f4bae01b05069bb93f25f437a62c86342006b`; `main` y la referencia local `origin/main` apuntan a él. No hubo consulta GitHub, no se hizo commit/push, y no se modificó Vue/Flutter.
- La revisión directa de `up()`/`down()` confirma operaciones aditivas y creación de tablas, más reemplazo de CHECK/UNIQUE en migraciones financieras y de estado Charter. No hay `DELETE`, `TRUNCATE`, `DROP TABLE`, `DROP COLUMN` ni `DROP DATABASE` en los `up()` de estas siete. Hay `DROP CONSTRAINT IF EXISTS` intencionales para reemplazar restricciones; no eliminan filas pero cambian enforcement y requieren validar datos/definiciones previas. Dos métodos `down()` sí eliminan tablas (outbox/deliveries y operaciones); otros cinco lanzan excepción forward-only. **No ejecutar ningún rollback.**
- Sin evidencia de respaldo reciente, recuperable y con restore probado; no se confirmó DB/host/usuario/versión ni caché/configuración Laravel; no se obtuvieron conteos ni prevalidaciones. No existe conexión de producción autorizada/configurada en una vía segura disponible; no se utilizó el `.env`.
- No se ejecutó `php artisan migrate:status`, `php artisan migrate --pretend`, migrate, SQL, fixture ni Artisan contra producción. `--pretend` no sustituye conexión/destino/backup, y su bootstrap podría apuntar a producción.
- Resultado: **NO-GO para migrar ahora**. La autorización condicional permanece vigente únicamente después de completar las precondiciones. No se solicita autorización para migrar de nuevo; se requiere evidencia/infraestructura segura para poder cumplir las condiciones y autorización separada antes de crear un respaldo si no existe uno verificado.

## Estado Git y despliegue conocido

| Dato | Estado |
|---|---|
| Rama/HEAD local | `main`, `cf2f4bae01b05069bb93f25f437a62c86342006b` |
| `origin/main` local | mismo SHA; referencia local, sin consulta remota en esta fase |
| Dashboard informado por el usuario | servicio `uber-aviones`, Production, Live, Docker, rama `main`, commit `cf2f4ba`, despliegue manual exitoso, Auto-Deploy OFF, Pre-Deploy vacío |
| Delta `5c1bf1f..cf2f4ba` | Solo 3 documentos, 221 inserciones; cero código/migraciones |
| Cambios de esta fase | Solo esta documentación y apéndice al reporte 8B.2.2; ambos sin staging |

Los detalles del Dashboard son información suministrada por el usuario; no se consultó Render Dashboard/logs. Las siete migraciones existen en el commit local/desplegado reportado y son anteriores a `cf2f4ba`.

## Inspección de los siete `up()`/`down()`

| Orden | Migración | `up()` revisado | Riesgo de datos y bloqueo | `down()` |
|---:|---|---|---|---|
| 1 | `2026_12_11_000001_add_empty_leg_payment_infrastructure` | Añade `paid_minor`, `refunded_minor`, `financial_status`, `balance_due_at` a `empty_leg_bookings`; crea `empty_leg_payment_attempts`, `empty_leg_refunds`, `empty_leg_financial_exceptions`, `empty_leg_payment_reconciliations`; checks, FKs e índices únicos/parciales de idempotencia/Stripe. | Nuevas tablas normalmente vacías, pero posible aplicación parcial exige comparar catálogo y filas antes; validar objetos existentes, duplicados e importes/estados si ya hay datos. Índices/constraints toman locks; medir tamaño/ventana. | Lanza excepción forward-only para preservar historial financiero. |
| 2 | `2026_12_11_000002_add_empty_leg_refund_retry_state` | Añade `retry_count` con default 0 y `next_retry_at` nullable/index a refunds. | Aditiva; comprobar si tabla/columnas/índice existen por ejecución parcial. Puede tomar lock breve según estado/versión. | Lanza excepción forward-only. |
| 3 | `2026_12_11_000003_add_empty_leg_financial_controls` | Añade idempotencia/actor/motivo a refunds, resolución a excepciones, crea `empty_leg_financial_audits`, reemplaza CHECK de refund y elimina la UNIQUE anterior `(payment_attempt_id, reason)` para cambiar semántica. | **No borra filas** en `up()`, pero `DROP CONSTRAINT` cambia enforcement. Nuevo CHECK falla si existen status/reason/moneda/montos incompatibles. Unique nullable y creación de auditoría requieren inspección de esquema parcial. Locks/validación de CHECK pueden afectar escritura. | Lanza excepción forward-only para preservar auditoría. |
| 4 | `2026_12_11_000004_create_charter_payment_exceptions` | Crea `charter_payment_exceptions`; FK `RESTRICT` a `reservations` y `flight_requests`; `stripe_payment_intent_id` UNIQUE. | DDL nuevo pero tabla posiblemente creada en aplicación parcial; comparar FKs/unique y asegurar que no haya historia que sería ocultada por migración marcada pending. Cambia retención futura de filas Charter por `RESTRICT`; no modifica reservas existentes en `up()`. | Lanza excepción forward-only. |
| 5 | `2026_12_11_000005_add_charter_payment_review_statuses` | Quita/recrea CHECKs `reservations_status_check`, `flight_requests_status_check`, `flight_requests_workflow_status_check` para incluir `payment_review_required`. | **Impacto directo Charter.** Los CHECK nuevos fallan si cualquier valor existente no está en sus listas; comprobación/DDL valida tablas y puede tomar locks. Hay que comparar valores agregados reales antes de aplicar. No actualiza ni borra registros. | Lanza excepción forward-only. |
| 6 | `2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries` | Crea `empty_leg_event_outbox` y `empty_leg_notification_deliveries`, con claves idempotentes e índices. | No envía notificaciones por sí sola. Comprobar tablas parciales, objetos únicos e inventario previo. No habilitar workers/flags. | **`down()` elimina ambas tablas e historial**; no usar. |
| 7 | `2026_12_12_000002_create_empty_leg_operational_records` | Crea `empty_leg_operational_completions` y `empty_leg_reschedule_proposals`, con UUID/índices únicos. | Confirmar ausencia de aplicación parcial y objetos previos; no se espera afectar Charter, pero el servicio operativo consume agenda/reservas existentes. | **`down()` elimina ambas tablas e historial**; no usar. |

No se detectó eliminación de registros en `up()`. La excepción es el cambio de enforcement de constraints descrito; no implica borrar filas y no debe confundirse con una operación inocua sin validar los estados/filas existentes. No se modificó ningún archivo de migración histórica.

## Resultado real por verificación

| Control previo/posterior | Resultado actual |
|---|---|
| Identidad DB: host, puerto, DB, rol, versión, `APP_ENV`, config cache y conexiones secundarias | **No verificada**; no se usó `.env` ni conexión productiva |
| Cuatro migraciones iniciales `Ran` | Reporte del usuario; no reconsultado |
| Siete autorizadas pendientes | Reporte/instrucción del usuario; **no se ejecutó `migrate:status`** |
| Respaldo reciente y restaurable | **Sin evidencia proporcionada**; no puede considerarse verificado |
| Prevalidación de dependencias, tablas/columnas, índices, constraints, duplicados y huérfanos | No ejecutada; requiere SQL read-only con destino confirmado |
| Estados Charter contra nuevos CHECKs | No consultados; bloqueo P0 |
| Triggers y agenda compartida Charter | No consultados; bloqueo P0 |
| Conteos antes/después y conservación de filas | No disponibles; cero migraciones ejecutadas, por lo que no hay conteos posteriores |
| Índices/FKs/checks/triggers después | No aplicable; no se ejecutaron cambios |
| `/up`, `/health` después de esta petición | No repetidos; el 8B.2.2 anterior registró 200/200 antes de esta fase |
| Flags de bookings/payments/notifications/push/email | No consultados en Render; defaults fuente no son estado efectivo |
| GET API autenticados | No realizados; faltan cuentas/sesiones de prueba autorizadas |
| Logs SQLSTATE/500 y scheduler/workers | No proporcionados/accesibles desde esta sesión |
| Operaciones destructivas/financieras/de notificación | **Cero** |

## Precondiciones necesarias antes de considerar ejecución

1. Aportar desde Render Dashboard evidencia del recurso PostgreSQL conectado al servicio `uber-aviones`, fecha/resultado del backup más reciente y política de retención. El reporte 8B.2.2 no tiene evidencia de backup.
2. Confirmar que ese backup es recuperable: evidencia de restore/validación en instancia independiente y procedimiento de recuperación. No restaurar ni sobrescribir producción.
3. Como la disponibilidad/verificación de backup no está demostrada, **solicitar autorización separada para crear un respaldo administrado** si no existe uno que cumpla. En esta sesión no se puede crear desde Render y no se ha intentado.
4. Preparar un mecanismo de conexión/ejecución aprobado sin reutilizar el `.env` habitual ni copiar credenciales al chat: perfil read-only separado para prevalidación; ejecución posterior de las migraciones requiere canal operativo autorizado con rol migrator y destino inequívoco.
5. Antes de cualquier Artisan/SQL, comprobar host/puerto/base/rol/versión y `APP_ENV=production` por canal seguro, confirmar configuración/cache/conexiones secundarias, y parar si el destino no coincide exactamente con la base asociada al servicio.
6. En transacción de solo lectura, confirmar cuatro migraciones base y que únicamente las siete aprobadas están pendientes dentro del conjunto Empty Legs; inspeccionar todo el backlog para asegurar que el comando no ejecutaría migraciones adicionales.
7. Inventariar relaciones reales y estado parcial. Los objetos incluyen tablas preexistentes con datos y nuevas tablas que podrían haber sido creadas aunque falte el registro de migración. Una migración `create` con tabla ya existente se detendrá; no borrar ni renombrar para hacerla pasar.
8. Validar UNIQUE/duplicados, nulos incompatibles, FKs, checks de reservas/solicitudes, estados agregados, índices válidos, funciones/triggers y conflictos de agenda compartida. Obtener conteos agregados de clientes/proveedores/aeronaves/vuelos/contratos/pagos/reservas sin exportar PII.
9. Revisar ventana de mantenimiento, locks esperados y actividad concurrente. La migración Charter reemplaza checks; no ejecutarla en periodo activo sin plan de lock/rollback forward-only. Todas las migraciones se consideran forward-only; no planear rollback.
10. Confirmar en Render los flags permanecen deshabilitados y sin worker/scheduler enviando o procesando eventos durante la ventana. No cambiar flags en esta fase.

Las consultas read-only de inventario, columnas, constraints, índices, triggers, flags/datos agregados están preparadas en `docs/empty_legs_8b22_production_schema_verification.md`. Esa lista no constituye prueba ejecutada ni reemplaza el backup ni aprobación de riesgo de locks. Conteos previos deben guardarse como agregados con hora UTC y repetirse tras la ejecución, distinguiendo cambios concurrentes legítimos.

## Ejecución y comandos

Comandos efectivamente ejecutados en esta fase: consultas locales de Git, lectura de documentación y `up()`/`down()`, `rg` estático. No se ejecutó PHPUnit, Composer, Artisan, `psql`, SQL, backup, migración, health request, login, pago, refund, seed o notificación.

No hay salida real de `migrate:status`, `migrate --pretend`, migraciones, batch asignado ni tablas productivas observadas. No se debe usar ahora `php artisan migrate --pretend`, pues el proyecto `.env` habitual apunta a producción y no está confirmada la conexión; el modo pretend puede conectar y ejecutar hooks/consultas aunque no aplique DDL. Tampoco se ejecutó un `migrate --path` parcial.

Cuando todas las precondiciones estén demostradas, planear una sola ejecución secuencial con lista cerrada de los siete paths, validar que la versión Laravel acepte múltiples `--path`, y usar un bloqueo de migración compartido si es compatible. Antes de ejecutar, verificar que la selección no carga otras pendientes. No copiar la cadena de conexión en shell history, argumento o informe. Ante primer error: parar, preservar el estado, inspeccionar qué migraciones quedaron `Ran`, no rollback ni continuar sin revisión.

## Estado final y dictámenes

- Siete migraciones ejecutadas: **0 de 7** en esta fase; sin batch nuevo.
- Datos productivos conservados por esta sesión: no se abrió la base ni se modificaron registros/esquema.
- Operaciones destructivas: **cero**. Transacciones financieras, cobros, reembolsos, notificaciones externas: **cero**.
- Estado final del esquema productivo: **no verificado**; no declarar `GO`.
- Consolidación Vue/Flutter para producción: **NO-GO** hasta verificar contrato API, esquema/flags y rutas autenticadas de lectura con sesiones autorizadas. No se cambió frontend.
- Activación de Empty Legs/pagos: **NO-GO**; flags efectivos sin confirmar y migraciones no verificadas.
- Continuación recomendada: recibir evidencia del respaldo/restore y preparar el perfil read-only separado; si no existe backup recuperable, obtener autorización específica para generarlo. Después ejecutar solo las prevalidaciones de lectura. La autorización condicionada para las siete migraciones no se ejercita mientras falte cualquiera de esos controles.

## Solicitud de revisión antes de producción

Para continuar hace falta evidencia sanitizada del backup (fecha, estado y prueba de restauración; sin URL/credenciales) y autorización separada si se necesita crear otro respaldo. También se requiere un canal local/operativo seguro para aportar el perfil de solo lectura y, solo después de aprobar la prevalidación, ejecutar los siete paths autorizados en la DB exacta. No enviar secretos en chat. La fase se detiene aquí.
