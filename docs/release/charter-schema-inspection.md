# Inspección productiva de esquema Charter

`charter-production-readonly-inspection.sql` contiene exclusivamente lecturas. No se ejecutó. Solo debe correrse después de autorización independiente, usando un rol de inspección sin permisos de escritura, `psql -X -v ON_ERROR_STOP=1 -f ...`; el script abre `BEGIN READ ONLY`, fija timeouts, devuelve metadatos/definiciones y conteos agregados, y cierra con `COMMIT`.

Para preparar un volcado saneado solo de esquema, primero registrar el servicio de PostgreSQL con TLS verificado y una cuenta de solo lectura en el archivo de servicio/libpq del operador, con permisos `0600`; no poner contraseña en la línea de comandos ni en el historial. Después, desde un equipo autorizado:

```sh
pg_dump "service=charter_readonly" \
  --schema-only --no-owner --no-privileges --schema=public \
  --file=charter-production-schema.sql
```

No incluir `--data-only` ni tablas de datos. El dump de esquema aún puede contener funciones y valores por defecto codificados: revisarlo y sanear literales sensibles antes de compartirlo. Añadir, en un reporte separado, solo versión, filas de `migrations`, conteos agrupados de estado, conteos de duplicados/huérfanos, tamaños agregados y transacciones/bloqueos relevantes; nunca incluir datos de clientes, referencias completas, contratos ni secretos. No conectarse a Render ni ejecutar estos comandos sin autorización posterior.

Para pruebas PHPUnit de integración locales, usar `scripts/testing/run-charter-integration.sh vendor/bin/phpunit ...`; se exige `APP_ENV=testing`, URL API loopback explícita, configuración de base permitida y mocks Stripe/DocuSign. El runner rechaza otros comandos para que la etiqueta de mocks no se aplique a un proceso de red arbitrario. La base por defecto en `.env.testing.example` es SQLite en memoria. Las pruebas PostgreSQL deben usar únicamente los perfiles desechables allowlisted, que además verifican identidad del servidor.
