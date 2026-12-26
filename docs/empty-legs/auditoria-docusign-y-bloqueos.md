# Auditoría de DocuSign y bloqueos — Empty Legs

**Fecha:** 23 de diciembre de 2026  
**Alcance:** repositorio Laravel local y configuración local sintética. Render no fue consultado: en esta sesión no hay un conector autorizado para inspeccionar su configuración.

## Integración Charter existente

`App\Servicios\Contratos\DocuSignServicio` implementa autenticación JWT, creación/consulta de envelopes, generación de URL de firma embebida, verificación del estado `completed`, validación de firmante y descarga del PDF combinado. `ReservaControlador` expone el inicio de firma embebida para Charter. `DocuSignWebhookControlador` valida la firma HMAC y reconcilia contratos Charter, persiste estado/evidencia y recupera el documento firmado.

La arquitectura de plantillas sí separa productos: Charter usa su servicio/contrato existente y Empty Legs tiene `EmptyLegContractTemplate`, `EmptyLegContractTemplateRegistry`, rutas administrativas de plantillas y estados/versionado propios. Se encontró la tabla, pero la inspección local de A1 previa a las migraciones autorizadas no encontró plantilla Empty Legs activa. La propuesta para Empty Legs no se cargó como activa.

Empty Legs ahora tiene `POST /api/v1/client/empty-leg-bookings/{booking}/contract/signature`. La ruta aplica propiedad/autorización del cliente y throttling; el servicio requiere anticipo, plantilla activa cuya versión coincida con el documento y endpoint DocuSign TEST. Persiste el envelope en el documento versionado, usa un transaction ID estable, y genera recipient view solo con la identidad de Laravel. El botón `actions.sign` solo aparece cuando Laravel puede habilitar esa acción.

El webhook HMAC compartido primero busca el envelope en `empty_leg_contract_documents`; procesa el documento y la reservación asociados desde la base, verifica en DocuSign estado/firmante/clientUserId, registra el PDF firmado en el espacio privado de Empty Legs y audita los cambios. Los eventos `declined` se registran como rechazo. Si no coincide una asociación Empty Legs, continúa por la rama Charter existente. Las pruebas locales de integración real DocuSign no se realizaron: faltan credenciales TEST y no hay plantilla activa, así que el camino permanece cerrado.

## Variables documentadas por el código

Presencia evaluada únicamente en `.env.integration`; no se imprimió ningún valor. “Render: sin verificar” significa que no se consultó Render, no que la variable esté ausente allí.

| Variable | Propósito | Local sintético | Entorno / siguiente acción |
|---|---|---:|---|
| `DOCUSIGN_INTEGRATION_KEY` | Identificador de integración JWT | Vacío | TEST/LIVE sin determinar en Render; configurar una integración TEST aprobada |
| `DOCUSIGN_USER_ID` | Usuario DocuSign para JWT | Vacío | TEST/LIVE sin determinar; identificar usuario de integración TEST |
| `DOCUSIGN_ACCOUNT_ID` | Cuenta DocuSign | Vacío | TEST/LIVE sin determinar; validar cuenta TEST |
| `DOCUSIGN_BASE_PATH` | API REST | Presente, loopback `127.0.0.1:9` | Mock local; no es conexión TEST |
| `DOCUSIGN_OAUTH_BASE_PATH` | Host OAuth | Presente | No se divulga el valor; falta demostrar entorno demo |
| `DOCUSIGN_PRIVATE_KEY` | Llave JWT inline | Vacío | No compartir; configurar por mecanismo de secretos |
| `DOCUSIGN_PRIVATE_KEY_PATH` | Ruta local de llave JWT | Vacío | No hay llave local configurada |
| `DOCUSIGN_CONNECT_TIMEOUT` | Tiempo de conexión | Ausente (usa default de código) | Opcional; revisar valores de operación aprobados |
| `DOCUSIGN_REQUEST_TIMEOUT` | Tiempo de solicitud | Ausente (usa default de código) | Opcional; revisar valores de operación aprobados |
| `APP_FRONTEND_URL` / `FRONTEND_URL` | URL de retorno al frontend | Ambas ausentes | Configurar destino de retorno TEST permitido |
| `APP_BACKEND_URL` / `APP_URL` | URL base de callback/backend | `APP_URL` presente | Render sin verificar; asegurar URL correspondiente al backend TEST |
| `DOCUSIGN_RETURN_PATH` | Ruta de regreso | Ausente (usa default de código) | Configurar ruta autorizada para Empty Legs |
| `DOCUSIGN_WEBHOOK_SECRET` | Validación HMAC de Connect | Ausente | Configurar secreto TEST por canal seguro y comprobar webhook |

El cliente DocuSign solo puede declararse TEST cuando la base API y el host OAuth corresponden al entorno demo y la cuenta/credenciales son de TEST. Las credenciales no se imprimen ni se almacenan en documentación.

## Bloqueos y orden recomendado

1. Aprobar legalmente T&C y plantilla Empty Legs; publicar una versión inmutable y con hash.
2. Configurar DocuSign TEST en un canal autorizado; verificar JWT, cuenta demo, callback y webhook firmado sin activar LIVE.
3. Configurar las credenciales DocuSign TEST por canal autorizado; el base path actual es loopback y las credenciales locales están vacías.
4. Aprobar la plantilla Empty Legs, activarla con versionado inmutable y confirmar que sus términos están aprobados.
5. Ejecutar una firma DocuSign TEST real y verificar webhook, firmante, documento, rechazo, duplicados y liquidación posterior en A1.
6. Obtener aprobación independiente antes de activar cualquier devolución; no existe política aprobada ni automatismo autorizado.

## Estado operativo

**NO-GO para firma o lanzamiento contractual Empty Legs:** la ruta y el ciclo de código están implementados, pero falta plantilla aprobada y activa, configuración TEST verificable y recorrido de firma real.  
**NO-GO para devolución automática:** política de devolución pendiente de aprobación.  
**No se activó DocuSign LIVE ni se enviaron documentos reales.**

