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
# Optional complete, comma-separated list in Signature-1, Signature-2, ... order.
EMPTY_LEG_DOCUSIGN_TEST_WEBHOOK_SECRETS=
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
# Optional complete, comma-separated list in Signature-1, Signature-2, ... order.
EMPTY_LEG_DOCUSIGN_LIVE_WEBHOOK_SECRETS=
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

## JSON SIM REST v2.1

La configuración Connect debe usar `Delivery Mode: Send Individual Messages (SIM)`, `eventData.version: restv2.1`, HMAC y logging. Suscribirse a `envelope-completed`, `envelope-declined`, `envelope-voided`, `recipient-completed` y `recipient-declined`. Mantener la configuración pausada hasta que se despliegue y habilite TEST por separado.

Los mensajes SIM incluyen `event`, `data.accountId`, `data.envelopeId` y, para eventos de destinatario, `data.recipientId`. Laravel usa esos campos para localizar y correlacionar el evento, pero no los toma como prueba de firma: consulta estado y destinatarios mediante el perfil Empty Legs seleccionado por el ámbito persistido de la reservación. Un solo destinatario completado deja el contrato en progreso; para completar contrato exige todos los roles, la versión y envelope actuales, identidad coincidente y PDF combinado íntegro.

`Include Data` no es necesario para los IDs estándar usados por este webhook. Se puede incluir `recipients` para adjuntar el resumen de destinatarios al envelope summary; Laravel aun así vuelve a consultar DocuSign. Activar por separado `Include Envelope Void Reason` si se necesita recibir el motivo de anulación.

Para una sola clave Connect, usar `EMPTY_LEG_DOCUSIGN_TEST_WEBHOOK_SECRET`. Para varias claves, `EMPTY_LEG_DOCUSIGN_TEST_WEBHOOK_SECRETS` es la lista completa separada por comas, en el mismo orden que las claves DocuSign y sus cabeceras `X-DocuSign-Signature-N`; cuando la lista existe reemplaza la variable singular. Mantener claves TEST y LIVE separadas. La rama Charter conserva su verificación y secreto propios.

Los eventos repetidos son idempotentes y estados anteriores no regresan un documento terminal. Los mensajes cuya firma, cuenta, envelope, destinatario o ámbito no coincide se rechazan. Las banderas TEST/LIVE siguen `false` por defecto; crear o guardar una configuración pausada no habilita el perfil.

Después de configurar variables en el proveedor de infraestructura, refrescar el cache de configuración en un despliegue autorizado. Este cambio local no configuró Render, no activó perfiles ni creó envelopes. La conectividad de API se reporta como `not_checked`; la disponibilidad administrativa refleja validación local, no autenticación remota.

## Límites y almacenamiento

Los PDF nuevos de Empty Legs se guardan en `charter_private` bajo `contracts/empty-legs/{test|live}/...`; las rutas históricas y las rutas de Charter no se reescriben. No se añadió migración: el ámbito sale de la reservación existente y el envelope queda ligado al documento y contrato persistidos. La plantilla SKY GROUP DRAFT y las reservaciones sintéticas siguen fuera del flujo comercial; esta implementación no inicia firma por sí sola.
