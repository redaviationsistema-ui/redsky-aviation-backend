# DocuSign Empty Legs TEST/LIVE aislado

Empty Legs resuelve el perfil únicamente desde `empty_leg_bookings.is_test`: `true` selecciona `services.empty_leg_docusign.test`; `false` selecciona `services.empty_leg_docusign.live`. No existe fallback hacia Charter (`services.docusign`) ni entre perfiles Empty Legs. Las banderas de ambos perfiles quedan deshabilitadas por defecto. El webhook Charter conserva su ruta y su secreto originales.

## Variables de entorno

TEST (cuenta DocuSign Demo):

```dotenv
EMPTY_LEG_DOCUSIGN_TEST_ENABLED=false
EMPTY_LEG_DOCUSIGN_TEST_INTEGRATION_KEY=
EMPTY_LEG_DOCUSIGN_TEST_USER_ID=
EMPTY_LEG_DOCUSIGN_TEST_ACCOUNT_ID=
EMPTY_LEG_DOCUSIGN_TEST_BASE_PATH=https://demo.docusign.net/restapi
EMPTY_LEG_DOCUSIGN_TEST_OAUTH_BASE_PATH=account-d.docusign.com
EMPTY_LEG_DOCUSIGN_TEST_PRIVATE_KEY=
EMPTY_LEG_DOCUSIGN_TEST_PRIVATE_KEY_PATH=storage/app/docusign/empty-legs/test-private.key
EMPTY_LEG_DOCUSIGN_TEST_WEBHOOK_SECRET=
EMPTY_LEG_DOCUSIGN_TEST_FRONTEND_URL=
EMPTY_LEG_DOCUSIGN_TEST_BACKEND_URL=
EMPTY_LEG_DOCUSIGN_TEST_RETURN_PATH=/cliente/empty-legs/contratos
```

LIVE (permanece deshabilitado; no configurar ni activar sin autorización independiente):

```dotenv
EMPTY_LEG_DOCUSIGN_LIVE_ENABLED=false
EMPTY_LEG_DOCUSIGN_LIVE_INTEGRATION_KEY=
EMPTY_LEG_DOCUSIGN_LIVE_USER_ID=
EMPTY_LEG_DOCUSIGN_LIVE_ACCOUNT_ID=
EMPTY_LEG_DOCUSIGN_LIVE_BASE_PATH=
EMPTY_LEG_DOCUSIGN_LIVE_OAUTH_BASE_PATH=account.docusign.com
EMPTY_LEG_DOCUSIGN_LIVE_PRIVATE_KEY=
EMPTY_LEG_DOCUSIGN_LIVE_PRIVATE_KEY_PATH=storage/app/docusign/empty-legs/live-private.key
EMPTY_LEG_DOCUSIGN_LIVE_WEBHOOK_SECRET=
EMPTY_LEG_DOCUSIGN_LIVE_FRONTEND_URL=
EMPTY_LEG_DOCUSIGN_LIVE_BACKEND_URL=
EMPTY_LEG_DOCUSIGN_LIVE_RETURN_PATH=/cliente/empty-legs/contratos
```

Para preparar Demo, crear una app JWT en la cuenta Demo, dar consentimiento de impersonación al usuario configurado, guardar la llave privada fuera del repositorio con permisos de lectura solo para el proceso PHP y cargar los valores TEST en variables de entorno. Crear un DocuSign Connect exclusivo para Empty Legs TEST apuntando a:

```text
https://uber-aviones.onrender.com/api/v1/empty-legs/docusign/test/webhook
```

El secreto Connect TEST debe ser independiente de `DOCUSIGN_WEBHOOK_SECRET`. El endpoint LIVE separado, que no debe configurarse mientras LIVE siga deshabilitado, es:

```text
https://uber-aviones.onrender.com/api/v1/empty-legs/docusign/live/webhook
```

Después de configurar variables en el proveedor de infraestructura, refrescar el cache de configuración en un despliegue autorizado. Este cambio local no configuró Render, no activó perfiles ni creó envelopes. La conectividad de API se reporta como `not_checked`; la disponibilidad administrativa refleja validación local, no autenticación remota.

## Límites y almacenamiento

Los PDF nuevos de Empty Legs se guardan en `charter_private` bajo `contracts/empty-legs/{test|live}/...`; las rutas históricas y las rutas de Charter no se reescriben. No se añadió migración: el ámbito sale de la reservación existente y el envelope queda ligado al documento y contrato persistidos. La plantilla SKY GROUP DRAFT y las reservaciones sintéticas siguen fuera del flujo comercial; esta implementación no inicia firma por sí sola.
