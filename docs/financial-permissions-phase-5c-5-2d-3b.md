# Fase 5C.5.2D.3B — Permisos financieros persistidos

## Estado y alcance

Esta fase añade la capa de permisos financieros a Laravel. La migración financiera ya fue aplicada al PostgreSQL A1 local autorizado y validada. Las rutas Empty Legs exigen permiso persistido por operación y responden `503 financial_permission_schema_unavailable` si falta el esquema. `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` permanece en configuración, pero no es fallback de autorización. No desplegar este código antes del bootstrap y del traspaso controlado de administradores.

La autorización A1 de Fase 5C.5.2D.3C.1 aplicó únicamente esta migración sobre PostgreSQL local; no se hizo bootstrap real ni se asignaron permisos a usuarios.

No se cambiaron contratos ni rutas financieras de Charter salvo exigir su middleware Charter actual a la lectura/conciliación de excepciones y validar administrador activo. No se modificaron los switches Stripe ni sus validaciones.

## Modelo

La migración aditiva aplicada es `database/migrations/2026_12_22_000003_create_financial_permissions.php`, ordenada después de la migración Charter A1 (`2026_12_22_000002_add_charter_stripe_mode_isolation`). Su `down()` es forward-only para impedir que un rollback borre el catálogo o el historial de concesiones/revocaciones.

- `financial_permissions`: catálogo estable, producto, acción, descripción y estado.
- `user_financial_permissions`: concesión por usuario, administrador concedente, razón, fecha, estado y datos de revocación.
- Un índice parcial PostgreSQL impide más de una concesión activa del mismo permiso al mismo usuario. Las filas revocadas permanecen como historial.
- `audit_logs` recibe asignación/revocación dentro de la misma transacción. La auditoría identifica actor, objetivo, permiso, producto, razón, valores y request/IP/user-agent sin guardar secretos.
- No se crean asignaciones automáticamente en la migración.

El catálogo sembrado por la migración incluye los 15 permisos de Empty Legs solicitados y `financial_permissions.read`, `.assign` y `.revoke`. Charter conserva por ahora sus allowlists propios.

## Validación PostgreSQL A1

El baseline confirmado antes de esta migración (181 pruebas, 1,369 assertions) era ledger `e114bb95bf5c74885b0443e45aaa3ad6`, esquema `c0e254aa96ba961e61d09246481e775f` y datos `c074ddd85ddda1d58272301d729686c80aa7115cbd2e2466593cf07a44058e29a`. La migración Charter aplicada ya formaba parte de ese baseline; las huellas más antiguas de `docs/charter-stripe-test-live-isolation.md` son históricas y anteriores a ella.

Tras la migración financiera: ledger `cf477ccecd74b885f21b8898529af3cf`, esquema `32d2f3384566f34796a6a4d21d8a344b`, datos `9663417f7bdcd8e1a1f005673144d867503d0cbb7209739e519e5d60f837a8be`. Conteo verificado: 18 filas en catálogo, 0 concesiones; no se modificaron las tablas financieras preexistentes. El guard de fixtures A1 ahora acepta estos hashes nuevos exactos, que incluyen la migración autorizada y únicamente sus 18 filas iniciales.

El respaldo custom se guardó en `/Users/redaviation/Library/Application Support/UBERAVIONES/a1-backups/skygroup_a1_charter_test_fresh_before_financial_permissions_20261222T221854Z.dump` con modo `0600` y checksum `2915a1d99b21f0da5adfdb8e7b2bfc89dc11619a0d0bd7cf26f48c35979362f8`. El archivo y su contenido SQL se verificaron; no se probó una restauración. Cualquier restauración requiere autorización independiente y no se debe hacer sobre A1 para probarla.

Recuperación documentada: si la migración falla, detenerse y conservar ledger/esquema/datos para diagnóstico; PostgreSQL ejecuta esta migración dentro de una transacción, por lo que un error no debe dejar su DDL parcialmente aplicado. No intentar `rollback` (la migración es forward-only). Si se requiere restaurar, verificar de nuevo identidad, checksum y TOC del dump, obtener autorización de restauración separada y elegir un destino explícitamente aprobado; nunca restaurar sobre A1 como prueba.

La primera ejecución enfocada pasó 11 pruebas (35 assertions), luego una ampliación pasó 23 (104 assertions). Se añadieron al perfil dos archivos feature y una prueba unitaria para cubrir autorización, bootstrap y denegación ante esquema ausente. La suite A1 final pasó **196 pruebas y 1,414 assertions, 0 fallos**. Las 181 pruebas/1,369 assertions del baseline siguen incluidas; no se excluyó ninguna. El runner confirmó identidad, ledger, esquema y huella de filas sin cambios durante la ejecución. Las asignaciones de fixtures se revirtieron por transacción.

## Inicialización controlada

No hay endpoint para autoasignar ni fallback temporal. Después de que la migración se autorice y aplique en el entorno elegido, una persona con acceso local explícito puede ejecutar interactivamente:

```sh
php artisan financial-permissions:bootstrap-admin <USER_ID> --reason="Motivo aprobado para bootstrap financiero"
```

El comando exige terminal interactiva, razón, usuario existente con rol admin y estado activo, confirmación y que todavía no exista una concesión activa de `financial_permissions.assign`. Otorga al primer usuario los permisos de administración y registra cada concesión en `audit_logs`. No se ejecutó durante esta fase. El comando no importa automáticamente toda la lista legacy; revisar y otorgar los demás permisos legítimos individualmente desde el endpoint/API o procedimiento de migración posterior.

## API preparada para Vue

Todas las rutas requieren `auth.token`, rol admin activo y el permiso administrativo indicado.

| Método y ruta | Permiso | Contrato |
|---|---|---|
| GET `/api/v1/admin/financial-permissions` | `financial_permissions.read` | `{ success, permissions: [{id, code, product, action, description, is_active}] }` |
| GET `/api/v1/admin/financial-permissions/admins` | `financial_permissions.read` | `{ success, administrators: paginator }`; datos limitados a id, nombre, correo, rol y estado |
| GET `/api/v1/admin/users/{user}/financial-permissions` | `financial_permissions.read` | `{ success, user_id, assignments: paginator }`; incluye activos y revocados con actor y permiso relacionados |
| POST `/api/v1/admin/users/{user}/financial-permissions` | `financial_permissions.assign` | Payload `{permission_code, reason}`; razón de 8–500 caracteres; responde `201 {success, assignment}` |
| POST `/api/v1/admin/users/{user}/financial-permissions/{permission}/revoke` | `financial_permissions.revoke` | Payload `{reason}`; responde `{success, assignment}` con estado revocado |
| GET `/api/v1/admin/users/{user}/financial-permissions/audit` | `financial_permissions.read` | `{ success, user_id, audit: paginator }` |

Denegaciones: `401` sin sesión o cuenta suspendida; `403` sin rol/permiso o autoasignación; `404` usuario o código inexistente; `409` concesión duplicada o ya revocada; `422` destino no admin activo o validación; `503` esquema/auditoría no disponible. Las respuestas de validación Laravel siguen el formato existente.

## Capacidades Vue

`GET /api/v1/admin/empty-legs/financial-capabilities` conserva claves previas y añade booleanos por lectura, autorización/revocación TEST, auditoría y administración de permisos. La administración expone independientemente `can_view_financial_permissions`, `can_assign_financial_permissions` y `can_revoke_financial_permissions`; `can_manage_financial_permissions` es true solo si las tres lo son. Las claves de escritura solo se habilitan si se cumplen tanto el permiso persistido como el switch de negocio. `can_view_charter_exceptions` sigue derivado del allowlist Charter propio hasta su fase específica. Esta respuesta solo controla presentación; las rutas vuelven a autorizar.

## Transición de administradores

1. La migración ya fue aplicada y validada únicamente en PostgreSQL A1.
2. El comando interactivo se probó con fixtures transaccionales; no se ejecutó bootstrap persistente ni se asignaron permisos a cuentas reales.
3. Antes de producción, revisar el allowlist vigente fuera de logs y conceder explícitamente/auditadamente los mínimos necesarios a cada admin legítimo.
4. La suite A1 cubre denegaciones, revocación, restricción de duplicados, Charter y Empty Legs. La concurrencia se protege con locks transaccionales e índice único parcial; falta una prueba de carrera multiproceso dedicada.
5. Mantener `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` hasta la transición coordinada aprobada. Aunque el middleware nuevo no lo usa como permiso, retirarlo solo tras validar el inventario y capacidades.

Para Render, primero inventariar y revisar cada ID legacy fuera de los logs, asociarlo manualmente a los permisos mínimos aprobados y validar el resultado con capacidades. El bootstrap inicial es CLI interactivo. Esta implementación no proporciona fallback operativo; por tanto, una transición sin interrupción requiere una fase de despliegue coordinada que prepare el esquema y las concesiones antes de activar la versión con permisos persistidos. No se ha diseñado ni ejecutado esa coordinación en Render.

Este cambio de middleware es fail-closed. Hasta aplicar migración y conceder permisos, los endpoints de Empty Legs protegidos no están disponibles; no desplegarlo antes de la transición controlada.

## Pruebas PostgreSQL preparadas

`tests/Feature/FinancialPermissionAuthorizationA1Test.php` y `tests/Feature/FinancialPermissionBootstrapCommandA1Test.php` usan transacciones. Cubren permiso exacto, rol/estado, revocación inmediata, asignación, duplicado, autoasignación, permiso inexistente, auditoría, capabilities, listado limitado de administradores, bootstrap interactivo y separación Charter/Empty Legs. Ambas forman parte de `phpunit.a1-prepared.xml`; no usan SQLite.

`A1PreparedSchemaGuard::REQUIRED_COLUMNS` y `REQUIRED_INDEXES` ya exigen las dos tablas, sus campos, FKs e índice parcial `user_financial_permissions_one_active_idx`. No se relajó la comprobación de que todas las migraciones del repositorio estén registradas.

## Cierre de fase y decisiones

- **Migración A1:** GO; aplicada bajo autorización y verificada.
- **Integridad y suite A1:** GO; runner protegido pasó 196 pruebas y 1,414 assertions, sin cambios de filas persistentes fuera del catálogo migrado.
- **Integración Vue:** GO para iniciar una fase local separada contra el contrato API de este documento. Requiere implementar controles UI por capacidad y probar el contrato; no implica despliegue.
- **Render:** NO-GO. No se inventarió el allowlist productivo, no se hizo bootstrap persistente ni transición sin interrupción, y no se validaron permisos reales. Requiere fase de despliegue autorizada.
- **Cobertura pendiente:** la suite general Laravel no se trasladó completa a PostgreSQL. A1 cubre su perfil integral Charter/Empty Legs y los nuevos permisos, no todas las suites generales. Falta prueba de carrera de asignación en procesos PostgreSQL independientes.
- **Alcance de datos:** 18 permisos de catálogo, cero concesiones; no se modificó booking 13 ni se usaron servicios externos reales. No se modificaron Vue ni Flutter.
