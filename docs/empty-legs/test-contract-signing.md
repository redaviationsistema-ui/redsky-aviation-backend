# Empty Legs: contratación aislada en TEST

## Implementación local

La administración existente puede copiar una plantilla a un borrador independiente. El borrador recibe hashes nuevos mediante `EmptyLegContractTemplateRegistry`; la fila fuente permanece inmutable. El flujo conserva envío a aprobación por un administrador y exige aprobación de otro administrador antes de activarlo con `scope=test`. No hay operación que active LIVE desde la pantalla de clonación.

Para la firma TEST se agregó una autorización auditable y expirable por reservación. El backend solo la acepta cuando la reserva continúa clasificada como TEST, Laravel confirma inventario sintético autorizado, la identidad financiera DEMO está verificada, existe una plantilla íntegra activa en TEST y el perfil Empty Legs DocuSign TEST está listo. La autorización queda ligada a la versión de plantilla activa. Una revocación o cambio de versión vuelve a bloquear contratos y nuevas firmas.

El PDF y el contrato generados mantienen `synthetic=true` y `commercially_valid=false`. Esta autorización no mueve dinero ni cambia clasificación financiera. Las operaciones LIVE, el flujo de Charter y la firma comercial de reservas no autorizadas siguen fuera de este camino.

## Rutas administrativas

- `POST /api/v1/admin/empty-leg-contract-templates/{template}/clone` crea un borrador desde el contenido aprobado existente. Recibe `version` y `confirm_authority=true`.
- `GET /api/v1/admin/empty-leg-bookings/{booking}/contract-test-authorization` consulta la autorización de una reserva TEST.
- `POST /api/v1/admin/empty-leg-bookings/{booking}/contract-test-authorizations` autoriza con `reason` y `expires_at` (máximo 30 días).
- `POST /api/v1/admin/empty-leg-bookings/{booking}/contract-test-authorizations/{authorization}/revoke` revoca con motivo.

Las acciones de autorización requieren los permisos financieros `empty_legs.test_contracts.read`, `.authorize` o `.revoke`, además del rol administrador activo. La migración local registra esos permisos y crea la tabla de historial.

## Secuencia operativa después de publicar y migrar

1. En Gestión contractual, copiar la versión fuente 1.0.1 a `1.0.2`, revisar sus datos legales, cláusulas, representante, orden representante-cliente y vista PDF. Guardar el borrador y confirmar que la fuente no cambió.
2. Enviar 1.0.2 a aprobación. Un administrador autorizado distinto debe aprobarla. Luego activar exclusivamente en TEST.
3. Seleccionar una reserva de una cuenta TEST, creada desde aeronave e inventario sintético autorizados. No reclasificar reservas existentes ni usar LIVE para este flujo.
4. Dar al administrador de pruebas los permisos financieros indicados y autorizar esa reserva con motivo específico y vencimiento corto.
5. Confirmar el anticipo en el ambiente DEMO de prueba mediante el flujo financiero TEST ya existente. La autorización contractual no representa ni simula un pago.
6. Generar el PDF desde Documentos del viaje. La respuesta de Laravel debe indicar plantilla activa 1.0.2, PDF íntegro y `commercially_valid=false`.
7. Iniciar la firma por el flujo del representante y luego permitir al cliente firmar cuando el estado de Laravel lo habilite. Connect TEST debe validar HMAC y el estado remoto del envelope. No usar endpoints LIVE.
8. Verificar el PDF firmado y que el estado indique todas las firmas requeridas. La reserva sintética permanece comercialmente inválida; no se liquida mediante pagos LIVE.
9. Revocar la autorización al terminar la prueba.

## Validación local ejecutada

La suite backend dirigida usa PostgreSQL 17 desechable, no A1 ni Render. Incluye clonación, hashes nuevos, fuente inmutable, aprobación por otro administrador, activación solo TEST, autorización/revocación, bloqueo por permisos, rechazo de destino LIVE, generación de PDF TEST y aislamiento de firmas/HMAC/protección financiera. La suite Vue cubre la API y el panel de Gestión contractual. No se creó ningún envelope ni se hicieron llamadas de firma externas.

La migración nueva todavía requiere revisión y ejecución autorizada en Render al publicar. La disponibilidad efectiva de DocuSign DEMO en Render depende de sus variables protegidas y del estado de Connect; no se afirma que se haya creado o verificado remotamente un envelope en esta ejecución local.
