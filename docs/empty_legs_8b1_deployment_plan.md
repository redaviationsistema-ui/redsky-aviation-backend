# Empty Legs 8B.1 — plan seguro de respaldo y despliegue

Estado: solo preparación local. No se consultó ni modificó Render. Ninguno de los siguientes comandos se ejecutó contra producción.

## Preparación del candidato

1. Confirmar repositorio, rama y SHA manualmente con el equipo; rama local actual `main`, SHA observado `28db840ad38790731d6f86a5ed7cc2a2d6ac9310`. El árbol sigue sucio y no hay commit candidato. No publicar este SHA como consolidado.
2. Render blueprint `render.yaml` usa un servicio web Docker, `Dockerfile`, health check `/up` y `autoDeployTrigger: commit`. El push a la rama conectada puede desplegar automáticamente. Deshabilitar/coordinar ese disparador en el proceso autorizado antes de cualquier push; no cambiar Render durante 8B.1.
3. Dockerfile usa `php:8.4-apache`, instala PDO/MySQL/PostgreSQL/GD/ZIP, ejecuta `composer install --no-dev --optimize-autoloader` y `/usr/local/bin/start-apache`; el script escucha `PORT` (default 10000) y arranca Apache. Build y start no ejecutan `artisan migrate`. `composer.json` requiere PHP `^8.2`; `composer validate --no-check-publish` pasa con advertencias de constraints existentes (`league/flysystem-aws-s3-v3` exacta y `pusher` sin límite). Validar storage writable y permisos al autorizar el candidato.
4. `routes/console.php` programa expiración TTL, reintentos financieros y outbox/reminders cada minuto. `render.yaml` solo define el web service y no declara cron/worker; si no existe scheduler externo, esas tareas no correrán automáticamente. Confirmar scheduler y `QUEUE_CONNECTION` efectivos antes de habilitar apartados/notificaciones. No iniciar scheduler por cada réplica sin coordinación/locks compartidos.
5. Compilar en CI aislado; validar health check `/up`, versión, SHA, lista de rutas y disponibilidad DB antes y después de migraciones. No activar features en el mismo cambio de esquema.

La imagen `.dockerignore` excluye `tests/`, pero `COPY . .` incluye comandos de fixtures, middleware trace y gateway de archivo que viven bajo `app/`; están bloqueados por guards, aunque el Docker context no los excluye. Antes del candidato, excluir esos archivos de build y confirmar `artisan list` sin herramientas locales. No se cambió esa configuración en 8B.1.

## Respaldo previo obligatorio

En una sesión aprobada por el responsable de producción:

1. Identificar el servicio/base/rol reales en el panel autorizado; verificar nombre, host, puerto, versión PostgreSQL, TLS y región. No tomar datos del `.env` local como autoridad.
2. Verificar estado del servicio, espacio libre, conexiones, locks y política de retención. Registrar fecha UTC, operador y SHA.
3. Crear dump lógico completo con `pg_dump --format=custom --no-owner --no-privileges --file="$BACKUP_FILE" "$DATABASE_URL"`; `DATABASE_URL` debe inyectarse desde gestor de secretos, no escribirse en shell history/chat/documentación. Para consistencia estricta evaluar snapshot administrado por Render.
4. Comprobar exit code, tamaño no cero, checksum SHA-256 y que `pg_restore --list "$BACKUP_FILE"` puede leer el archivo. Guardar copia cifrada fuera del servicio y restringir acceso.
5. Restaurar en una base independiente de ensayo, nunca encima de producción. Validar número de tablas/migraciones, conteos por tablas financieras/Charter/Empty Legs y constraints/FKs/índices; documentar diferencias.
6. Aprobar restauración y procedimiento de recuperación antes de iniciar cualquier migración.

## Despliegue/migraciones autorizadas en etapa futura

- Congelar cambios de esquema y tráfico financiero; dejar apartados y pagos apagados.
- Comparar `migrations` remoto con el candidato. Revisar específicamente las tres migraciones pendientes históricas de septiembre reportadas en el incidente; este plan no declara que deban aplicarse sin prevalidación.
- Revisar `docs/empty_legs_8b1_migration_inventory.md`, ejecutar prequeries read-only y analizar locks/volumen. No usar `migrate:fresh`, `refresh`, `reset`, `db:wipe` ni rollback.
- Solicitar aprobación expresa para ejecutar `php artisan migrate --force --isolated` (si la versión/lock del framework y el comando operativo lo admiten) en el servicio y ventana identificados. No pasar URL/contraseña en argumentos. Registrar stdout/exit code y consultar `migrations` después.
- Evitar migración en build/start automático. `render.yaml` observado no contiene `php artisan migrate`; revisar Dockerfile, scripts y configuración efectiva del servicio antes de afirmar que no hay otra vía automática.
- Ejecutar smoke de rutas autenticado con usuario de prueba autorizado, sin crear reserva/pago; revisar logs de Laravel, health, DB y workers. Si hay incompatibilidad, detener tráfico y activar restauración solo con procedimiento aprobado.

## Recuperación

La vía preferida es corrección forward aditiva cuando no se perdió compatibilidad. Si hay corrupción o incompatibilidad material, detener escrituras, preservar logs y dump actual, y restaurar el backup probado a una instancia/base independiente. La sustitución de conexión/servicio productivo necesita decisión y autorización expresa; nunca restaurar el dump encima de la base productiva a ciegas. Verificar conteos Charter, usuarios, aeronaves, pagos, outbox y relaciones antes de reabrir tráfico.

## Variables/flags iniciales

Mantener deshabilitados: `EMPTY_LEG_BOOKINGS_ENABLED=false`, `EMPTY_LEG_PAYMENTS_ENABLED=false`, `EMPTY_LEG_NOTIFICATIONS_ENABLED=false`, `EMPTY_LEG_PUSH_ENABLED=false`, `EMPTY_LEG_EMAIL_ENABLED=false`. Laravel `config/empty_legs.php` define defaults `false`. No se identificó un flag independiente de exposición del catálogo/publicaciones; publicaciones vigentes pueden ser consultables por cliente aunque apartados/pagos estén deshabilitados. Decidir visibilidad y auditar el contrato antes de publicar datos reales.

Stripe solo en Test Mode durante validación posterior: backend necesita `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET` y, si el endpoint/cliente los entrega, `STRIPE_PUBLISHABLE_KEY`; Flutter requiere `pk_test_…` por configuración de build y flag de pagos activo. Validar PaymentIntent/PaymentSheet, 3DS, fallos, webhook firmado, replay, recuperación, refund y reconciliation con fixtures autorizados. El gateway simulado no aprueba Stripe externo.

Firebase/APNs pendientes: proyecto aprobado, `FIREBASE_PROJECT_ID`, `FIREBASE_CREDENTIALS` (cuenta de servicio FCM v1 inyectada desde secret manager), `google-services.json`, `GoogleService-Info.plist`, entitlements APNs, permisos y registro de dispositivos. No hay archivos de credenciales autorizados detectados; sin ellos solo se valida notificación interna.

## Bloqueos comerciales/operativos

No activar operaciones pagadas hasta aprobar cancelación pagada/por proveedor, reglas de reembolso y penalizaciones, fecha límite de liquidación, efecto de reprogramación sobre operación, resolución Charter, comisión y liquidación del proveedor. Las herramientas locales y gateway simulado deben estar excluidos de artefactos productivos; solo deben incorporarse pruebas/documentación al repositorio revisado.
