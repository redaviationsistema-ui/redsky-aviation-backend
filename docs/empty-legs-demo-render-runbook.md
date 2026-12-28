# Empty Legs: servicio DEMO de Render

## Arquitectura encontrada en el repositorio

El `render.yaml` actual declara un servicio web Docker llamado `laravel-api`, con despliegue por commit, y un cron de un minuto que ejecuta únicamente el outbox de notificaciones. No declara un servicio Laravel DEMO, una base DEMO ni un worker de `queue:work`.

El endpoint público `/health` reporta `APP_ENV=production` y la base disponible. Ese endpoint no publica ni permite confirmar `FINANCIAL_ENVIRONMENT`. El manifiesto local tampoco prueba si el Dashboard de Render tiene cambios manuales. Antes de hacer push, revisar en Render el servicio web actual, la base asociada, su región, Auto-Deploy y las variables efectivas. No copiar la `DATABASE_URL` comercial al servicio DEMO.

## Crear el aislamiento DEMO

1. En Render, crear una instancia nueva de PostgreSQL en la misma región que el nuevo servicio web DEMO. En **Connect → Internal**, obtener la URL interna. No copiarla a chat, tickets ni logs.
2. Crear un Web Service separado desde el mismo repositorio y rama, usando el `Dockerfile` actual. Mantener `APP_ENV=production`, `APP_DEBUG=false` y `FINANCIAL_ENVIRONMENT=demo`. La URL pública debe ser distinta de la API comercial.
3. Configurar el nuevo Postgres para conexiones internas. No reutilizar la base del servicio comercial. Para `DB_URL`, usar exclusivamente la URL interna DEMO, marcada como secreto; alternativamente configurar `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` y dejar `DB_URL` sin definir. Configurar `DB_SSLMODE=require`.
4. En variables secretas de Render, crear `FINANCIAL_DEMO_ISOLATION_MARKER` con un valor aleatorio largo generado fuera del repositorio. Guardar el mismo valor únicamente en el servicio DEMO. No usar valores vacíos, IDs, hashes aprobados ni una clave de DocuSign como marcador.
5. Desde una sesión SQL conectada a la base DEMO, obtener sus identificadores no secretos con:

   ```sql
   select current_database(), current_user, host(inet_server_addr());
   ```

   Asignar `current_database()` a `FINANCIAL_DEMO_DB_NAME`, el hostname interno de la URL de Render a `FINANCIAL_DEMO_DB_HOST`, el resultado de `host(inet_server_addr())` a `FINANCIAL_DEMO_DB_SERVER_ADDRESS` y `current_user` a `FINANCIAL_DEMO_DB_USERNAME`. Repetir esta comprobación después de una operación de mantenimiento de PostgreSQL; el chequeo de IP falla cerrado si cambia la dirección observada.
6. Configurar `FINANCIAL_COMMERCIAL_DB_NAMES` con los nombres de bases comerciales que se deban proteger. El verificador comprueba permisos `CONNECT` solo si esos nombres existen en el mismo cluster DEMO; una base en otro cluster no se trata como una conexión posible desde el usuario DEMO. No conceder a ese rol privilegios elevados ni credenciales que den acceso al cluster comercial.
7. Configurar `FINANCIAL_EMPTY_LEGS_ENABLED=true` y `FINANCIAL_EMPTY_LEG_CONTRACT_AUTO_LIVE_ALLOWED=false`. Mantener `FINANCIAL_CHARTER_ENABLED=false`, `EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false` y `EMPTY_LEG_TEST_PAYMENTS_ENABLED=false` mientras se prepara el servicio. Las llaves Stripe TEST, cuando se autorice su uso, deben ser distintas de las LIVE.
8. Desplegar el código en el nuevo servicio DEMO y ejecutar `php artisan migrate:status` allí. La base nueva no tendrá migraciones aplicadas: ejecutar una sola vez las migraciones pendientes **en esa base DEMO recién creada**, nunca contra la base comercial. La nueva migración de identidad crea `financial_environment_identity` e inserta la marca solo cuando `FINANCIAL_ENVIRONMENT=demo` y el marcador existe. No repetirla en una base que ya la registre.
9. Verificar desde Laravel el estado administrativo de política: DEMO debe indicar identidad verificada y plantilla TEST activa e íntegra. Una base vacía no contiene por sí sola la plantilla 1.0.2 ni los registros sintéticos: preparar una transferencia controlada de la fila contractual aprobada y las dependencias de representante, preservando sus snapshots y hashes originales. No crear una versión contractual nueva ni importar reservas comerciales.

## Política y cola

La política se almacena en `system_settings` y comienza apagada. Tras verificar identidad DEMO, un administrador con `financial_permissions.assign` la puede habilitar desde Gestión contractual; toda actualización requiere motivo y queda auditada. La política no se habilita desde variables de entorno.

`QUEUE_CONNECTION` ahora se respeta también en DEMO:

- Con `QUEUE_CONNECTION=sync` (predeterminado de `.env.example`), no se requiere worker. El PDF se genera después del commit dentro del proceso que atiende el webhook y puede aumentar su duración.
- Con `QUEUE_CONNECTION=database`, crear un **Background Worker DEMO** aparte, desde el mismo código, con la misma base y `FINANCIAL_ENVIRONMENT=demo`. Usar el comando:

  ```sh
  php artisan queue:work database --queue=default --sleep=1 --tries=5 --timeout=60
  ```

  Mantener `DB_QUEUE_RETRY_AFTER=90` o un valor mayor que el timeout. El worker no debe apuntar a la base comercial. El cron `laravel-empty-leg-outbox` existente solo procesa notificaciones; no procesa esta cola.

El job de contrato vuelve a leer la reserva y llama al generador idempotente. La recuperación de reservas TEST que ya tengan anticipo confirmado es una operación aparte y explícita:

```sh
php artisan skygroup:process-empty-leg-auto-contracts --limit=100
php artisan skygroup:process-empty-leg-auto-contracts --limit=100 --execute
```

La primera ejecución es dry-run. La segunda solo funciona cuando la política TEST está activa y la identidad DEMO se verifica. Solo encola la generación PDF; no repite pagos, no procesa LIVE y no crea envelopes DocuSign.

## DocuSign DEMO

Configurar únicamente las variables `EMPTY_LEG_DOCUSIGN_TEST_*` del bloque Empty Legs en `.env.example`; usar `https://demo.docusign.net/restapi`, el host OAuth DEMO y el secreto HMAC TEST. Montar la llave privada como secret file o variable secreta. No imprimir valores ni reutilizar variables `EMPTY_LEG_DOCUSIGN_LIVE_*`. El comando seguro `php artisan skygroup:verify-empty-leg-docusign-test` informa configuración sin imprimir credenciales y no hace llamadas externas. Solo después de desplegar el servicio DEMO y confirmar sus variables, `php artisan skygroup:verify-empty-leg-docusign-test --execute` solicita un JWT TEST y descarta el token; no crea envelopes. No ejecutar todavía: el JWT grant es una llamada externa. El comando verifica presencia de la clave HMAC, pero no prueba una entrega real de Connect. Para probar HMAC de extremo a extremo hace falta configurar el webhook TEST en DocuSign DEMO y recibir una entrega firmada; esa operación debe autorizarse por separado. La secuencia de destinatarios se conserva como representante primero y cliente después. Crear un envelope requiere autorización específica.

Los PDF se guardan en el disk privado configurado por Laravel. Antes de operar servicios aislados, configurar un bucket privado exclusivo para DEMO y sus credenciales propias, sin reutilizar el storage de Charter ni el comercial; validar que la descarga autorizada funcione y que el acceso público esté desactivado.

## Publicación segura

El `render.yaml` actual dice `autoDeployTrigger: commit`, pero el estado efectivo debe confirmarse en el Dashboard. Desactivar Auto-Deploy para el servicio comercial antes de cualquier push, o mantener el push detenido hasta la ventana de despliegue controlado. No sincronizar un Blueprint que apunte el worker DEMO o el cron a la base comercial. Publicar el backend primero en el servicio DEMO separado, revisar `/health`, identidad, plantilla, worker y diagnóstico DocuSign. La automatización LIVE permanece apagada.
