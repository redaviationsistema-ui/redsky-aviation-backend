# Contrato de entorno financiero por aeronave del proveedor

## Consulta

`GET /api/v1/proveedor/aeronaves/{aircraft}/financial-environment`

Requiere `auth.token` y rol `provider`. Solo el propietario autenticado puede consultar su aeronave. Administradores no pueden usar este endpoint; para configuración global se conserva el endpoint administrativo independiente.

La consulta es de solo lectura. No escribe ni cambia `aircraft.is_empty_leg_test`, autorizaciones, publicaciones o switches, y no contacta a Stripe.

## Respuesta 200

```json
{
  "success": true,
  "financial_environment": {
    "aircraft_id": 123,
    "aircraft_scope": "test",
    "aircraft_scope_source": "aircraft.is_empty_leg_test",
    "provider_authorized_scope": "test",
    "provider_test_authorized": true,
    "scope_compatible": true,
    "stripe_mode": "test",
    "product_configuration": {
      "product": "empty_legs",
      "bookings_enabled": true,
      "payments_enabled": true,
      "mode_payments_enabled": true
    },
    "publication_eligibility": {
      "state": "preflight",
      "aircraft_preflight_eligible": true,
      "reason_codes": [],
      "final_route_and_schedule_validation_required": true
    },
    "payments_available": true,
    "stripe": {
      "credentials_compatible": true,
      "webhook_configured": true,
      "connectivity_verified": false,
      "connectivity_check_performed": false
    },
    "unavailable_reasons": []
  }
}
```

`aircraft_scope` procede exclusivamente de `aircraft.is_empty_leg_test`. `provider_authorized_scope` vale `live`, `test` o `test_revoked`. Un avión TEST sin autorización activa devuelve `stripe_mode: null` y pagos no disponibles. Una aeronave LIVE siempre conserva `stripe_mode: live`; si el proveedor está clasificado TEST, `scope_compatible` será false y no se permite caer a otro modo.

`publication_eligibility` es un preflight de aeronave. La publicación real vuelve a validar ruta, horarios, disponibilidad y demás reglas al guardar y publicar el Empty Leg. La disponibilidad de pago se calcula aparte con los switches, Stripe y restricciones de `EmptyLegPaymentService`; no habilita por sí misma la publicación.

`connectivity_verified` permanece false: validar formato de credenciales y configuración de webhook no prueba conectividad ni realiza una llamada a Stripe. No se devuelven claves ni secretos.

## Errores

- `401/403`: token, rol o acceso de proveedor inválido; incluye el caso de administrador.
- `404`: la aeronave no existe o pertenece a otro proveedor.

Las razones financieras se devuelven en `financial_environment.unavailable_reasons`, por ejemplo `test_provider_authorization_inactive`, `stripe_test_secret_required`, `stripe_test_publishable_key_required`, `stripe_webhook_secret_required`, `stripe_webhook_mode_mismatch`, `payment_migrations_missing` o `aircraft_protection_unavailable`.
