# Fase 8B.1.1 — Candidato Empty Legs (Laravel)

Fecha: 15-dic-2026. Trabajo local solamente. HEAD `main`=`28db840ad38790731d6f86a5ed7cc2a2d6ac9310`. La captura Git de 8B.1 tenía 26 paths modificados y 22 nuevos; este informe agrega un path documental, por lo que el estado actual queda en 26 modificados +23 nuevos =49 paths. Sin staging, commit, push, conexión a Render ni cambio a producción.

## Validación y destino de pruebas

El comando seguro reejecutado fue:

```sh
DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= DATABASE_URL= APP_ENV=testing php -d memory_limit=768M vendor/bin/phpunit --display-skipped
```

`phpunit.xml` fuerza `APP_ENV=testing`, SQLite `:memory:`, `DB_URL` y `DATABASE_URL` vacíos. La primera ejecución con memoria CLI 128M abortó en `FinfoMimeTypeDetector.php:76` al procesar una imagen en una prueba de almacenamiento; el proceso terminó por límite de memoria, no por DB. La repetición con 768M pasó: **471 tests, 2.990 assertions, 36 skipped, cero failures/errors**.

### 36 omisiones, causa y cobertura sin duplicar

El perfil general omite deliberadamente pruebas PostgreSQL/concurrencia. Se ejecutaron perfiles especializados en 8B.1, en bases locales dedicadas y ya migradas, con estos resultados previos aprobados: `phpunit.empty-legs.xml`: 30/417; perfil de concurrencia separado: 12/201. Se consultaron ambos manifiestos con `--list-tests` sin ejecutar pruebas contra sus bases configuradas. Matriz única:

| Conjunto | Casos omitidos en general | Motivo en SQLite | Dónde se cubren |
|---|---:|---|---|
| `EmptyLegBookingTest` | 6 | PostgreSQL ya migrado | subset PostgreSQL 8B.1 |
| `EmptyLegPaymentTest` | 10 | PostgreSQL + triggers/protecciones | subset PostgreSQL 8B.1 |
| `EmptyLegFinancialPhase6DTest` | 6 | PostgreSQL | subset PostgreSQL 8B.1 |
| `EmptyLegOperationalE2ETest` | 2 | PostgreSQL + migraciones operativas | subset PostgreSQL 8B.1 |
| `EmptyLegConcurrencyTest` | 12 | base dedicada + workers PostgreSQL | perfil de concurrencia 8B.1 |
| **Total omitido en general** | **36** | | **36 cubiertos por perfiles específicos** |

El perfil PG de 30 incluye las 24 omisiones no concurrentes, cuatro pruebas de `EmptyLegOutboxNotificationsTest` (excluidas de la suite general por `phpunit.xml`) y dos pruebas unitarias de binding del gateway que ya aparecen en el resultado general. Por ello, el subconjunto PG aporta 28 casos únicos adicionales. El perfil concurrente aporta los otros 12. **Cobertura distinta combinada = 435 aprobados de la suite general +28 +12 =475 casos**, sin doble conteo de las dos pruebas del gateway. Los resultados especializados son evidencia 8B.1 previa; no se repitieron aquí porque no hubo cambio Laravel y los perfiles rastreados apuntan a DB históricas persistentes.

Los nombres exactos de los 36 casos son:

```text
EmptyLegBookingTest::test_snapshot_idempotency_passengers_and_access_boundaries
EmptyLegBookingTest::test_eligibility_state_quantity_and_money_are_validated
EmptyLegBookingTest::test_pause_expiration_and_cancellation_preserve_only_live_protection
EmptyLegBookingTest::test_charter_and_manual_windows_exist_in_the_same_agenda
EmptyLegBookingTest::test_rollout_gate_and_database_guard_fail_closed
EmptyLegBookingTest::test_paused_commitment_prevents_a_second_publication_on_same_aircraft
EmptyLegPaymentTest::test_deposit_confirms_once_preserves_inventory_and_balance_settles
EmptyLegPaymentTest::test_full_payment_and_zero_deposit_policy_never_create_zero_intents
EmptyLegPaymentTest::test_duplicate_keys_active_attempts_ownership_and_client_amount_tampering_are_rejected
EmptyLegPaymentTest::test_lost_stripe_create_response_is_recovered_without_creating_a_second_intent
EmptyLegPaymentTest::test_expired_stripe_idempotency_window_never_creates_a_new_intent_automatically
EmptyLegPaymentTest::test_feature_gate_incomplete_passengers_and_stripe_minimum_fail_closed
EmptyLegPaymentTest::test_late_success_is_recorded_and_refunded_without_reacquiring_seats
EmptyLegPaymentTest::test_wrong_amount_requires_review_and_out_of_order_failure_cannot_reverse_success
EmptyLegPaymentTest::test_failed_refund_keeps_a_persistent_retryable_obligation
EmptyLegPaymentTest::test_no_passenger_names_or_client_secret_are_persisted
EmptyLegFinancialPhase6DTest::test_financial_admin_refund_is_partial_idempotent_audited_and_capped
EmptyLegFinancialPhase6DTest::test_admin_without_financial_permission_cannot_write_and_providers_are_scoped
EmptyLegFinancialPhase6DTest::test_recovery_returns_only_existing_actionable_secret_without_creating_intent
EmptyLegFinancialPhase6DTest::test_admin_summary_separates_currency_and_reconcile_does_not_create_or_expose_secret
EmptyLegFinancialPhase6DTest::test_charter_payment_received_after_empty_leg_takes_window_is_recorded_as_open_exception
EmptyLegFinancialPhase6DTest::test_refund_reconciliation_never_creates_and_unmatched_webhook_is_not_attached_to_latest
EmptyLegOperationalE2ETest::test_confirmed_bookings_accept_and_reject_reschedule_without_mutating_flight_or_finances
EmptyLegOperationalE2ETest::test_operational_completion_validates_confirmation_ownership_and_preserves_financial_snapshot
EmptyLegConcurrencyTest::test_two_independent_clients_contend_for_the_same_window [last seat]
EmptyLegConcurrencyTest::test_two_independent_clients_contend_for_the_same_window [two multi-seat requests]
EmptyLegConcurrencyTest::test_two_independent_clients_contend_for_the_same_window [same idempotency key]
EmptyLegConcurrencyTest::test_parallel_payment_intents_are_idempotent_and_only_one_attempt_is_active
EmptyLegConcurrencyTest::test_balance_payment_race_confirms_once_and_keeps_the_shared_aircraft_block
EmptyLegConcurrencyTest::test_success_webhook_and_client_reconciliation_can_race_without_double_confirmation
EmptyLegConcurrencyTest::test_success_webhook_and_expiration_race_never_reacquire_expired_inventory
EmptyLegConcurrencyTest::test_success_webhook_and_cancellation_race_preserve_one_terminal_booking_outcome
EmptyLegConcurrencyTest::test_two_workers_retrying_the_same_refund_create_one_logical_refund
EmptyLegConcurrencyTest::test_two_independent_admin_refund_requests_cannot_overbook_received_amount
EmptyLegConcurrencyTest::test_charter_writer_and_empty_leg_cannot_both_commit [empty leg wins]
EmptyLegConcurrencyTest::test_charter_writer_and_empty_leg_cannot_both_commit [charter wins]
```

Los perfiles listados en el repositorio aún contienen nombres de bases históricas (`empty_legs_8a1_profile`, `empty_legs_8a_concurrency`). Esos perfiles no se ejecutaron durante esta fase. Los resultados especializados 8B.1 se corrieron con perfiles temporales explícitos apuntando a bases locales `8b1` dedicadas. No se migró ni alteró ninguna base existente en esta fase.

## Manifiesto exacto de los 49 paths

Estado observado antes de añadir este informe: 26 `M`, 22 `?`. El informe actual es el path `?` número 23. `A` producto Empty Legs, `B` corrección de regresión/seguridad, `C` otro módulo, `D` pruebas/config de pruebas, `E` herramienta de desarrollo, `F` documentación. Para las rutas marcadas `J` se requiere selección por hunk; no deben entrar completas en un commit de Empty Legs.

### Modificados (26)

| Estado | Ruta | Clase | Propósito y recomendación |
|---|---|---|---|
| M | `app/Http/Controladores/AutenticacionControlador.php` | C/B | Registro/validación de identidad ajena a Empty Legs. Revisión de política separada. |
| M | `app/Http/Controladores/RedAviation/AdminControlador.php` | C | Lugar de presentación Charter; commit aparte. |
| M | `app/Http/Controladores/RedAviation/ClienteControlador.php` | C | Aislamiento del grafo de flight brief; cambio no Empty Legs. |
| M | `app/Http/Intermediarios/CorsIntermediario.php` | C/B | CORS global; requiere regresión web/API aparte. |
| M | `app/Proveedores/ProveedorServicioAplicacion.php` | J | Binding de gateway local y cambio estilístico en resolución de reserva; separar hunks. |
| M | `app/Servicios/EmptyLegs/EmptyLegPaymentService.php` | A/B | Selección/readiness de gateway simulado fail-closed; revisar junto con binding y tests. |
| M | `app/Servicios/EmptyLegs/EmptyLegPaymentWebhookService.php` | A/B | Integración/reintento simulado; no activar operación financiera real por este commit. |
| M | `app/Servicios/Privacidad/ClientPublicRepresentation.php` | C/B | Campos públicos de proveedor/crew; privacidad global, validar contrato. |
| M | `app/Servicios/Sobrecargo/CrewOperationalMetricsService.php` | C | Compatibilidad SQLite de métricas de tripulación; grupo independiente. |
| M | `bootstrap/app.php` | J | Registro de comandos de fixtures, eliminación/orden de middleware CORS y trace; separar por hunk. |
| M | `phpunit.xml` | D | Fuerza variables seguras y excluye outbox PostgreSQL-only; CI/config de tests. |
| M | `routes/api_v1_autenticacion.php` | J | Rutas auth y trazabilidad condicional; revisar hunks y middleware. |
| M | `routes/api_v1_empty_legs.php` | J | Rutas de dominio y trace de test condicional; separar rutas públicas/producción de instrumentation. |
| M | `tests/Feature/AeronaveDocumentoS3Test.php` | D/C | Pruebas de almacenamiento de aeronave; no Empty Legs. |
| M | `tests/Feature/AeronaveImagenS3Test.php` | D/C | Pruebas de imágenes de aeronave; no Empty Legs. |
| M | `tests/Feature/AircraftHoldFlowTest.php` | D/C | Regresión de holds charter; separado, aunque protege agenda compartida. |
| M | `tests/Feature/AircraftRepositioningServiceTest.php` | D/C | Regresión de posicionamiento charter. |
| M | `tests/Feature/CrewWorkflowHardeningTest.php` | D/C | Regresión de flujos de tripulación. |
| M | `tests/Feature/EmptyLegBookingTest.php` | D/A | Pruebas de apartados/inventario Empty Legs. |
| M | `tests/Feature/EmptyLegConcurrencyTest.php` | D/A | Casos de concurrencia PostgreSQL; conservar perfil DB dedicado. |
| M | `tests/Feature/EmptyLegFinancialPhase6DTest.php` | D/A | Finanzas/conciliación y límites de acceso. |
| M | `tests/Feature/ModeloRelacionesYNormalizacionTest.php` | D/C | Modelos/datos generales; revisar alcance y transacciones. |
| M | `tests/Feature/OperatorDynamicRegistrationTest.php` | D/C | Registro de proveedor no Empty Legs. |
| M | `tests/Feature/PlataformaVuelosApiTest.php` | D/C | Contratos de vuelos/charter; conservar por separado. |
| M | `tests/Feature/ProviderCompanyDocumentMetadataTest.php` | D/C | Metadatos documentales del proveedor. |
| M | `tests/Support/empty_leg_concurrency_worker.php` | E/D | Worker child-process exclusivo de pruebas concurrentes. |

### Nuevos (23)

| Estado | Ruta | Clase | Propósito y recomendación |
|---|---|---|---|
| ? | `app/Consola/Comandos/PrepararEmptyLegs8a1FixturesComando.php` | E | Preparador local guardado por ambiente/DB; no debe aparecer en artefacto productivo. |
| ? | `app/Consola/Comandos/PrepararIntegracionEmptyLegsComando.php` | E | Fixture de pruebas; excluir del artefacto productivo. |
| ? | `app/Http/Intermediarios/EmptyLegLocalTraceIntermediario.php` | E | Trazabilidad de loopback/testing; excluir del artefacto productivo. |
| ? | `app/Servicios/EmptyLegs/LocalFileEmptyLegPaymentGateway.php` | E | Simulador de archivo; excluir del artefacto productivo, aunque el binding lo protege por guards. |
| ? | `docs/empty_legs_7d_integration.md` | F | Contrato/resultados de integración local. |
| ? | `docs/empty_legs_8a1_closure.md` | F | Cierre histórico. |
| ? | `docs/empty_legs_8a2_final_validation.md` | F | Cierre histórico. |
| ? | `docs/empty_legs_8a3_e2e_closure.md` | F | Evidencia E2E y límites históricos. |
| ? | `docs/empty_legs_8a_stabilization.md` | F | Informe histórico de estabilización. |
| ? | `docs/empty_legs_8b1_deployment_plan.md` | F | Respaldo, rollout/rollback y bloqueos. |
| ? | `docs/empty_legs_8b1_migration_inventory.md` | F | Clasificación de migraciones/prevalidaciones. |
| ? | `docs/empty_legs_8b1_release_readiness.md` | F | Readiness de 8B.1. |
| ? | `docs/empty_legs_8b11_release_candidate.md` | F | Este candidato e inventario Git. |
| ? | `phpunit.empty-legs-8a32.xml` | D | Perfil histórico de integración; DB persistente declarada, no usar sin override verificado. |
| ? | `phpunit.empty-legs-concurrency.xml` | D | Perfil histórico con DB `8a_concurrency`; usar solo perfil temporal de base dedicada. |
| ? | `phpunit.empty-legs.xml` | D | Perfil PG histórico con DB `8a1_profile`; no ejecutar tal cual. |
| ? | `tests/Feature/EmptyLegOperationalE2ETest.php` | D/A | Pruebas de operación Empty Legs. |
| ? | `tests/Support/configure_empty_legs_flutter.py` | E | Configurador local con manifiesto privado; herramienta de desarrollo. |
| ? | `tests/Support/empty_legs_financial_http_smoke.py` | E | Smoke HTTP local con fixtures; no llamar servicios externos. |
| ? | `tests/Support/empty_legs_local_driver.php` | E | Driver CLI local, no ruta HTTP; excluido por `.dockerignore` al vivir bajo `tests/`. |
| ? | `tests/Support/start_empty_legs_local_driver.py` | E | Launcher loopback local. |
| ? | `tests/Unit/EmptyLegPaymentGatewayBindingTest.php` | D/A | Binding Stripe y rechazo del gateway local en destino no allowlistado. |
| ? | `tests/Unit/PhpUnitDatabaseIsolationTest.php` | D | Prueba de aislamiento de conexiones/test config. |

## Riesgos de integración y artefacto

- `render.yaml` usa `COPY . .`; `.dockerignore` excluye `tests/`, pero las dos clases de comandos locales, `EmptyLegLocalTraceIntermediario` y `LocalFileEmptyLegPaymentGateway` bajo `app/` se copian si no se ajusta el empaquetado. Los guards requieren `APP_ENV=testing`, loopback, PostgreSQL/puerto/rol/DB permitidos, ausencia de config cache y flags/fixture específicos; los tests negativos rechazaron production y destino remoto sintético. Aun así, deben excluirse del artefacto final mediante empaquetado revisado antes de desplegar; hasta entonces, NO-GO despliegue.
- `ProveedorServicioAplicacion.php` contiene el binding de gateway local junto a un cambio ajeno de estilo; staging debe ser hunk-selectivo.
- `bootstrap/app.php` mezcla comandos, middleware local y política CORS. `routes/api_v1_autenticacion.php`/`routes/api_v1_empty_legs.php` pueden incluir trace condicional; no llevar instrumentation sin revisar los guards.
- No se detectaron claves Stripe completas, URLs con password, tokens Bearer, PEM privados ni claves Firebase en los cambios mediante escaneo local de patrones; resultado: cero matches. `android/key.properties`, `android/local.properties` y secretos `.env` están ignorados; no se inspeccionaron/mostraron valores. No se usaron servicios externos.
- No se ejecutó ninguna migración en esta fase. La evidencia PG de 150 migraciones sobre DB nueva y los informes de backup/restore/prequeries están en `docs/empty_legs_8b1_*`; no equivalen a compatibilidad de datos reales.

## Manifiesto de commits candidatos (sin staging)

1. **Finanzas/gateway Empty Legs:** `EmptyLegPaymentService.php`, `EmptyLegPaymentWebhookService.php`, hunk de binding de `ProveedorServicioAplicacion.php`, `EmptyLegPaymentGatewayBindingTest.php`. Excluir local gateway/commands de runtime productivo y añadirlos sólo a las pruebas/herramientas que realmente deban versionarse.
2. **Apartados, concurrencia y operación:** `EmptyLegBookingTest.php`, `EmptyLegConcurrencyTest.php`, `EmptyLegOperationalE2ETest.php`, worker concurrente y pruebas especializadas; los modelos/rutas de dominio ya committed previamente no se vuelven a reconstruir.
3. **Herramientas/aislamiento de test:** comandos fixture, driver/launcher/scripts, trace, perfiles PHPUnit y `phpunit.xml`; grupo de desarrollo, nunca un commit de código de producto sin guards/tests.
4. **Seguridad global:** autenticación, CORS, privacidad, providers, controladores Charter/cliente, métricas Crew y sus pruebas correspondientes en commits separados de Empty Legs.
5. **Documentación:** contratos y cierres 7D/8A/8B.1 + este candidato; capturas no aplican a Laravel.

`app/Http/Controladores/AutenticacionControlador.php`, `AdminControlador.php`, `ClienteControlador.php`, `CorsIntermediario.php`, `ClientPublicRepresentation.php`, `CrewOperationalMetricsService.php`, `bootstrap/app.php` y rutas auth son cambios de seguridad/Charter/crew o mixtos: revisar cada hunk, no incluirlos completos en un commit Empty Legs por nombre de archivo. `tests/Feature/Aeronave*`, `Aircraft*`, `Crew*`, `OperatorDynamicRegistrationTest.php`, `PlataformaVuelosApiTest.php` y `ProviderCompanyDocumentMetadataTest.php` son cambios ajenos o intersecciones de Charter; commit propio después de verificar dependencias.

## Dictámenes

- Android ya quedó corregido por secuencia de build en Flutter; Laravel no requirió cambios adicionales.
- **Consolidación Git: NO-GO** hasta hacer hunk-selective review y separar módulos ajenos.
- **Deploy: NO-GO** hasta retirar herramientas locales del artefacto y verificar scheduler/variables con autorización en 8B.2.
- **Migraciones, apartados y pagos productivos: NO-GO**. No hubo contacto con producción, cobros, reembolsos, email o push.
- Las DB históricas y las dos DB `8b1` se conservaron. La suite general tocó únicamente SQLite `:memory:`. Cero migraciones y operaciones destructivas.

## Nota de concurrencia Git al cierre

Después de esta captura apareció en el repositorio el commit `5c1bf1fb955a7aad5a2d80573276e5311abb72eb` (`15-dic`, 16:53 local), con padre `28db840`, 49 paths y 2.852 inserciones/76 eliminaciones. `origin/main` también apunta a ese hash en el estado local observado. **El agente no ejecutó `git add`, commit, push ni fetch**; no se pudo determinar qué proceso concurrente actualizó la referencia. El commit incluye los cambios previamente unstaged y este informe. Este hecho contradice la restricción de no commit de 8B.1.1, por lo que no se intenta revertirlo ni reescribir historia.

El blueprint previamente inspeccionado usa auto-deploy por commit. El agente no accedió a Render ni inició un deploy; dado que la referencia local `origin/main` coincide con el commit y no se consultó el servicio, **no se puede asegurar en esta fase si hubo push/deploy automático externo**. Tratar producción como estado no verificado hasta que una persona autorizada lo revise fuera de este trabajo. Este apunte se mantiene local y sin commit adicional.
