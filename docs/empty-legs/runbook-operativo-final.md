# Runbook operativo — Empty Legs (estado local)

**Fecha de verificación:** 23 de diciembre de 2026  
**Entorno comprobado:** repositorios locales y PostgreSQL A1 de pruebas. Render y la cuenta DocuSign remota no se inspeccionaron.  
**Dictamen actual:** NO-GO para recorrido contractual real, firma DocuSign TEST y devoluciones.

Este documento describe el procedimiento de preparación. No autoriza pagos, devoluciones, activación de texto legal, cambios remotos ni uso LIVE.

## 1. DocuSign TEST

### Configuración requerida

El servicio compartido `App\\Servicios\\Contratos\\DocuSignServicio` autentica con JWT y solicita los scopes `signature` e `impersonation`. La integración TEST necesita:

| Variable | Valor/uso esperado |
|---|---|
| `DOCUSIGN_INTEGRATION_KEY` | Integration Key de la aplicación configurada para la cuenta Demo. |
| `DOCUSIGN_USER_ID` | GUID del usuario Demo que actuará como firmante impersonado por JWT. |
| `DOCUSIGN_ACCOUNT_ID` | GUID de la cuenta DocuSign Demo. |
| `DOCUSIGN_PRIVATE_KEY_PATH` | Ruta protegida a la llave RSA privada de la integración. Alternativa: `DOCUSIGN_PRIVATE_KEY` mediante gestor de secretos. |
| `DOCUSIGN_BASE_PATH` | Host REST de Demo, normalmente `https://demo.docusign.net/restapi`. Debe corresponder a la cuenta Demo. |
| `DOCUSIGN_OAUTH_BASE_PATH` | `account-d.docusign.com` para Demo. |
| `DOCUSIGN_WEBHOOK_SECRET` | Secreto HMAC configurado en Connect para la notificación TEST. |
| `APP_FRONTEND_URL` | Origen HTTPS de Vue TEST permitido para retorno embebido. |
| `APP_BACKEND_URL` | Origen HTTPS del backend TEST; el webhook público debe poder alcanzarlo. |
| `DOCUSIGN_RETURN_PATH` | Ruta Vue de retorno. Empty Legs construye `/cliente/empty-legs/contratos` y agrega identificadores de contrato/reservación/documento. |
| `DOCUSIGN_CONNECT_TIMEOUT`, `DOCUSIGN_REQUEST_TIMEOUT` | Opcionales; defaults actuales 10 y 30 segundos. |

Estado local observado en `.env.integration`: Integration Key, User ID, Account ID y ambas fuentes de llave están vacíos; REST/OAuth apuntan a loopback `127.0.0.1:9`; el secreto Connect está ausente. No usar esos valores como una cuenta Demo. No se inspeccionó ni se presupone el estado de Render.

### Procedimiento seguro de configuración

1. Un administrador de DocuSign crea o identifica una aplicación de integración **Demo**, habilita JWT User Consent y comparte Integration Key, User ID y Account ID por el canal corporativo de secretos.
2. En la app de integración se registra una llave RSA. Se instala la llave privada en el secret manager del entorno TEST con permisos de lectura exclusivos para el proceso Laravel; no se pega en tickets, chat, repo, `.env.example` ni logs. Se prefiere `DOCUSIGN_PRIVATE_KEY_PATH` sobre texto inline.
3. Se otorga consentimiento JWT al usuario de integración en la cuenta Demo para scopes `signature` e `impersonation`. Si se usa consentimiento administrativo, debe aprobarlo el administrador autorizado de esa cuenta. Confirmar que JWT devuelve token de Demo sin registrar token ni llave.
4. Configurar los endpoints REST/OAuth de Demo y revisar que la detección estricta de TEST acepte `demo.docusign.net` y `account-d.docusign.com`. Nunca copiar credenciales de producción ni cambiar el guard TEST para que acepte hosts LIVE.
5. Registrar en DocuSign Connect el callback público `POST /api/v1/docusign/webhook`, eventos de cambio de estado del envelope y el mismo secreto HMAC en el gestor de secretos Laravel. Mantener habilitada la validación `X-DocuSign-Signature-1`.
6. Aprobar por separado una plantilla Empty Legs versionada y activarla desde el módulo administrativo. El código exige versión activa coincidente con el documento y anticipo confirmado. Una plantilla Charter no debe reutilizarse ni alterarse para Empty Legs.
7. Con booking TEST sintético autorizado, iniciar firma desde Laravel, firmar dentro de Demo, recibir callback HMAC y comprobar que Laravel valida envelope/firmante, descarga el PDF combinado, lo guarda en almacenamiento privado con SHA-256 y registra el evento. La URL de retorno solo refresca el estado Laravel; no prueba firma por sí misma.

El servicio existente de Charter sigue usando las mismas variables generales de `services.docusign`; por ello una modificación de configuración puede afectarlo. Antes de cambiar secretos compartidos, inventariar el uso Charter del mismo ambiente TEST, coordinar ventana y probar ambos productos con fixtures. No cambiar configuración LIVE.

## 2. Términos y plantilla

Las tablas `empty_leg_terms_versions` y `empty_leg_terms_acceptances` existen en A1. Permanecen sin versión activa ni aceptaciones comerciales. Las versiones son inmutables por flujo y registran hash SHA-256, creador, aprobador, referencia y tiempos UTC. El aprobador debe ser distinto del creador.

Procedimiento cuando exista aprobación empresarial escrita:

1. En **Admin → Empty Legs → Términos y aceptación**, registrar versión y texto completo aprobado como borrador. Revisar el hash y comparar el texto presentado con el documento legal aprobado.
2. Enviar a aprobación; una segunda persona administradora revisa contenido y referencia de aprobación formal (mínimo 8 caracteres).
3. Aprobar solo con referencia verificable. Activar únicamente tras confirmar aprobación legal y comercial. Activar retira la versión activa anterior; conservar aceptación/historial.
4. Consultar lista e historial de aceptación por reservación y verificar versión/hash y hora UTC. Retirar una versión activa solo bajo decisión documentada; la retirada no borra aceptaciones históricas.

Rutas administrativas existentes: `GET/POST /api/v1/admin/empty-leg-terms`, y `POST /{id}/submit`, `/{id}/approve`, `/{id}/activate`, `/{id}/retire`. No llamar estas rutas mientras el texto siga siendo provisional.

## 3. Rechazo, cancelación y devolución controlada

### Comportamiento actual verificado

- Un webhook DocuSign `declined` persiste el rechazo y mantiene bloqueada la liquidación. El cliente puede solicitar cancelación solo en una reservación confirmada, con anticipo Stripe verificado, en el mismo ámbito financiero y sin firma contractual.
- La nueva migración `2026_12_23_140000_create_empty_leg_cancellation_controls` está aplicada únicamente en PostgreSQL A1. Sus dos tablas permanecen vacías. No se creó política activa ni caso comercial.
- Sin política activa, Laravel registra la solicitud en `pending_policy`, sin proponer importe ni crear un reembolso. Con política activa, registra `pending_approval` y calcula el importe desde el pago recibido; aún no envía una devolución.
- El procesamiento exige una referencia administrativa, un actor distinto del solicitante, pago/moneda/ámbito coincidentes y que el LIVE esté habilitado. En esta instalación `EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false`, por lo que una devolución LIVE es rechazada antes de llamar Stripe.
- El reembolso se crea con clave idempotente después de autorizar. Solo la reconciliación Stripe satisfactoria marca el caso cancelado y libera el bloqueo de inventario bajo las protecciones existentes. El fallo o discrepancia pasa a revisión. Una solicitud repetida conserva el mismo caso; los webhooks repetidos no crean otro reembolso.
- `POST /api/v1/admin/empty-leg-payments/{payment}/refunds` no puede usarse para omitir el flujo cuando el contrato fue rechazado.
- Las rutas de casos son `GET /api/v1/admin/empty-leg-cancellations?financial_scope=test|live`, `GET /{id}`, y POST `/{id}/apply-active-policy`, `/{id}/authorize`, `/{id}/decline`. El proveedor autenticado ve solo casos de su empresa y no recibe los importes financieros. El cliente consulta y solicita desde sus rutas protegidas.
- Las políticas se administran mediante `GET/POST /api/v1/admin/empty-leg-refund-policies` y POST `/{id}/submit`, `/{id}/approve`, `/{id}/activate`, `/{id}/retire`. Crear un borrador no cambia comportamiento. Aprobar requiere un administrador distinto del creador. Activar es una acción operativa y debe esperar aprobación empresarial formal de la política.
- El evento de solicitud entra al outbox y se enruta a notificación administrativa. Entrega externa al cliente depende de la configuración del despachador; no hay evidencia de entrega remota en esta revisión.

### Flujo propuesto, pendiente de aprobación

1. El cliente solicita cancelación desde el detalle de su viaje. Se guarda motivo e idempotencia.
2. Con política pendiente, el caso queda en `pending_policy`; el asiento sigue reservado. Con política activa, queda en `pending_approval`.
3. Finanzas revisa contrato, pago recibido, moneda, ámbito y política. Una persona autorizadora distinta registra referencia y autoriza el importe propuesto.
4. Laravel crea un único reembolso TEST y espera confirmación Stripe. El asiento permanece bloqueado mientras está `refund_processing`.
5. Tras confirmación satisfactoria, Laravel cancela y sincroniza/libera el asiento atómicamente. Error o discrepancia queda en `review_required` para gestión administrativa.
6. El proveedor ve estados de contrato, cancelación, devolución y asientos de sus reservaciones, sin importes. El cliente ve estados/importe devuelto confirmados por Laravel. La interfaz no tiene un botón de devolución desde Flutter.

La devolución del 100% del apartado por rechazo antes de firma sigue siendo una propuesta. Las tablas están vacías y no existe política activa. No registrar, aprobar ni activar ese porcentaje hasta recibir autorización empresarial formal.

## 4. Prueba integral y evidencia

La prueba A–J requiere términos y plantilla aprobados/activos, DocuSign Demo configurado con consentimiento JWT, callback HTTPS accesible y Stripe TEST configurado con webhook TEST. La prueba de rechazo/devolución requiere además una política aprobada y el flujo de autorización previa descrito arriba. Hasta completar esos bloqueos, los escenarios visuales del simulador son **fixtures aislados** y no evidencian un viaje, pago, firma ni reembolso persistidos.

## 5. Estado de salida

- **GO de arquitectura local:** existe flujo de casos, aprobación, idempotencia y reconciliación con gateway falso de prueba. La ejecución Stripe comprobada por tests es simulada.
- **NO-GO operativo contractual:** faltan credenciales/cuenta Demo verificadas, consentimiento JWT, Connect, plantilla Empty Legs aprobada/activa y una firma real con webhook.
- **NO-GO de devoluciones operativas:** no hay política aprobada/activa ni caso comercial autorizado. No se ejecutaron cargos ni devoluciones reales.
- **Sin cambios LIVE, migraciones productivas, cargos reales, devoluciones reales, commits, push o despliegues.**
