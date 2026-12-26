# Modal Flutter — resumen propuesto

**Versión asociada:** Empty Legs T&C 1.0 (propuesta no aprobada).  
**Estado:** Texto para revisión. No debe activarse hasta aprobación empresarial y publicación de la versión completa.

## Texto resumido

### Antes de apartar tu lugar

- El anticipo propuesto es el 50% del importe contratado.
- Después de confirmarse el anticipo, podrás consultar y firmar el contrato de tu reservación.
- El saldo restante se habilitará después de que Laravel confirme la firma válida del contrato.
- Si rechazas el contrato antes de firmarlo, podrás solicitar cancelar la reservación. La propuesta contempla devolver el 100% del anticipo; la política y sus plazos están pendientes de aprobación.
- La disponibilidad y operación del vuelo pueden cambiar por condiciones meteorológicas u otras necesidades operativas. Consulta el contrato de tu reservación para las condiciones aprobadas.

**Acciones de interfaz propuestas:** `Leer términos completos`; casilla vacía por defecto `He leído y acepto la versión 1.0 propuesta`; botón de continuar deshabilitado hasta que haya una versión aprobada y el cliente la acepte. No mostrar este texto como vigente mientras siga pendiente.

## Persistencia propuesta de aceptación

Registrar en Laravel, con identificadores y marcas de tiempo del servidor:

- `booking_id` y `user_id` autenticado.
- `terms_version` y estado de publicación/aprobación.
- `terms_content_hash` calculado sobre el contenido publicado.
- `accepted_at` UTC.
- `acceptance_method` y evidencia técnica mínima de la acción explícita.
- `idempotency_key` para evitar duplicar aceptaciones en reintentos.
- Campos de auditoría y revocación/corrección sin sobrescribir la evidencia original.

No guardar datos de tarjeta, secretos, ni inferir aceptación desde una casilla preseleccionada. La validación debe comprobar en backend que la versión está aprobada y vigente y que el usuario pertenece a la reservación.

