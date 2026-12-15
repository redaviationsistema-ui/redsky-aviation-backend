# Empty Legs 8A.2 — validación local final

Fecha: 14 de diciembre de 2026. Ambiente local de pruebas. No se accedió a Render ni a producción.

## Resumen y decisión

- **Laravel general:** 468 pruebas, 2,987 aserciones, cero fallos, cero errores, 34 omitidas por motor/perfil.
- **Empty Legs/PostgreSQL:** 27 pruebas, 350 aserciones, aprobadas.
- **Concurrencia/PostgreSQL:** 12 pruebas, 201 aserciones, aprobadas.
- **Aislamiento:** 1 prueba, 4 aserciones, aprobada.
- Las 34 omitidas por el perfil SQLite se ejecutaron en los perfiles PostgreSQL correspondientes. La cobertura combinada es 508 pruebas, 3,542 aserciones, cero fallos/errores; el total combina perfiles y no equivale a una sola suite.
- **GO cierre PHPUnit y regresiones locales. NO-GO cierre E2E 8A.2:** no están ejecutados los nuevos recorridos móviles de TTL, decisiones de reprogramación ni finalización operativa.
- **NO-GO preparación de despliegue de esta fase:** faltan esos E2E y la validación visual autenticada de Vue.
- **NO-GO pagos reales:** no se usó Stripe Test/Live en esta corrida; Firebase/APNs tampoco se probaron.

## Estado inicial conservado

Antes de editar, los tres proyectos estaban en `main` y se conservaron sus cambios previos.

| Proyecto | HEAD al iniciar |
|---|---|
| Laravel | `28db840` |
| Vue | `68d7e34` |
| Flutter | `f991dcb` |

Laravel usa SQLite en memoria en `phpunit.xml`; el perfil Empty Legs usa `127.0.0.1:5432`, base local `empty_legs_8a1_profile`, rol `sky_legs_7a_local`; concurrencia usa socket `/tmp`, base `empty_legs_8a_concurrency`. `DB_URL` y `DATABASE_URL` se vaciaron al lanzar los perfiles PG. Las pruebas de negocio emplean transacciones. No se reutilizó ni se escribió en `empty_legs_8a_tests`, que conserva fixtures de 8A.1. No se creó ni modificó una base en esta fase.

No se ejecutaron migraciones. No se usaron `migrate:fresh`, `refresh`, `reset`, `db:wipe`, `DROP`, `TRUNCATE`, borrados de fixtures ni rollbacks. Las pruebas SQLite `RefreshDatabase` corrieron contra `:memory:`. Las bases persistentes locales anteriores se conservaron.

## 23 fallos iniciales: diagnóstico y corrección

Los fallos de archivos eran reproducibles porque las pruebas simulaban `s3` con `Storage::fake()` pero no suministraban las cuatro opciones ficticias requeridas por los guards. Se añadieron valores sin credenciales reales a las pruebas. Las validaciones de S3 de producción permanecen activas.

| Prueba inicial | Causa comprobada / resolución | Resultado final |
|---|---|---|
| `AeronaveDocumentoS3Test::test_provider_can_upload_aircraft_document_to_s3_and_persist_public_url` | Fixture fake incompleto: sin key/secret/bucket/region falsos. | Pasa |
| `AeronaveDocumentoS3Test::test_pending_provider_can_upload_aircraft_document_while_aircraft_remains_blocked` | Igual; no se relajó el estado de aeronave. | Pasa |
| `AeronaveDocumentoS3Test::test_replacing_an_approved_aircraft_document_resets_it_to_pending_on_the_same_record` | Igual. | Pasa |
| `AeronaveImagenS3Test::test_provider_can_upload_aircraft_image_to_s3_and_persist_public_url` | Igual. | Pasa |
| `AircraftHoldFlowTest::test_invoice_paid_converts_hold_into_booked_without_duplicate_block` | El fixture webhook omitía `payment_status=paid` y fijaba un monto arbitrario; el webhook lo ignoraba correctamente. El test ahora envía el monto derivado de la reserva y estado pagado. El webhook creó un solo bloque `booked` al repetirse. | Pasa |
| `AircraftRepositioningServiceTest::test_nearby_context_uses_dynamic_operational_model_for_repositioning_segments` | La expectativa comparaba `flight_hours` directas con horas facturables. La aserción ahora compara `operational_hours` con `billable_hours`, los campos definidos por el modelo dinámico. | Pasa |
| `ClientPhaseOneHardeningTest::test_cors_allows_explicit_origin_and_idempotency_header_only` | Laravel `HandleCors` se ejecutaba además de `CorsIntermediario` y podía responder al preflight antes del allowlist propio. Se deja una sola política; un preflight de origen no permitido devuelve 204 sin `Access-Control-Allow-Origin`, y la solicitud real queda 403. | Pasa |
| `CrewWorkflowHardeningTest::test_incident_does_not_replace_operational_state` | El escenario no tenía asignación confirmada vigente; se añadió al fixture, manteniendo el chequeo de propiedad. | Pasa |
| `CrewWorkflowHardeningTest::test_crew_can_upload_checklist_evidence_to_s3_without_creating_incident` | Además del fake S3 faltaban los pasos válidos del flujo. El test prepara asignación, checklist de preparación, llegada y transición a preflight; usa un elemento único del checklist. | Pasa |
| `CrewWorkflowHardeningTest::test_metrics_return_real_denominators_and_null_for_an_empty_period` | SQL de PostgreSQL (`FILTER`, `::int`, `EXTRACT`) se ejecutaba en SQLite. Se agregó agregación equivalente con `CASE` y `julianday` solo para SQLite. | Pasa |
| `FlightBriefEndpointTest::test_operation_without_crew_is_not_ready` | La sanitización para cliente eliminaba campos operativos booleanos seguros de `crew`. Se conserva `assigned/confirmed/status` en ese DTO. | Pasa |
| `FlightBriefEndpointTest::test_pending_crew_assignment_is_not_ready` | Igual. | Pasa |
| `FlightBriefEndpointTest::test_confirmed_crew_without_checklist_is_not_ready` | Igual. | Pasa |
| `FlightBriefEndpointTest::test_a_fresh_brief_reflects_crew_and_checklist_updates_for_the_same_flight` | Igual. | Pasa |
| `FlightBriefEndpointTest::test_flight_brief_reflects_the_operation_crew_flight_phase_after_assignment_confirmation` | Igual. Los datos de contacto privados siguen filtrados. | Pasa |
| `ModeloRelacionesYNormalizacionTest::test_register_persists_normalized_profile_airport_and_resolved_provider_context` | El test usaba `/auth/register` con rol proveedor, que se rechaza intencionalmente; usa `/provider/register`. | Pasa |
| `OperatorDynamicRegistrationTest::test_operator_registration_persists_company_and_representative_fields_and_exposes_them_in_profile_and_dashboard` | Faltaba validar `document_expiration`, aunque luego se persistía; se agregó la regla. La expectativa del tipo documental se actualizó al valor normalizado `PASSPORT`. | Pasa |
| `PlataformaVuelosApiTest::test_client_can_register_activate_demo_and_create_flight_request` | Usaba la ruta legacy retirada `/cliente/solicitudes` y los campos de fecha separados; ahora usa `/client/flight-requests` con `departure_datetime`. | Pasa |
| `PlataformaVuelosApiTest::test_admin_user_lists_expose_consistent_biometric_selfie_state` | La expectativa permitía aprobar identidad desde campos enviados por el cliente. Registro ahora fuerza estado `pending` y `identity_verified=false`; se actualizó el test para asegurar que el cliente no se autoaprueba. | Pasa |
| `PlataformaVuelosApiTest::test_admin_assign_persists_briefing_location_and_note_for_crew_assignment` | La asignación no reconocía el alias compatible `presentation_place`; se valida y persiste en las claves de briefing existentes. | Pasa |
| `PlataformaVuelosApiTest::test_admin_reassign_updates_existing_operation_without_creating_duplicates` | Mismo alias de ubicación en reasignación. | Pasa |
| `PlataformaVuelosApiTest::test_crew_operation_incident_is_reflected_for_assigned_provider_and_syncs_admin_status` | Fixture sin registro de asignación aceptada; agregado al escenario. | Pasa |
| `ProviderCompanyDocumentMetadataTest::test_company_document_metadata_is_persisted_and_visible_for_admin_review` | Fixture S3 fake incompleto; añadida configuración ficticia, no real. | Pasa |

### Los 3 errores de Outbox

`EmptyLegOutboxNotificationsTest::test_outbox_records_are_idempotent_and_persist_in_the_caller_transaction`, `::test_notification_api_filters_empty_legs_and_keeps_user_ownership` y `::test_notifications_stay_pending_and_financial_writes_stay_off_by_default` requerían tablas que el esquema SQLite en memoria no crea. Se excluyó ese archivo solamente del testsuite SQLite y se mantiene incluido obligatoriamente en `phpunit.empty-legs.xml`, donde los cuatro tests Outbox aprobaron junto al resto del perfil PostgreSQL (27/350). No se añadieron skips de ocultamiento.

## Las 34 pruebas omitidas en SQLite

- `EmptyLegBookingTest` (6): reservas, elegibilidad, expiración/pausa/cancelación, agenda Charter, rollout y protección de aeronave.
- `EmptyLegPaymentTest` (10): anticipo/saldo, idempotencia, recuperación, gate, pagos tardíos y reembolso.
- `EmptyLegFinancialPhase6DTest` (6): reembolsos, permisos, conciliación y excepciones Charter.
- `EmptyLegConcurrencyTest` (12): carreras de cupo/pago/webhook/expiración/cancelación/reembolso/Charter.

Las primeras 22 se ejecutaron en el perfil PostgreSQL de Empty Legs; las 12 restantes en el perfil PostgreSQL de concurrencia. Resultado combinado de esos perfiles: 39/39, 551 aserciones aprobadas (27+12); las cuatro adicionales del perfil Empty Legs incluyen gateway y Outbox.

## Integración, seguridad y cobertura pendiente

- Perfil Empty Legs: `27 / 350` aprobado.
- Concurrencia: `12 / 201` aprobado.
- Aislamiento: `1 / 4` aprobado.
- Prueba HTTP financiera previa en 8A.1: circuito simulado aprobado con anticipo/saldo/reembolso indicados en `docs/empty_legs_8a1_closure.md`. En esta fase no se repitió sobre la base persistente; los tests de pagos/finanzas sí se ejecutaron en PostgreSQL.
- Charter: los tests presentes en la suite general y los casos de conflicto Charter/Empty Legs en concurrencia pasaron.
- Local Driver: se conservaron código y configuración de loopback del 8A.1. No se levantó el servicio en esta corrida ni se cambió su clave/manifiesto; la verificación anterior de rechazo sin clave (403) queda referida en el informe 8A.1.
- TTL: los tests backend de expiración/scheduler pasaron en PostgreSQL, y la suite Flutter cubre presentación/estado simulado. Falta E2E móvil real de contador, liberación, segundo cliente, rechazo de pago vencido y notificación.
- Reprogramación: existen contrato/modelo/UI; falta E2E de propuesta, outbox, aceptar/rechazar y aislamiento/replay con snapshots antes/después.
- Finalización operativa Empty Legs: falta E2E de permiso, nota, historial, outbox y conservación financiera.
- Vue autenticado: no se inició API/usuario sintético nuevo ni se realizó inspección visual; falta proveedor/admin reales de prueba y capturas.
- Android: `flutter devices --machine` mostró iOS Simulator, macOS y Chrome; no Android Emulator ni `adb`. `flutter doctor --android-licenses` indicó 1 de 8 licencias pendientes. No se aceptaron licencias. No hubo build ni integración Android.
- Stripe Test, Firebase y APNs: no verificados en esta corrida. Sin secretos ni envíos reales.

## Migraciones, pagos y seguridad

No se crearon ni aplicaron migraciones. No se alteró historial. Los flags financieros/de reservas no se cambiaron. Se usaron únicamente pruebas/simuladores; no hubo cargos/reembolsos externos, emails o push. No se modificó producción ni se accedió a Render.

### Inventario leído (sin ejecutar)

Nueve migraciones Empty Legs: `2026_12_09_000001` crea `empty_legs`; `000002` crea `empty_leg_publications` (relación 1:1 e índice por estado/deadline); `000003` crea `empty_leg_bookings` y `empty_leg_passengers` (folio e idempotencia/índices y check de posición); `000004` agrega `aircraft_availability_blocks.empty_leg_id` único/FK y, solo PostgreSQL, triggers y función de protección de ventanas; `2026_12_11_000001` añade intentos, reembolsos, excepciones y conciliaciones con claves únicas; `000002` añade siguiente reintento; `000003` agrega controles/auditoría financiera y restricciones de valores; `2026_12_12_000001` crea outbox y entregas internas con claves idempotentes; `000002` crea finalizaciones y propuestas de reprogramación.

`up` agrega esquema, índices, claves y checks; el trigger PG excluye conflictos que involucren Empty Legs y protege compromisos/Charter. La compatibilidad PostgreSQL se ejercitó en el perfil local (incluidas pruebas Outbox y concurrencia). Varias funciones `down()` de creación llaman `dropIfExists`; `000004` elimina triggers, función, FK/columna; la migración financiera de controles es explícitamente forward-only. Ninguna reversión fue ejecutada. No se obtuvo un `migrate:status` en producción ni se afirma compatibilidad con una versión PG de Render; cualquier despliegue requiere revisión de versión, snapshot y plan de aplicación separado.

Políticas que siguen pendientes de decisión comercial: cancelación con fondos recibidos, aplicación de reprogramaciones, vencimiento del saldo, reembolsos/penalizaciones, excepción Charter, comisiones y liquidaciones al proveedor.

## Comandos principales y resultados

```text
php -d memory_limit=512M vendor/bin/phpunit
468 tests, 2,987 assertions, 0 failures, 0 errors, 34 skipped (SQLite scope)

DB_URL= DATABASE_URL= APP_ENV=testing php -d memory_limit=512M vendor/bin/phpunit -c phpunit.empty-legs.xml
27 tests, 350 assertions passed

DB_URL= DATABASE_URL= APP_ENV=testing php -d memory_limit=512M vendor/bin/phpunit -c phpunit.empty-legs-concurrency.xml
12 tests, 201 assertions passed

php vendor/bin/phpunit --filter PhpUnitDatabaseIsolationTest
1 test, 4 assertions passed

vendor/bin/pint --test [archivos PHP tocados]
No pasa como verificación global/por archivo: 5 archivos históricos reportan fixers de formato. No se aplicó Pint para evitar reformatos amplios.
php -l [7 archivos PHP de aplicación]; git diff --check
Sin errores de sintaxis; diff check limpio.
```

## Archivos modificados en esta fase

Backend: `phpunit.xml`; `bootstrap/app.php`; `app/Http/Intermediarios/CorsIntermediario.php`; `app/Servicios/Sobrecargo/CrewOperationalMetricsService.php`; `app/Servicios/Privacidad/ClientPublicRepresentation.php`; `app/Http/Controladores/AutenticacionControlador.php`; `app/Http/Controladores/RedAviation/ClienteControlador.php`; `app/Http/Controladores/RedAviation/AdminControlador.php`; tests de `AeronaveDocumentoS3`, `AeronaveImagenS3`, `AircraftHoldFlow`, `AircraftRepositioningService`, `CrewWorkflowHardening`, `ModeloRelacionesYNormalizacion`, `OperatorDynamicRegistration`, `PlataformaVuelosApi` y `ProviderCompanyDocumentMetadata`.

No se modificaron migraciones. Los E2E pendientes anteriores impiden declarar 8A.2 cerrada o habilitar pagos.
