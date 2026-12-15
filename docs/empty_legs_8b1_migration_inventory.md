# Empty Legs 8B.1 — inventario y riesgo de migraciones

Fecha de revisión: 15 de diciembre de 2026. Auditoría local estática; simulación con PostgreSQL 18.3 (Homebrew) en `127.0.0.1`, base nueva `empty_legs_8b1_migration`. La base se comprobó inexistente y vacía antes de crearla. Se aplicó el conjunto completo de migraciones Laravel en orden; no se consultó Render ni se modificó una base histórica.

## Inventario

| Orden / migración | Cambios de `up()` | Clase | Riesgo de producción y condiciones |
|---|---|---|---|
| `2026_12_09_000001_create_empty_legs_table` | Crea `empty_legs`; FKs a `providers`, `aircraft`, `airports` con `RESTRICT`; índices por aeronave/fecha, proveedor y ruta. | A | DDL nuevo. La FK exige proveedor, aeronave y aeropuertos existentes y consistentes. Validar conexiones, índices y tiempo de creación. `down()` elimina la tabla; nunca usar rollback en producción. |
| `2026_12_09_000002_create_empty_leg_publications_table` | Crea `empty_leg_publications`; FK única por `empty_leg_id`, cascada desde Empty Leg; precio en unidades menores, moneda, cupo, anticipo default 50%, límite de reservación y estados. | A/C | Tabla nueva; unicidad es inocua al crear vacía, pero una instalación parcial debe verificarse antes de reparar. `down()` elimina tabla. |
| `2026_12_09_000003_create_empty_leg_bookings` | Crea `empty_leg_bookings` y `empty_leg_passengers`; FKs restrictivas a publicación/cliente, cascada pasajeros-reserva; índices y checks de cantidades/posiciones/valores en PostgreSQL. | A/C | Tablas nuevas. Checks deben contrastarse con todos los datos si ya hubo aplicación parcial. Los FKs `RESTRICT` preservan historial y pueden impedir borrados de usuarios/publicaciones. `down()` elimina tablas. |
| `2026_12_09_000004_protect_empty_leg_aircraft_windows` | Añade `aircraft_availability_blocks.empty_leg_id` nullable, FK `RESTRICT` y `UNIQUE`; instala función PL/pgSQL y triggers en `aircraft_availability_blocks` y `aircraft_availability`. | B/C/D | Columna nullable deja filas actuales en NULL; UNIQUE permite múltiples NULL en PostgreSQL. El trigger serializa por aeronave y rechaza ventanas Empty Leg en conflicto con bloqueos charter/legacy y viceversa. Inspeccionar filas/solapamientos y validar locks en datos reales. `down()` remueve trigger/función/FK/índice; rollback no recomendado. |
| `2026_12_11_000001_add_empty_leg_payment_infrastructure` | Añade a bookings `paid_minor`, `refunded_minor`, `financial_status`, `balance_due_at` e índice; crea intentos, reembolsos, excepciones y conciliaciones; checks y unicidad/idempotencia parcial para intentos activos. | B/C | Si se ejecuta sobre tablas existentes, defaults y checks deben ser compatibles con cada fila; unicidades Stripe/idempotencia deben prevalidarse. La migración supone que tablas core 8D existen. `down()` elimina infraestructura financiera/historial y no debe usarse. |
| `2026_12_11_000002_add_empty_leg_refund_retry_state` | Añade `retry_count` default 0 y `next_retry_at` nullable/index a reembolsos. | B | Aditiva; tabla/índice pueden tomar lock breve/medio según volumen/versión. Sin pérdida en `up()`. El `down()` elimina ambos campos; no usar rollback. |
| `2026_12_11_000003_add_empty_leg_financial_controls` | Añade campos idempotencia, actor y motivo de reembolsos; campos de resolución a excepciones; crea auditoría financiera; reemplaza check de reembolso y quita la antigua unicidad `(payment_attempt_id, reason)`. | B/C/D | No borra filas, pero cambia semántica de unicidad y estados/reasons permitidos. La sustitución de check escanea filas y puede fallar por valores incompatibles; lock de tabla posible. Requiere medir volumen y validar excepciones. `down()` es forward-only. |
| `2026_12_11_000004_create_charter_payment_exceptions` | Crea `charter_payment_exceptions`, con FK `RESTRICT` a `reservations`/`flight_requests`, PaymentIntent Stripe `UNIQUE`, montos, estado y datos de auditoría. | A/C | Tabla nueva compartida con Charter. No cambia reservas existentes en `up()`, pero futuras excepciones retienen reservas/solicitudes frente a borrados. Validar unicidad si la tabla existiese por aplicación parcial. `down()` lanza excepción para preservar historia. |
| `2026_12_11_000005_add_charter_payment_review_statuses` | En PostgreSQL reemplaza checks de `reservations.status`, `flight_requests.status` y `flight_requests.workflow_status`, añadiendo `payment_review_required` y manteniendo listas enumeradas previas. | D/C | Cambio directo a Charter. Cada check se revalida sobre la tabla y puede tomar locks/bloquear si hay valores legados fuera de la lista. Confirmar valores exactos de producción y ventana de despliegue antes de aplicar. `down()` es forward-only. |
| `2026_12_12_000001_create_empty_leg_event_outbox_and_deliveries` | Crea outbox y entregas de notificaciones; claves idempotentes únicas e índices por estado/fecha/agregado. | A/C | Tablas nuevas; uniqueness debe comprobarse en una instalación parcial. No genera envíos por sí sola. `down()` elimina eventos y entregas; no revertir. |
| `2026_12_12_000002_create_empty_leg_operational_records` | Crea finalizaciones y propuestas de reprogramación, con unicidad por Empty Leg/UUID e índices. Las relaciones a actores/reservas se guardan como IDs sin FK en esta migración. | A/C | Tablas nuevas. Sin FK se conserva independencia histórica, pero permite referencias huérfanas; validar IDs en servicios y consultas. `down()` elimina historial. |

Clases: **A** creación de tablas; **B** modificación aditiva; **C** índice/restricción que exige prevalidar datos o estado parcial; **D** cambio especial de esquema/trigger. No se encontró `dropColumn`, `dropTable`, `renameColumn`, `renameTable` ni conversión de tipo en los `up()` Empty Legs revisados. Sí hay reemplazo de CHECK y eliminación de una restricción UNIQUE en 8D.3; se clasifican como cambios especiales, aunque no borren filas.

## Migraciones previas reportadas pendientes fuera del módulo

Estas tres migraciones estaban en la lista pendiente de Render comunicada en la incidencia HTTP 500. No son parte de las once migraciones Empty Legs de arriba, pero requieren verificación aparte antes de cualquier despliegue: `2026_09_11_120000_enforce_canonical_reservation_and_contract_links` agrega UNIQUE en reservas/contratos y falla si hay duplicados; `2026_09_12_120000_preserve_client_commercial_history` cambia FKs a `RESTRICT`, agrega UNIQUE a `operations.flight_request_id`, bloquea duplicados y tiene rollback forward-only; `2026_09_14_143458_add_unique_indexes_to_access_payment_stripe_ids` crea índices parciales UNIQUE `CONCURRENTLY` para IDs Stripe y exige revisar duplicados y `pg_index.indisvalid` tras cualquier fallo. No se comprobaron filas reales. La migración de historial no borra datos, pero cambia la política de borrado; las migraciones UNIQUE pueden fallar por datos existentes.

## Orden y dependencias

Ejecutar secuencialmente por timestamp; no reordenar. Las tablas base de proveedores, aeronaves, aeropuertos, usuarios, disponibilidad, reservas y solicitudes deben existir primero. La migración 8D.4 modifica checks Charter y requiere una ventana coordinada. Después se instalan outbox y registros operativos. Las migraciones 8D.1–8D.3 requieren las tablas de reservación Empty Legs. En el esquema sintético todo el conjunto terminó correctamente en PG 18.3; esto prueba compatibilidad de DDL con esa versión, no con versión/configuración de Render ni con los datos reales.

## Verificaciones obligatorias antes de producción

Primero identificar versión/host/base/rol mediante conexión autorizada y en modo de solo lectura; detenerse si no coincide el servicio previsto. Tras backup verificado, correr consultas equivalentes (ajustar nombres de esquema solo después de inspeccionar `pg_constraint`):

```sql
-- Ver valores Charter fuera de las listas que 8D.5 conservará.
SELECT status, count(*) FROM reservations GROUP BY status ORDER BY status;
SELECT status, count(*) FROM flight_requests GROUP BY status ORDER BY status;
SELECT workflow_status, count(*) FROM flight_requests GROUP BY workflow_status ORDER BY workflow_status;

-- Comprobar existencia y forma de tablas que el despliegue considera ya aplicadas.
SELECT to_regclass('public.empty_legs'), to_regclass('public.empty_leg_publications'),
       to_regclass('public.empty_leg_bookings'), to_regclass('public.aircraft_availability_blocks');

-- Comprobar si una aplicación parcial dejó duplicados para los índices nuevos.
SELECT stripe_payment_intent_id, count(*) FROM access_payments
 WHERE stripe_payment_intent_id IS NOT NULL GROUP BY stripe_payment_intent_id HAVING count(*) > 1;
SELECT stripe_payment_intent_id, count(*) FROM charter_payment_exceptions
 GROUP BY stripe_payment_intent_id HAVING count(*) > 1;

-- Revisar las filas de disponibilidad y los solapamientos Empty Legs/Charter.
SELECT b.aircraft_id, b.start_datetime, b.end_datetime, b.status, b.empty_leg_id
FROM aircraft_availability_blocks b ORDER BY b.aircraft_id, b.start_datetime;
```

La consulta de `access_payments` corresponde a la migración histórica 2026-09-14 reportada pendiente anteriormente, no a las tablas Empty Legs nuevas. No asumir que los queries son suficientes: comparar `pg_constraint`, índices, tipos/NULL y filas reales con `up()` completo. Prevalidar importes/moneda/estado para checks financieros y relaciones de cada booking antes de intentar corregir datos. No actualizar automáticamente estados ni eliminar filas.

## Resultado de simulación

En DB nueva sin tablas previas: `php artisan migrate --force --no-interaction` acabó con exit 0 y aplicó todas las migraciones, incluidas las 11 anteriores. PostgreSQL local informó `18.3 (Homebrew)`. Los triggers PL/pgSQL se crearon. Tras el endurecimiento del gateway financiero local se repitió el subset Empty Legs PostgreSQL/financiero/operativo: 30 pruebas y 417 aserciones, todas aprobadas. La concurrencia pasó por separado en `empty_legs_8b1_concurrency` (12 pruebas/201 aserciones). La migración no prueba datos/locks de Render y las DB sintéticas deben conservarse como evidencia local, no usarse para producción.
