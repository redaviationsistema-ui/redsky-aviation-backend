# Permisos comerciales de proveedores

La gestión sigue en `AdminPortal` y en sus rutas `/admin/providers` y `/admin/proveedores`. Los permisos de este módulo están separados de permisos financieros y autorizaciones TEST.

## Catálogo

| Código | Uso |
| --- | --- |
| `providers.directory.read` | Directorio |
| `providers.detail.read` | Detalle y documentos |
| `providers.approve` | Aprobación comercial y validación de requisitos |
| `providers.request_changes` | Solicitar correcciones |
| `providers.reject` | Rechazar solicitudes |
| `providers.suspend` | Transición de suspensión existente |
| `providers.audit.read` | Actividad/auditoría |

`GET /api/v1/admin/providers/capabilities` devuelve `capabilities` con `enforcement_enabled` y los siete booleanos `can_read_directory`, `can_read_detail`, `can_approve`, `can_request_changes`, `can_reject`, `can_suspend`, `can_read_audit`.

## Activación

`PROVIDER_ADMIN_PERMISSION_ENFORCEMENT_ENABLED` es `false` por defecto. Así la incorporación del catálogo no cambia el acceso de los administradores actuales. Laravel solo exige asignación persistida cuando la estrategia de acceso haya sido revisada y la bandera se habilite expresamente.

Secuencia de despliegue autorizada: ejecutar la migración aditiva `2026_12_23_000001_add_provider_admin_permissions.php` en el ambiente correspondiente; revisar administradores y responsables; asignar explícitamente grants mediante el módulo existente de permisos; comprobar lecturas y decisiones con cuentas de prueba; habilitar la bandera en una ventana aprobada. No se asigna ningún permiso en esta fase y no se habilita la bandera.

Cada grant requiere otro administrador activo con `financial_permissions.assign`, un motivo y auditoría, usando `POST /api/v1/admin/users/{user}/financial-permissions` con el `permission_code` aplicable. No conceder permisos financieros como sustituto de permisos `providers.*`.

## Estado del cambio

La migración queda preparada, no ejecutada. La bandera se mantiene apagada y no se altera el estado comercial ni la autorización TEST de ningún proveedor. El enforcement es por endpoint en Laravel; Vue oculta/deshabilita acciones conforme a la respuesta de capacidades, mientras Laravel conserva la decisión final.
