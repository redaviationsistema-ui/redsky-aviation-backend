<?php

namespace App\Servicios\Contratos;

use DocuSign\eSign\Api\EnvelopesApi;
use DocuSign\eSign\Client\ApiClient;
use DocuSign\eSign\Client\ApiException;
use DocuSign\eSign\Configuration;
use DocuSign\eSign\Model\Document;
use DocuSign\eSign\Model\DateSigned;
use DocuSign\eSign\Model\EnvelopeDefinition;
use DocuSign\eSign\Model\Envelope;
use DocuSign\eSign\Model\RecipientViewRequest;
use DocuSign\eSign\Model\Recipients;
use DocuSign\eSign\Model\SignHere;
use DocuSign\eSign\Model\Signer;
use DocuSign\eSign\Model\Tabs;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DocuSignServicio
{
    private ?ApiClient $apiClient = null;

    public function __construct(private readonly string $configurationPath = 'services.docusign') {}

    public function estaConfigurado(): bool
    {
        if ($this->configurationPath === 'services.docusign' && config('financial_environment.environment') === 'demo') {
            return false;
        }

        $diagnostics = $this->configurationDiagnostics();

        return $diagnostics['ok'] && (! $this->isScopedProfile() || (bool) $this->setting('enabled', false));
    }

    /** Empty Legs may use only the DocuSign developer account. */
    public function estaConfiguradoParaTest(): bool
    {
        $apiHost = strtolower((string) parse_url((string) $this->setting('base_path'), PHP_URL_HOST));
        $oauthHost = strtolower(trim((string) $this->setting('oauth_base_path')));

        return $this->estaConfigurado()
            && $apiHost === 'demo.docusign.net'
            && $oauthHost === 'account-d.docusign.com';
    }

    public function estaConfiguradoParaLive(): bool
    {
        $apiHost = strtolower((string) parse_url((string) $this->setting('base_path'), PHP_URL_HOST));
        $oauthHost = strtolower(trim((string) $this->setting('oauth_base_path')));

        return $this->isScopedProfile()
            && $this->estaConfigurado()
            && $apiHost !== ''
            && ! str_contains($apiHost, 'demo')
            && $oauthHost === 'account.docusign.com';
    }

    public function withConfigurationPath(string $configurationPath): self
    {
        return new self($configurationPath);
    }

    public function configurationDiagnostics(): array
    {
        $privateKeySource = $this->privateKeySource();
        $privateKey = $this->resolvePrivateKeyContents(throwIfMissing: false);
        $privateKeyValidationError = $privateKey === null
            ? $this->detectInvalidPrivateKeyError()
            : $this->validatePrivateKey($privateKey);

        $checks = [
            'integration_key' => filled($this->setting('integration_key')),
            'user_id' => filled($this->setting('user_id')),
            'account_id' => filled($this->setting('account_id')),
            'base_path' => filled($this->setting('base_path')),
            'oauth_base_path' => filled($this->setting('oauth_base_path')),
            'private_key' => $privateKey !== null && $privateKeyValidationError === null,
        ];

        $missing = collect($checks)
            ->filter(fn (bool $value) => $value === false)
            ->keys()
            ->values()
            ->all();

        $result = [
            'ok' => empty($missing),
            'checks' => $checks,
            'missing' => $missing,
            'private_key_source' => $privateKeySource,
            'private_key_path' => $this->resolvePrivateKeyPath(),
            'private_key_path_exists' => ($path = $this->resolvePrivateKeyPath()) !== '' && is_file($path),
            'private_key_valid' => $privateKey !== null && $privateKeyValidationError === null,
            'private_key_error' => $privateKeyValidationError,
            'base_path' => (string) $this->setting('base_path'),
            'oauth_base_path' => (string) $this->setting('oauth_base_path'),
            'frontend_url' => (string) $this->setting('frontend_url'),
            'return_path' => (string) $this->setting('return_path'),
        ];
        if ($this->isScopedProfile()) {
            $result['enabled'] = (bool) $this->setting('enabled', false);
            $result['webhook_configured'] = filled($this->setting('webhook_secret'));
            $result['environment_compatible'] = $this->profileEnvironmentCompatible();
        }

        return $result;
    }

    public function buildConfigurationErrorMessage(): string
    {
        $diagnostics = $this->configurationDiagnostics();

        if ($diagnostics['ok'] && ($diagnostics['enabled'] ?? true) && ($diagnostics['environment_compatible'] ?? true)) {
            return 'DocuSign esta configurado correctamente.';
        }

        $prefix = $this->configurationPath === 'services.docusign' ? 'DOCUSIGN' : strtoupper(str_replace('.', '_', str_replace('services.', '', $this->configurationPath)));
        $labels = [
            'integration_key' => $prefix.'_INTEGRATION_KEY',
            'user_id' => $prefix.'_USER_ID',
            'account_id' => $prefix.'_ACCOUNT_ID',
            'base_path' => $prefix.'_BASE_PATH',
            'oauth_base_path' => $prefix.'_OAUTH_BASE_PATH',
            'private_key' => $prefix.'_PRIVATE_KEY o '.$prefix.'_PRIVATE_KEY_PATH',
        ];

        $missing = array_map(
            fn (string $key) => $labels[$key] ?? $key,
            $diagnostics['missing']
        );
        if (! ($diagnostics['enabled'] ?? true)) $missing[] = $prefix.'_ENABLED=false';
        if (! ($diagnostics['environment_compatible'] ?? true)) $missing[] = $prefix.'_HOST_ENVIRONMENT_MISMATCH';

        $message = 'DocuSign no esta configurado correctamente. Faltan o son invalidos: '.implode(', ', $missing).'.';

        if (! empty($diagnostics['private_key_error'])) {
            $message .= ' Error de llave privada: '.$diagnostics['private_key_error'];
        }

        return $message;
    }

    public function buildRuntimeErrorMessage(Throwable $exception): string
    {
        $details = $this->runtimeDiagnosticsFromException($exception);

        if (! empty($details['friendly_message'])) {
            return (string) $details['friendly_message'];
        }

        return 'DocuSign fallo al autenticarse o procesar la solicitud: '.$exception->getMessage();
    }

    public function runtimeDiagnosticsFromException(Throwable $exception): array
    {
        $payload = [];
        $errorCode = null;
        $errorDescription = null;
        $rawBody = null;
        $httpCode = method_exists($exception, 'getCode') ? $exception->getCode() : null;

        if ($exception instanceof ApiException) {
            $rawBody = $exception->getResponseBody();

            if (is_object($rawBody) || is_array($rawBody)) {
                $payload = json_decode(json_encode($rawBody), true) ?: [];
            } elseif (is_string($rawBody) && trim($rawBody) !== '') {
                $decoded = json_decode($rawBody, true);
                $payload = is_array($decoded) ? $decoded : ['raw' => $rawBody];
            }
        }

        $errorCode = data_get($payload, 'error')
            ?? data_get($payload, 'errorCode')
            ?? data_get($payload, 'code');
        $errorDescription = data_get($payload, 'error_description')
            ?? data_get($payload, 'message')
            ?? data_get($payload, 'raw');

        $friendlyMessage = match ((string) $errorCode) {
            'consent_required' => 'DocuSign rechazo el JWT porque falta otorgar consentimiento a la integracion.',
            'invalid_grant' => 'DocuSign rechazo el JWT por grant invalido. Revisa user ID, integration key y llave privada.',
            'user_not_found' => 'DocuSign no encontro el usuario configurado en DOCUSIGN_USER_ID.',
            'unauthorized_client' => 'La integracion de DocuSign no esta autorizada para usar este flujo JWT.',
            default => null,
        };

        return [
            'http_code' => $httpCode,
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'error_code' => $errorCode,
            'error_description' => $errorDescription,
            'friendly_message' => $friendlyMessage,
            'response_payload' => $payload,
        ];
    }

    public function crearEnvelopeParaFirmaEmbebida(
        string $pdfAbsolutePath,
        string $signerName,
        string $signerEmail,
        string $clientUserId,
        ?string $transactionId = null,
        string $documentName = 'Contrato de Servicio Aereo',
        string $signatureAnchor = '/sig_cliente/',
        string $emailSubject = 'Firma de contrato de servicio aereo',
    ): string {
        Log::info('DOCUSIGN 5 - Preparando envelope', [
            'pdf_path' => $pdfAbsolutePath,
            'pdf_exists' => is_file($pdfAbsolutePath),
            'pdf_size_bytes' => is_file($pdfAbsolutePath) ? filesize($pdfAbsolutePath) : null,
            'signer_email' => $signerEmail,
            'client_user_id' => $clientUserId,
        ]);

        $apiClient = $this->getApiClient();
        $envelopesApi = new EnvelopesApi($apiClient);

        $document = new Document([
            'document_base64' => base64_encode((string) file_get_contents($pdfAbsolutePath)),
            'name' => $documentName,
            'file_extension' => 'pdf',
            'document_id' => '1',
        ]);

        $signHere = new SignHere([
            'document_id' => '1',
            'recipient_id' => '1',
            'anchor_string' => $signatureAnchor,
            'anchor_units' => 'pixels',
            'anchor_x_offset' => '0',
            'anchor_y_offset' => '0',
        ]);

        $signer = new Signer([
            'email' => $signerEmail,
            'name' => $signerName,
            'recipient_id' => '1',
            'routing_order' => '1',
            'client_user_id' => $clientUserId,
            'tabs' => new Tabs([
                'sign_here_tabs' => [$signHere],
            ]),
        ]);

        $envelope = new EnvelopeDefinition([
            'email_subject' => $emailSubject,
            'documents' => [$document],
            'recipients' => new Recipients([
                'signers' => [$signer],
            ]),
            'status' => 'sent',
            'transaction_id' => $transactionId,
        ]);

        $result = $envelopesApi->createEnvelope($this->accountId(), $envelope);

        Log::info('DOCUSIGN 6 - Envelope creado', [
            'envelope_id' => (string) $result->getEnvelopeId(),
        ]);

        return (string) $result->getEnvelopeId();
    }

    /** Empty Legs only: recipient identities and order come from a locked contract snapshot. */
    public function crearEnvelopeEmptyLegs(string $pdfAbsolutePath, array $signers, ?string $transactionId, string $documentName): string
    {
        abort_unless(is_file($pdfAbsolutePath) && str_starts_with((string) file_get_contents($pdfAbsolutePath), '%PDF-'), 409, 'empty_leg_pdf_invalid');
        $signers = $this->validarManifestFirmantesEmptyLegs($signers);

        $document = new Document([
            'document_base64' => base64_encode((string) file_get_contents($pdfAbsolutePath)),
            'name' => $documentName,
            'file_extension' => 'pdf',
            'document_id' => '1',
        ]);
        $recipients = [];
        foreach ($signers as $signerData) {
            $recipientId = (string) ($signerData['recipient_id'] ?? '');
            $role = (string) ($signerData['role'] ?? '');
            $signHere = new SignHere([
                'document_id' => '1', 'recipient_id' => $recipientId,
                'anchor_string' => (string) ($signerData['anchor'] ?? ''), 'anchor_units' => 'pixels',
                'anchor_x_offset' => '0', 'anchor_y_offset' => '0',
            ]);
            $dateSigned = new DateSigned([
                'document_id' => '1', 'recipient_id' => $recipientId,
                'anchor_string' => (string) ($signerData['date_anchor'] ?? ''), 'anchor_units' => 'pixels',
                'anchor_x_offset' => '0', 'anchor_y_offset' => '0',
            ]);
            $signer = new Signer([
                'email' => (string) $signerData['email'], 'name' => (string) $signerData['name'],
                'recipient_id' => $recipientId, 'routing_order' => (string) ($signerData['routing_order'] ?? $recipientId),
                'client_user_id' => ($signerData['embedded'] ?? false) ? (string) $signerData['user_id'] : null,
                'tabs' => new Tabs(['sign_here_tabs' => [$signHere], 'date_signed_tabs' => [$dateSigned]]),
            ]);
            $recipients[] = $signer;
        }

        $envelope = new EnvelopeDefinition([
            'email_subject' => 'Firma de contrato Empty Legs · SKY GROUP LLC',
            'documents' => [$document],
            'recipients' => new Recipients(['signers' => $recipients]),
            'status' => 'sent', 'transaction_id' => $transactionId,
        ]);
        $result = (new EnvelopesApi($this->getApiClient()))->createEnvelope($this->accountId(), $envelope);

        return (string) $result->getEnvelopeId();
    }

    /** Pure validation used before any DocuSign call and by isolated tests. */
    public function validarManifestFirmantesEmptyLegs(array $signers): array
    {
        abort_unless(count($signers) === 2, 409, 'empty_leg_signer_manifest_invalid');
        $roles = array_column($signers, 'role');
        sort($roles);
        $recipientIds = array_map(fn ($signer) => (string) ($signer['recipient_id'] ?? ''), $signers);
        $orders = array_map(fn ($signer) => (string) ($signer['routing_order'] ?? ''), $signers);
        sort($recipientIds); sort($orders);
        abort_unless($roles === ['client', 'representative'] && $recipientIds === ['1', '2'] && $orders === ['1', '2'], 409, 'empty_leg_signer_manifest_invalid');
        foreach ($signers as $signer) {
            $role = (string) ($signer['role'] ?? '');
            $anchor = $role === 'client' ? '/sig_empty_leg_client/' : '/sig_empty_leg_representative/';
            $dateAnchor = $role === 'client' ? '/date_empty_leg_client/' : '/date_empty_leg_representative/';
            abort_unless(in_array((string) ($signer['recipient_id'] ?? ''), ['1', '2'], true)
                && filled($signer['name'] ?? null) && filter_var($signer['email'] ?? null, FILTER_VALIDATE_EMAIL)
                && (int) ($signer['user_id'] ?? 0) > 0
                && ($signer['anchor'] ?? null) === $anchor && ($signer['date_anchor'] ?? null) === $dateAnchor
                && (bool) ($signer['embedded'] ?? false) === ($role === 'client'), 409, 'empty_leg_signer_manifest_invalid');
        }

        return $signers;
    }

    public function crearRecipientView(
        string $envelopeId,
        string $signerName,
        string $signerEmail,
        string $clientUserId,
        string $returnUrl,
        string $recipientId = '1'
    ): string {
        Log::info('DOCUSIGN 7 - Preparando recipient view', [
            'envelope_id' => $envelopeId,
            'return_url' => $returnUrl,
            'signer_email' => $signerEmail,
        ]);

        $apiClient = $this->getApiClient();
        $envelopesApi = new EnvelopesApi($apiClient);

        $viewRequest = new RecipientViewRequest([
            'return_url' => $returnUrl,
            'authentication_method' => 'none',
            'email' => $signerEmail,
            'user_name' => $signerName,
            'client_user_id' => $clientUserId,
            'recipient_id' => $recipientId,
        ]);

        $result = $envelopesApi->createRecipientView($this->accountId(), $envelopeId, $viewRequest);

        Log::info('DOCUSIGN 8 - Recipient view creado', [
            'envelope_id' => $envelopeId,
        ]);

        return (string) $result->getUrl();
    }

    public function obtenerEstadoEnvelope(string $envelopeId): string
    {
        $apiClient = $this->getApiClient();
        $envelopesApi = new EnvelopesApi($apiClient);
        $envelope = $envelopesApi->getEnvelope($this->accountId(), $envelopeId);

        return Str::lower((string) $envelope->getStatus());
    }

    public function verificarEnvelopeCompletado(string $envelopeId, string $expectedSignerEmail, string $clientUserId): bool
    {
        $apiClient = $this->getApiClient();
        $envelopesApi = new EnvelopesApi($apiClient);
        $envelope = $envelopesApi->getEnvelope($this->accountId(), $envelopeId);
        if (Str::lower((string) $envelope->getStatus()) !== 'completed') {
            return false;
        }

        $recipients = $envelopesApi->listRecipients($this->accountId(), $envelopeId);
        $signers = method_exists($recipients, 'getSigners') ? (array) $recipients->getSigners() : [];
        if ($signers === []) {
            return false;
        }

        $expectedEmail = Str::lower(trim($expectedSignerEmail));
        $expectedClientUserId = trim($clientUserId);
        $matchingSigner = false;
        foreach ($signers as $signer) {
            $email = Str::lower(trim((string) (method_exists($signer, 'getEmail') ? $signer->getEmail() : '')));
            $status = Str::lower(trim((string) (method_exists($signer, 'getStatus') ? $signer->getStatus() : '')));
            $signerClientUserId = trim((string) (method_exists($signer, 'getClientUserId') ? $signer->getClientUserId() : ''));
            if ($status !== 'completed') {
                return false;
            }
            if ($email === $expectedEmail && $signerClientUserId === $expectedClientUserId) {
                $matchingSigner = true;
            }
        }

        return $matchingSigner;
    }

    /** Confirms the exact recipients frozen in the Empty Legs document snapshot. */
    public function verificarEnvelopeEmptyLegsCompletado(string $envelopeId, array $expectedSigners): bool
    {
        $api = new EnvelopesApi($this->getApiClient());
        if (Str::lower((string) $api->getEnvelope($this->accountId(), $envelopeId)->getStatus()) !== 'completed') return false;
        $response = $api->listRecipients($this->accountId(), $envelopeId);
        $actual = method_exists($response, 'getSigners') ? (array) $response->getSigners() : [];
        if (count($actual) !== count($expectedSigners) || $actual === []) return false;
        foreach ($expectedSigners as $expected) {
            $match = null;
            foreach ($actual as $recipient) {
                if ((string) $recipient->getRecipientId() === (string) ($expected['recipient_id'] ?? '')) { $match = $recipient; break; }
            }
            if (! $match
                || Str::lower(trim((string) $match->getEmail())) !== Str::lower(trim((string) ($expected['email'] ?? '')))
                || Str::lower(trim((string) $match->getStatus())) !== 'completed'
                || (($expected['embedded'] ?? false) && trim((string) $match->getClientUserId()) !== (string) ($expected['user_id'] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, array{recipient_id:string,status:string}> */
    public function estadosDestinatariosEmptyLegs(string $envelopeId): array
    {
        $response = (new EnvelopesApi($this->getApiClient()))->listRecipients($this->accountId(), $envelopeId);
        $signers = method_exists($response, 'getSigners') ? (array) $response->getSigners() : [];

        return array_map(fn ($signer) => [
            'recipient_id' => (string) $signer->getRecipientId(),
            'status' => Str::lower(trim((string) $signer->getStatus())) ?: 'unknown',
        ], $signers);
    }

    public function descargarPdfCombinado(string $envelopeId): string
    {
        $apiClient = $this->getApiClient();
        $envelopesApi = new EnvelopesApi($apiClient);
        $document = $envelopesApi->getDocument($this->accountId(), 'combined', $envelopeId);

        if (is_string($document)) {
            return $document;
        }

        if (is_resource($document)) {
            return (string) stream_get_contents($document);
        }

        if (is_object($document) && method_exists($document, 'getContents')) {
            return (string) $document->getContents();
        }

        if (is_object($document) && method_exists($document, 'getPathname')) {
            return (string) file_get_contents($document->getPathname());
        }

        throw new RuntimeException('No fue posible descargar el PDF firmado desde DocuSign.');
    }

    /** Read only: fetch the live envelope status, recipient states and contract document hash. */
    public function inspeccionarEnvelopeCharter(
        string $envelopeId,
        bool $includeDocumentBytes = false,
        bool $includeDocumentHash = true,
    ): array
    {
        $api = new EnvelopesApi($this->getApiClient());
        $envelope = $api->getEnvelope($this->accountId(), $envelopeId);
        $recipientResponse = $api->listRecipients($this->accountId(), $envelopeId);
        $recipients = method_exists($recipientResponse, 'getSigners') ? (array) $recipientResponse->getSigners() : [];
        $documentResponse = $api->listDocuments($this->accountId(), $envelopeId);
        $documents = method_exists($documentResponse, 'getEnvelopeDocuments')
            ? (array) $documentResponse->getEnvelopeDocuments() : [];
        $contractDocument = null;
        foreach ($documents as $document) {
            $documentId = trim((string) ($document->getDocumentId() ?? ''));
            $type = strtolower(trim((string) ($document->getType() ?? '')));
            if ($documentId === '1' || ($documentId !== '' && ! in_array($type, ['summary', 'certificate'], true))) {
                $contractDocument = $document;
                break;
            }
        }

        $documentHash = null;
        $documentBytes = null;
        $documentId = trim((string) ($contractDocument?->getDocumentId() ?? ''));
        if ($documentId !== '' && $includeDocumentHash) {
            $documentBytes = $this->documentBytes($api->getDocument($this->accountId(), $documentId, $envelopeId));
            if ($documentBytes !== '' && str_starts_with($documentBytes, '%PDF-')) {
                $documentHash = hash('sha256', $documentBytes);
            } else {
                $documentBytes = null;
            }
        }

        return [
            'envelope_id' => $envelopeId,
            'status' => Str::lower(trim((string) $envelope->getStatus())) ?: 'unknown',
            'created_at' => method_exists($envelope, 'getCreatedDateTime') ? $envelope->getCreatedDateTime() : null,
            'status_changed_at' => method_exists($envelope, 'getStatusChangedDateTime') ? $envelope->getStatusChangedDateTime() : null,
            'recipients' => array_map(fn ($recipient) => [
                'recipient_id' => (string) ($recipient->getRecipientId() ?? ''),
                'status' => Str::lower(trim((string) ($recipient->getStatus() ?? ''))) ?: 'unknown',
            ], $recipients),
            'document' => $contractDocument ? [
                'document_id' => $documentId,
                'name' => (string) ($contractDocument->getName() ?? ''),
                'type' => (string) ($contractDocument->getType() ?? ''),
                'sha256' => $documentHash,
                ...($includeDocumentBytes && is_string($documentBytes) ? ['content' => $documentBytes] : []),
            ] : null,
        ];
    }

    /** Void one identified Charter envelope after the caller has recorded explicit admin confirmation. */
    public function cancelarEnvelopeCharter(string $envelopeId, string $reason): array
    {
        $api = new EnvelopesApi($this->getApiClient());
        $result = $api->update($this->accountId(), $envelopeId, new Envelope([
            'status' => 'voided',
            'voided_reason' => mb_substr(trim($reason), 0, 500),
        ]));

        return [
            'envelope_id' => $envelopeId,
            'status' => 'voided',
            'status_changed_at' => method_exists($result, 'getStatusChangedDateTime') ? $result->getStatusChangedDateTime() : null,
        ];
    }

    public function descargarDocumentoEnvelopeCharter(string $envelopeId, string $documentId = '1'): string
    {
        $api = new EnvelopesApi($this->getApiClient());
        $bytes = $this->documentBytes($api->getDocument($this->accountId(), $documentId, $envelopeId));
        if ($bytes === '' || ! str_starts_with($bytes, '%PDF-')) {
            throw new RuntimeException('El documento Charter remoto no es un PDF válido.');
        }

        return $bytes;
    }

    private function documentBytes(mixed $document): string
    {
        if (is_string($document)) return $document;
        if (is_resource($document)) return (string) stream_get_contents($document);
        if (is_object($document) && method_exists($document, 'getContents')) return (string) $document->getContents();
        if (is_object($document) && method_exists($document, 'getPathname')) return (string) file_get_contents($document->getPathname());

        return '';
    }

    public function construirReturnUrl(int $contractId, ?string $returnPath = null, array $query = []): string
    {
        $frontendUrl = rtrim((string) $this->setting('frontend_url'), '/');
        $path = $returnPath ?: (string) $this->setting('return_path', '/cliente/historial/');
        $path = '/'.ltrim($path, '/');

        $queryString = http_build_query(array_filter([
            'contract_id' => $contractId,
            'docusign_return' => 1,
            ...$query,
        ], fn ($value) => $value !== null && $value !== ''));

        return $frontendUrl.$path.($queryString !== '' ? '?'.$queryString : '');
    }

    private function getApiClient(): ApiClient
    {
        if ($this->configurationPath === 'services.docusign' && config('financial_environment.environment') === 'demo') {
            throw new RuntimeException('DOCUSIGN_DISABLED_IN_FINANCIAL_DEMO');
        }

        if ($this->apiClient instanceof ApiClient) {
            return $this->apiClient;
        }

        if (! class_exists(ApiClient::class)) {
            throw new RuntimeException('La libreria de DocuSign no esta instalada. Ejecuta composer install.');
        }

        if (! $this->estaConfigurado()) {
            throw new RuntimeException($this->buildConfigurationErrorMessage());
        }

        $config = new Configuration();
        $config->setHost((string) $this->setting('base_path'));
        $config->setCurlConnectTimeout((int) $this->setting('connect_timeout', 10));
        $config->setCurlTimeout((int) $this->setting('request_timeout', 30));

        $apiClient = new ApiClient($config);
        $apiClient->getOAuth()->setOAuthBasePath((string) $this->setting('oauth_base_path'));

        $privateKey = $this->resolvePrivateKeyContents();

        try {
            Log::info('DOCUSIGN 3 - Solicitando JWT', [
                'base_path' => (string) $this->setting('base_path'),
                'oauth_base_path' => (string) $this->setting('oauth_base_path'),
                'connect_timeout' => (int) $this->setting('connect_timeout', 10),
                'request_timeout' => (int) $this->setting('request_timeout', 30),
            ]);

            $response = $apiClient->requestJWTUserToken(
                (string) $this->setting('integration_key'),
                (string) $this->setting('user_id'),
                $privateKey,
                ['signature', 'impersonation'],
                3600
            );

            Log::info('DOCUSIGN 4 - JWT obtenido');
        } catch (Throwable $exception) {
            throw new RuntimeException($this->buildRuntimeErrorMessage($exception), (int) $exception->getCode(), $exception);
        }

        $accessToken = $response[0]->getAccessToken();
        $config->addDefaultHeader('Authorization', 'Bearer '.$accessToken);

        $this->apiClient = $apiClient;

        return $this->apiClient;
    }

    /** Request a scoped JWT token without creating an envelope or exposing the token. */
    public function verifyJwtConnectivity(): void
    {
        $this->getApiClient();
    }

    private function accountId(): string
    {
        return (string) $this->setting('account_id');
    }

    private function isScopedProfile(): bool
    {
        return $this->configurationPath !== 'services.docusign';
    }

    private function setting(string $key, mixed $default = null): mixed
    {
        return config($this->configurationPath.'.'.$key, $default);
    }

    private function profileEnvironmentCompatible(): bool
    {
        if (! $this->isScopedProfile()) {
            return true;
        }

        return str_ends_with($this->configurationPath, '.test')
            ? $this->estaConfiguradoParaTestHost()
            : $this->estaConfiguradoParaLiveHost();
    }

    private function estaConfiguradoParaTestHost(): bool
    {
        return strtolower((string) parse_url((string) $this->setting('base_path'), PHP_URL_HOST)) === 'demo.docusign.net'
            && strtolower(trim((string) $this->setting('oauth_base_path'))) === 'account-d.docusign.com';
    }

    private function estaConfiguradoParaLiveHost(): bool
    {
        $host = strtolower((string) parse_url((string) $this->setting('base_path'), PHP_URL_HOST));

        return $host !== '' && ! str_contains($host, 'demo')
            && strtolower(trim((string) $this->setting('oauth_base_path'))) === 'account.docusign.com';
    }

    private function resolvePrivateKeyPath(): string
    {
        $path = (string) $this->setting('private_key_path');

        if ($path === '') {
            return '';
        }

        return Str::startsWith($path, ['/']) ? $path : base_path($path);
    }

    private function hasPrivateKey(): bool
    {
        return $this->resolvePrivateKeyContents(throwIfMissing: false) !== null;
    }

    private function privateKeySource(): string
    {
        $inlineKey = $this->sanitizeInlinePrivateKey((string) $this->setting('private_key', ''));
        $path = $this->resolvePrivateKeyPath();
        $fileContents = $path !== '' && is_file($path) ? (string) file_get_contents($path) : null;
        $fileIsValid = is_string($fileContents) && $this->validatePrivateKey($this->normalizePrivateKeyContents($fileContents)) === null;

        if ($inlineKey !== '') {
            $normalizedInlineKey = $this->normalizePrivateKeyContents(
                str_replace(["\\n", "\\r"], ["\n", "\r"], $inlineKey)
            );

            if ($this->validatePrivateKey($normalizedInlineKey) === null) {
                return 'env';
            }

            if ($fileIsValid) {
                return 'file_fallback';
            }

            return 'env';
        }

        if ($fileIsValid) {
            return 'file';
        }

        return 'missing';
    }

    private function resolvePrivateKeyContents(bool $throwIfMissing = true): ?string
    {
        $inlineKey = $this->sanitizeInlinePrivateKey((string) $this->setting('private_key', ''));

        if ($inlineKey !== '') {
            $normalizedInlineKey = $this->normalizePrivateKeyContents(
                str_replace(["\\n", "\\r"], ["\n", "\r"], $inlineKey)
            );

            if ($this->validatePrivateKey($normalizedInlineKey) === null) {
                return $normalizedInlineKey;
            }
        }

        $path = $this->resolvePrivateKeyPath();

        if ($path !== '' && is_file($path)) {
            $fileKey = $this->normalizePrivateKeyContents((string) file_get_contents($path));

            if ($this->validatePrivateKey($fileKey) === null) {
                return $fileKey;
            }
        }

        if ($path === '' || ! is_file($path)) {
            if ($throwIfMissing) {
                throw new RuntimeException('No se encontro la llave privada de DocuSign.');
            }

            return null;
        }

        if (! $throwIfMissing) {
            return $inlineKey !== ''
                ? $this->normalizePrivateKeyContents(str_replace(["\\n", "\\r"], ["\n", "\r"], $inlineKey))
                : $this->normalizePrivateKeyContents((string) file_get_contents($path));
        }

        throw new RuntimeException('La llave privada de DocuSign es invalida tanto en DOCUSIGN_PRIVATE_KEY como en DOCUSIGN_PRIVATE_KEY_PATH.');
    }

    private function sanitizeInlinePrivateKey(string $privateKey): string
    {
        return trim(trim($privateKey), "\"'");
    }

    private function normalizePrivateKeyContents(string $privateKey): string
    {
        $privateKey = trim(str_replace("\r\n", "\n", $privateKey));

        if (! preg_match('/^(-----BEGIN [A-Z ]+-----)\n?(.*)\n?(-----END [A-Z ]+-----)$/s', $privateKey, $matches)) {
            return $privateKey;
        }

        $header = trim($matches[1]);
        $body = preg_replace('/\s+/', '', (string) $matches[2]) ?? '';
        $footer = trim($matches[3]);

        if ($body === '') {
            return $privateKey;
        }

        return $header."\n".rtrim(chunk_split($body, 64, "\n"))."\n".$footer;
    }

    private function validatePrivateKey(string $privateKey): ?string
    {
        while (openssl_error_string() !== false) {
            // Limpiar errores previos de OpenSSL para no mezclar diagnosticos.
        }

        $resource = openssl_pkey_get_private($privateKey);

        if ($resource !== false) {
            return null;
        }

        return openssl_error_string() ?: 'OpenSSL no pudo decodificar la llave privada.';
    }

    private function detectInvalidPrivateKeyError(): ?string
    {
        $inlineKey = $this->sanitizeInlinePrivateKey((string) $this->setting('private_key', ''));

        if ($inlineKey !== '') {
            return $this->validatePrivateKey(
                $this->normalizePrivateKeyContents(
                    str_replace(["\\n", "\\r"], ["\n", "\r"], $inlineKey)
                )
            );
        }

        $path = $this->resolvePrivateKeyPath();

        if ($path !== '' && is_file($path)) {
            return $this->validatePrivateKey(
                $this->normalizePrivateKeyContents((string) file_get_contents($path))
            );
        }

        return null;
    }
}
