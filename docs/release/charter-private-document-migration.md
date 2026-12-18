# Charter: traslado futuro de documentos privados

Este procedimiento es preparatorio y no se ha ejecutado sobre archivos productivos.

1. Pausar regeneración de contratos mientras se captura un inventario por cada instancia Laravel que aún tenga filesystem efímero.
2. Exportar solo paths existentes en `reservation_contracts.contract_pdf_path` / `signed_pdf_path` y filas `charter_manual_payment_receipts` / `charter_refunds` con evidencia. No exportar nombres, referencias ni contenido a logs.
3. Leer cada objeto del disco origen y calcular SHA-256 localmente. Crear un manifiesto cifrado con tabla/id/path/disk/size/hash; guardar el manifiesto fuera del bucket privado y con acceso restringido.
4. Copiar a `charter_private` conservando la ruta relativa. Usar `put` solo si el destino no existe; si ya existe, comparar SHA-256 y detener si no coincide. Nunca reemplazar PDFs firmados.
5. Leer el objeto de destino desde una sesión/instancia Laravel distinta y comparar tamaño y SHA-256. Probar el endpoint autenticado de descarga con usuarios autorizados y no autorizados.
6. Para recibos y reembolsos, actualizar `evidence_disk` a `charter_private` solo después de comparar los hashes de cada fila copiada y revisar los conteos antes/después. Los contratos no tienen columna de disco: sus paths se conservan y la lectura prioriza el nuevo disco, con fallback al origen histórico.
7. Mantener origen y copia hasta verificar todos los hashes y un respaldo independiente. La aplicación mantiene fallback de lectura para los discos históricos `local` y `private`.
8. Solo después de cotejar el manifiesto puede retirarse el origen mediante un procedimiento independiente, con autorización expresa y conservación conforme a la política legal.

El almacenamiento de objetos debe ser un bucket dedicado a Charter, privado, con bloqueo de acceso público, cifrado en reposo, versionado o retención habilitada, permisos IAM mínimos y sin URLs públicas. No reutilizar `AWS_BUCKET`, porque está configurado para imágenes con URL pública. Configurar `CHARTER_PRIVATE_STORAGE_DRIVER=s3`, `CHARTER_PRIVATE_S3_BUCKET`, `CHARTER_PRIVATE_S3_ACCESS_KEY_ID`, `CHARTER_PRIVATE_S3_SECRET_ACCESS_KEY` y `CHARTER_PRIVATE_S3_REGION`; `CHARTER_PRIVATE_S3_ENDPOINT` y `CHARTER_PRIVATE_S3_USE_PATH_STYLE_ENDPOINT` son opcionales según el proveedor. En desarrollo el valor seguro por defecto es `local`, aislado en `storage/app/charter-private`.
