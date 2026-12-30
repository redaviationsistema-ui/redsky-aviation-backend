# Despliegue manual de Push Charter

Esta guía cubre exclusivamente `charter.provider_accepted`. No ejecuta comandos ni cambia Render.

## Configuración privada

En `laravel-api`, define `FIREBASE_PROJECT_ID=sky-group-aviation-d8324` y `FIREBASE_CREDENTIALS` como JSON de una cuenta de servicio o una ruta legible a ese JSON. El JSON debe contener `type=service_account`, `project_id`, `client_email` y `private_key`; su `project_id` debe coincidir con `FIREBASE_PROJECT_ID`. No uses Base64. No imprimas la variable ni la pegues en logs.

Configura los mismos valores en el Cron Job, o referencia las variables del servicio `laravel-api` como ya hace `render.yaml`. Mantén `CHARTER_NOTIFICATIONS_ENABLED` y `CHARTER_PUSH_ENABLED` desactivados hasta verificar migración y credenciales. Actívalos antes de aceptar solicitudes que deban generar avisos: los eventos creados con flags apagados se guardan como `skipped` y no se reenvían después.

Para comprobar que las variables existen sin revelar su contenido, desde el shell de cada servicio:

```sh
php -r 'foreach (["FIREBASE_PROJECT_ID", "FIREBASE_CREDENTIALS", "CHARTER_NOTIFICATIONS_ENABLED", "CHARTER_PUSH_ENABLED"] as $key) { echo $key . "=" . ((getenv($key) !== false && getenv($key) !== "") ? "set" : "missing") . PHP_EOL; }'
```

## Migración Charter

La migración `2026_12_29_000001_create_charter_push_outbox_tables` crea únicamente `charter_notification_outbox` y `charter_notification_deliveries`. No actualiza ni borra tablas existentes. El servicio de aceptación escribe en el outbox incluso cuando los flags están apagados, así que la migración debe estar aplicada antes de que esa versión reciba aceptaciones.

1. Revisa el estado desde el servicio y base de datos correctos. Este comando solo consulta el historial:

   ```sh
   php artisan migrate:status --no-interaction
   ```

2. Confirma que la migración Charter aparece como `Pending`, revisa su archivo y coordina una ventana en la que la versión que requiere las tablas no procese aceptaciones hasta que termine la migración.
3. Ejecuta manualmente solo este archivo desde Render Shell, después de que la imagen que contiene la migración esté disponible:

   ```sh
   php artisan migrate --path=database/migrations/2026_12_29_000001_create_charter_push_outbox_tables.php --force
   ```

4. Repite `php artisan migrate:status --no-interaction` y confirma que esa migración diga `Ran`. No uses `migrate:fresh`, `migrate:refresh`, `db:wipe` ni `migrate:rollback` para esta operación. El método `down` elimina las dos tablas Charter y no debe ejecutarse si contienen eventos o entregas.

## Worker Render

El Cron Job definido en `render.yaml` ejecuta cada minuto:

```sh
php artisan skygroup:process-charter-notifications --limit=100
```

Confirma que el comando está disponible sin procesar eventos:

```sh
php artisan list --raw | grep '^skygroup:process-charter-notifications'
```

API y Cron Job deben apuntar al mismo proyecto Firebase, recibir el mismo JSON/ruta de credenciales accesible y compartir los dos flags Charter. El comando de procesamiento sí puede enviar notificaciones; ejecútalo manualmente solo en staging con un cliente y dispositivo de prueba.

El outbox limita una entrega por evento/dispositivo y las notificaciones usan el UUID de evento para reemplazar duplicados pendientes en Android/iOS y en el aviso local de primer plano. FCM HTTP v1 no ofrece una clave transaccional de idempotencia para cerrar el caso de una interrupción después de que FCM acepte el envío y antes de que Laravel marque la entrega como `sent`; en ese caso puede haber un reintento visible.

## Recepción en dispositivos

Prueba primero en staging. En el cliente móvil de prueba, abre Perfil y activa notificaciones; verifica autorización del sistema y registro del dispositivo sin imprimir el token. Desde Vue acepta una solicitud Charter de prueba, observa una sola notificación, tócala y confirma que abre el detalle de esa solicitud. Repite con la app abierta, en segundo plano, bloqueada y cerrada normalmente. Usa un dispositivo físico para iOS y confirma que el archive firmado use el entorno APNs del provisioning profile de distribución. Un cierre forzado desde el selector de iOS o un force-stop de Android puede suspender la entrega hasta volver a abrir la app.
