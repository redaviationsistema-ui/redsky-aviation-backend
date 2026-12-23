# Fase 5C.5.2D.4A — entorno financiero DEMO/LIVE

## Arquitectura decidida

`FINANCIAL_ENVIRONMENT` (`live` o `demo`) es la selección financiera explícita. No se deriva de `APP_ENV` ni del payload del cliente. En `live` solo se permite Stripe LIVE; en `demo`, solo Stripe TEST. El modo persistido en una reservación/operación existente conserva precedencia en su flujo normal y esta configuración no lo reescribe.

La API administrativa de solo lectura es `GET /api/v1/admin/financial-environment`, protegida por `auth.token`, rol admin y `financial_permissions.read`. Devuelve contexto, productos, banderas de pago, compatibilidad y razones estables de indisponibilidad. Nunca devuelve claves ni secretos.

## Variables

| Variable | Uso |
| --- | --- |
| `FINANCIAL_ENVIRONMENT` | `live` (predeterminado) o `demo`; selección financiera, independiente de `APP_ENV` |
| `FINANCIAL_DEMO_DB_NAME` | Nombre esperado de la base DEMO; requerido para declarar DEMO listo |
| `FINANCIAL_DEMO_DB_HOST` | Host configurado esperado para el servicio DEMO |
| `FINANCIAL_DEMO_DB_SERVER_ADDRESS` | Dirección del servidor confirmada con `inet_server_addr()` |
| `FINANCIAL_DEMO_DB_USERNAME` | Rol PostgreSQL dedicado del servicio DEMO |
| `FINANCIAL_COMMERCIAL_DB_NAMES` | Lista separada por comas de todas las bases comerciales a las que el rol DEMO no debe poder conectarse |
| `FINANCIAL_DEMO_ISOLATION_MARKER` | Marcador de aislamiento que debe coincidir con el singleton de la base |
| `FINANCIAL_DEMO_SYSTEM_ADMIN_USER_ID` | Usuario admin sintético activo que respalda el principal Charter único |
| `FINANCIAL_CHARTER_ENABLED` | Habilita el producto Charter en el resumen |
| `FINANCIAL_EMPTY_LEGS_ENABLED` | Habilita Empty Legs en el resumen |

Stripe conserva los nombres actuales: LIVE usa `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, `STRIPE_WEBHOOK_SECRET` y `STRIPE_WEBHOOK_SECRET_MODE=live`. TEST usa `STRIPE_TEST_SECRET_KEY`, `STRIPE_TEST_PUBLISHABLE_KEY`, `STRIPE_TEST_WEBHOOK_SECRET` y `STRIPE_TEST_WEBHOOK_SECRET_MODE=test`. No hay fallback entre conjuntos.

## Estado de implementación y límite de seguridad

La fase 4A.1 exige PostgreSQL, conexión predeterminada del servicio, host y dirección servidor explícitos, base y usuario esperados, rol sin privilegios administrativos, falta de permiso CONNECT a todas las bases de `FINANCIAL_COMMERCIAL_DB_NAMES` y coincidencia de marcador con `financial_environment_identity`. Si una comprobación falta, DEMO y los pagos de ambos productos quedan indisponibles. El estado solo reporta credenciales como compatibles/no compatibles. El webhook Stripe DEMO verifica identidad primero y solo intenta validar con el secreto TEST. DocuSign se reporta como no configurado en DEMO y rechaza la creación de clientes API.

No se incluye una migración Laravel de esta tabla: el guard A1 exige que todas las migraciones del repositorio estén aplicadas y añadirla haría que A1 se negara a iniciar. Crear esta tabla solo durante el bootstrap de la base DEMO independiente, después de aprobar la infraestructura:

```sql
CREATE TABLE financial_environment_identity (
    singleton smallint PRIMARY KEY DEFAULT 1 CHECK (singleton = 1),
    environment varchar(16) NOT NULL CHECK (environment = 'demo'),
    isolation_marker varchar(128) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO financial_environment_identity (singleton, environment, isolation_marker)
VALUES (1, 'demo', '<mismo marcador aleatorio configurado como FINANCIAL_DEMO_ISOLATION_MARKER>');
```

El rol de runtime DEMO debe poder leer esa fila, sin ser superusuario/rol privilegiado y sin `CONNECT` a la base comercial. No aplicar este SQL en A1 ni producción.

Se implementó la política local: Empty Legs permite a clientes/proveedores activos participar sin filas individuales cuando la identidad DEMO está verificada, y crea registros TEST clasificados por Laravel. Charter usa una única autorización de servicio ligada a un administrador DEMO sintético (requerida por la FK existente), sin filas para cada cliente. El cliente debe aceptar explícitamente un contrato Charter sintético; Empty Legs usa una versión de plantilla sintética. Ambos identifican el documento como no válido comercialmente y no llaman a DocuSign. Los permisos financieros administrativos y las reglas normales de elegibilidad, propiedad, inventario e importes siguen vigentes. DEMO fuerza colas síncronas, correo `array`, broadcast `null` y bloquea Firebase/FCM y outbox externo.

El estado autónomo se mantiene en `false`: A1 no demuestra `financial_environment_identity`, el rol PostgreSQL ni ACL de una segunda base real, y todavía falta verificar allí la suite completa, pagos Stripe simulados en Charter, reembolsos, webhooks, recuperación, concurrencia y ciclo contractual Empty Legs. No activar tráfico ni credenciales hasta terminar esa validación. Los modos persistidos LIVE existentes no se reclasifican.

La tabla de identidad y sus valores solo se crearán en la futura base DEMO durante bootstrap aprobado. La infraestructura DEMO, PostgreSQL, endpoint webhook TEST, secretos TEST, bucket de contratos, fixtures sintéticos y recuperación requieren aprobación antes de aprovisionar o desplegar. Las credenciales y el marcador se configuran fuera del repositorio.

## Contratos para clientes

Flutter conserva `GET /api/v1/client/empty-leg-bookings/{booking}/payment-availability`; el modo procede de `booking.is_test` y, en DEMO, el gateway rechaza todo modo LIVE. Charter `GET /api/v1/cliente/reservas/{reservation}/payment-availability` devuelve `payment_mode`, `payments_enabled`, `payments_available`, `stripe_key_present`, `stripe_publishable_key`, `actions.full.amount_minor` y `unavailable_reasons`; por ahora el servicio Charter expone pago total, no anticipos ni saldo parciales. Ningún cliente puede seleccionar Stripe mode.

Vue puede consumir el endpoint administrativo nuevo. Sus capacidades financieras actuales siguen siendo autoridad solo para mostrar interfaz; el backend vuelve a autorizar cada operación sensible. No se implementó ningún endpoint para cambiar modos de reservaciones.

## Resultado de fase

GO para integrar Vue con la consulta administrativa y para continuar pruebas automatizadas simuladas. NO-GO para declarar pagos autónomos listos, cambiar Flutter para asumir pagos disponibles, aprovisionar o desplegar. Los contratos API están preparados, pero su disponibilidad efectiva sigue cerrada hasta la validación en PostgreSQL DEMO independiente. LIVE conserva sus controles y ámbitos históricos.

## Runbook de infraestructura futura (no ejecutar en esta fase)

1. Aprobar un servicio web Laravel DEMO y PostgreSQL separados del servicio comercial, con región y red privada aprobadas. No reutilizar la instancia A1. Un worker separado debe usar el mismo contexto DEMO.
2. Aprovisionar PostgreSQL DEMO con rol dedicado sin superuser/createdb/createrole/bypassrls y sin CONNECT a ninguna base en `FINANCIAL_COMMERCIAL_DB_NAMES`. Confirmar `current_database()`, `current_user`, `inet_server_addr()` y ACL antes de cargar datos.
3. Configurar el backend con `FINANCIAL_ENVIRONMENT=demo`; apuntar `DB_*` predeterminado a DEMO; cargar `FINANCIAL_DEMO_DB_*`, `FINANCIAL_COMMERCIAL_DB_NAMES` y un marcador aleatorio en el servicio y en la tabla identidad. Configurar solo secretos Stripe TEST y el endpoint `POST /api/v1/webhooks/stripe`. No copiar credenciales LIVE.
4. Configurar almacenamiento privado, logs y cache exclusivos. El código fuerza cola síncrona, mailer array y broadcaster nulo; mantener push apagado. Charter/Empty Legs generan evidencia contractual sintética local y DocuSign permanece bloqueado.
5. Tras aprobación, aplicar migraciones únicamente en la base DEMO, insertar marcador y preparar fixtures sintéticos con identificadores y correos reservados. Ejecutar pruebas de aislamiento y flujo integral; no cargar dumps comerciales.
6. Para recuperación, restaurar snapshots solo a una base DEMO nueva/aislada, regenerar marcador y credenciales TEST, verificar host/base/rol/ACL y correr de nuevo pruebas antes de habilitar tráfico.

El número de servicios y la instancia PostgreSQL generan costo adicional; no se estimó proveedor, región, tamaños ni precios en esta fase. URL futura del API: host dedicado del servicio DEMO más `/api/v1`; URL webhook: host DEMO más `/api/v1/webhooks/stripe`. Requiere aprobación antes de seleccionar proveedor o costo.

Después de crear en DEMO al usuario administrador sintético activo y aplicar las migraciones aprobadas, configurar `FINANCIAL_DEMO_SYSTEM_ADMIN_USER_ID` con su ID e insertar una única autorización Charter de servicio:

```sql
INSERT INTO charter_test_payment_authorizations
    (user_id, authorized_by, active, reason, authorized_at, created_at, updated_at)
VALUES
    (<demo_admin_id>, <demo_admin_id>, true, 'verified_demo_environment_system_principal', now(), now(), now());
```

El ID principal no se usa como permiso administrativo financiero. Cada operación TEST lo referencia para cumplir la FK y mantener trazabilidad. La tabla no recibe autorizaciones por cliente; la identidad del servicio y el alcance sintético se validan antes de reservar modo TEST. La ruta administrativa impide revocar ese principal en DEMO.
