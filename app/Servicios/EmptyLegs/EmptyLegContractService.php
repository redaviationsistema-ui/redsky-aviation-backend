<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\EmptyLegRefundPolicy;
use App\Servicios\Contratos\ContratoPdfServicio;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class EmptyLegContractService
{
    public function __construct(
        private readonly EmptyLegContractTemplateRegistry $templates,
        private readonly ContratoPdfServicio $pdf,
        private readonly EmptyLegDocuSignProfileResolver $docuSignProfiles,
        private readonly EmptyLegContractTestAuthorizationService $testContractAuthorizations,
        private readonly EmptyLegContractSignatoryResolver $signatories = new EmptyLegContractSignatoryResolver(),
        private readonly ?EmptyLegContractAutomationPolicy $automationPolicy = null,
    ) {}

    public function approvedTemplateVersion(?EmptyLegBooking $booking = null): ?string
    {
        return $booking ? $this->templateFor($booking)?->version : null;
    }

    public function allowsRealContract(EmptyLegBooking $booking): bool
    {
        if (! (bool) ($booking->is_test ?? false)) {
            return true;
        }
        if (! app(EmptyLegFinancialIsolation::class)->status()['verified'] || ! app(EmptyLegTestAuthorization::class)->bookingIsSynthetic($booking)) {
            return false;
        }

        $automatic = $this->automationEnabled('test');
        if ($automatic && $this->testContractAuthorizations->hasRevokedException($booking)) return false;

        return $automatic || $this->testContractAuthorizations->active($booking);
    }

    public function state(EmptyLegBooking $booking): array
    {
        $booking->loadMissing(['passengers', 'paymentAttempts', 'financialExceptions', 'refunds', 'contract.documents']);
        $reasons = [];
        // Synthetic bookings may never enter the real contract/document/signature pipeline.
        if (! $this->allowsRealContract($booking)) {
            $reasons[] = $this->automationEnabled('test') && $this->testContractAuthorizations->hasRevokedException($booking)
                ? 'test_contract_exception_revoked'
                : 'test_booking_contracts_disabled';
        }
        if ((bool) $booking->is_test && ! app(EmptyLegFinancialIsolation::class)->status()['verified']) {
            $reasons[] = 'test_financial_scope_unverified';
        }
        $status = $booking->effectiveStatus(now('UTC'))->value;
        $financial = $booking->financial_status?->value ?? (string) $booking->financial_status;
        if (! in_array($status, ['confirmed', 'completed'], true)) {
            $reasons[] = 'booking_not_confirmed';
        }
        if ($booking->passengers->count() !== (int) $booking->quantity || $booking->passengers->contains(fn ($p) => trim((string) $p->full_name) === '')) {
            $reasons[] = 'passengers_incomplete';
        }

        $total = (int) $booking->total_minor;
        $paid = (int) $booking->paid_minor;
        $expectedPaymentScope = (bool) $booking->is_test ? 'test' : 'live';
        $successfulAttempts = $booking->paymentAttempts->filter(function ($attempt): bool {
            $value = $attempt->status?->value ?? (string) $attempt->status;

            return $value === 'succeeded';
        });
        $paymentScopeMismatch = $successfulAttempts->contains(fn ($attempt): bool =>
            (string) $attempt->financial_scope !== $expectedPaymentScope
            || (string) $attempt->stripe_mode !== $expectedPaymentScope
            || $attempt->livemode !== ($expectedPaymentScope === 'live')
        );
        $succeeded = (int) $successfulAttempts->filter(fn ($attempt): bool =>
            (string) $attempt->financial_scope === $expectedPaymentScope
            && (string) $attempt->stripe_mode === $expectedPaymentScope
            && $attempt->livemode === ($expectedPaymentScope === 'live')
            && (int) $attempt->amount_received_minor > 0
            && strtoupper((string) $attempt->amount_received_currency) === strtoupper((string) $attempt->currency)
        )->sum('amount_received_minor');
        if ($paymentScopeMismatch) $reasons[] = 'payment_scope_mismatch';
        $successfulRefunds = (int) $booking->refunds->filter(function ($refund): bool {
            $status = $refund->status?->value ?? (string) $refund->status;

            return $status === 'succeeded';
        })->sum('amount_minor');
        $depositRequired = (int) $booking->deposit_minor > 0
            ? min((int) $booking->deposit_minor, $total)
            : $total;
        if ($total <= 0 || $depositRequired <= 0 || $paid < $depositRequired || $succeeded < $depositRequired) {
            $reasons[] = 'deposit_not_confirmed';
        }
        if ((int) $booking->refunded_minor > 0 || $successfulRefunds > 0 || in_array($financial, ['refund_pending', 'partially_refunded', 'refunded', 'review_required'], true)) {
            $reasons[] = 'refund_or_financial_review';
        }
        if ($booking->financialExceptions->contains(fn ($exception) => in_array((string) $exception->status, ['open', 'unresolved'], true))) {
            $reasons[] = 'financial_review_open';
        }

        $template = $this->templateFor($booking);
        if ($template === null) {
            $reasons[] = 'approved_template_unavailable';
        }
        $reasons = array_values(array_unique($reasons));
        $contract = $booking->contract;
        $document = $contract?->documents->first();
        $documentAvailable = $this->documentIntegrity($document);
        $signedDocumentAvailable = $this->documentIntegrity($document, true);
        if ($document && ! $documentAvailable && ! ($document->failure_code && ! $document->pdf_private_path)) {
            $reasons[] = 'document_integrity_invalid';
        }
        $contractStatus = $contract?->status;
        if (! $contractStatus) {
            $contractStatus = in_array($status, ['cancelled', 'expired'], true) || $financial === 'refunded'
                ? 'cancelled'
                : (in_array('deposit_not_confirmed', $reasons, true) || in_array('booking_not_confirmed', $reasons, true)
                    ? 'pending_deposit'
                    : ($reasons === [] ? 'available_to_generate' : (count(array_diff($reasons, ['approved_template_unavailable'])) > 0 ? 'pending_requirements' : 'template_pending')));
        }
        if ($contract && $reasons === []) {
            $contractStatus = $contract->status;
        }
        $signaturePending = $documentAvailable && ! $signedDocumentAvailable
            && ! in_array($document?->signature_status, ['completed', 'declined', 'voided', 'expired'], true);
        $signingUnavailableReason = $this->docuSignProfiles->unavailableReason($booking);
        $signingReady = $signingUnavailableReason === null;
        $signingReasons = $signaturePending ? [$signingUnavailableReason] : [];
        $signingReasons = array_values(array_filter($signingReasons));
        $signerState = [];
        if ($contract && $document) {
            $latestSignerEvent = EmptyLegContractEvent::query()
                ->where('contract_id', $contract->id)
                ->whereIn('event', ['signature_status_updated', 'signature_verified', 'stale_signature_ignored'])
                ->whereJsonContains('metadata->document_version', (int) $document->version)
                ->latest('created_at')->first();
            $signerState = (array) data_get($latestSignerEvent?->metadata, 'signers', []);
            if ($signerState === []) {
                $signerState = array_map(fn (array $signer): array => [
                    'role' => $signer['role'], 'recipient_id' => (string) $signer['recipient_id'],
                    'status' => $document->docusign_envelope_id ? 'sent' : 'not_started',
                ], (array) data_get($document->snapshot, 'signature.signers', []));
            }
        }

        return [
            'booking_id' => (int) $booking->id,
            'contract' => $contract ? ['id' => (int) $contract->id, 'uuid' => $contract->contract_uuid, 'status' => $contractStatus,
                'template_version' => $contract->template_version, 'document_version' => (int) $contract->current_document_version,
                'synthetic' => (bool) $booking->is_test, 'commercially_valid' => ! (bool) $booking->is_test] : null,
            'status' => $contractStatus,
            'template' => ['status' => $template ? 'active' : $this->latestTemplateStatus(), 'version' => $template?->version],
            'eligible' => $reasons === [],
            'automatic_generation' => $this->automationEnabled((bool) $booking->is_test ? 'test' : 'live'),
            'generation_status' => $document ? ($document->failure_code ? 'failed' : ($documentAvailable ? 'available' : 'pending')) : 'not_started',
            'signature_status' => $document?->signature_status ?? 'not_started',
            'signature_signers' => $signerState,
            'actions' => [
                'generate' => $reasons === [] && ($contract === null || $contractStatus === 'generation_failed'),
                'view_document' => $documentAvailable,
                'download_signed_document' => $signedDocumentAvailable,
                'sign' => $documentAvailable && ! $signedDocumentAvailable
                    && $this->allowsRealContract($booking)
                    && ! in_array($document?->signature_status, ['completed', 'declined', 'voided', 'expired'], true)
                    && $signingReady,
            ],
            'reasons' => $reasons,
            'signing_reasons' => $signingReasons,
            'synthetic' => (bool) $booking->is_test,
            'commercially_valid' => ! (bool) $booking->is_test,
            'contract_id' => $contract?->id,
            'document_available' => $documentAvailable,
            'signed_document_available' => $signedDocumentAvailable,
            'snapshot_integrity' => $document ? $this->snapshotIntegrity($document) : null,
            'document_snapshot' => $documentAvailable ? $document->snapshot : null,
            'generated_at' => $contract?->generated_at?->toIso8601String(),
            'signed_at' => $contract?->signed_at?->toIso8601String(),
        ];
    }

    public function requestGeneration(int $bookingId, int $clientId, ?int $actorId, string $idempotencyKey): array
    {
        $claim = DB::transaction(function () use ($bookingId, $clientId, $actorId, $idempotencyKey): array {
            $booking = EmptyLegBooking::query()->whereKey($bookingId)->where('client_id', $clientId)->lockForUpdate()->with(['publication.emptyLeg.aircraft', 'publication.emptyLeg.originAirport', 'publication.emptyLeg.destinationAirport', 'client', 'passengers', 'paymentAttempts', 'financialExceptions', 'contract.documents'])->firstOrFail();
            abort_unless($this->allowsRealContract($booking), 409, 'test_booking_contracts_disabled');
            $existingContract = $booking->contract;
            $existingDocument = $existingContract?->documents->first();
            if ($existingDocument && $this->documentIntegrity($existingDocument)) {
                return ['existing' => true, 'booking_id' => $booking->id];
            }
            if ($existingDocument && ! $existingDocument->failure_code) {
                return ['in_progress' => true, 'state' => $this->state($booking)];
            }

            $template = $this->templateFor($booking);
            $state = $this->state($booking);
            if (! $state['eligible'] || ! $template) {
                $reason = $state['reasons'][0] ?? 'generation_not_available';
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $booking->contract?->id, 'empty_leg_booking_id' => $booking->id, 'actor_user_id' => $actorId,
                    'event' => 'generation_blocked', 'from_status' => $state['status'], 'to_status' => $state['status'],
                    'reason_code' => $reason, 'idempotency_key_hash' => hash('sha256', $idempotencyKey), 'metadata' => ['eligible' => $state['eligible']],
                ]);

                return ['blocked' => true, 'state' => $state];
            }

            $snapshot = $this->buildSnapshot($booking, $template, $existingContract?->contract_uuid ?? (string) Str::uuid());
            $contract = $existingContract ?: EmptyLegContract::query()->create([
                'empty_leg_booking_id' => $booking->id, 'contract_uuid' => $snapshot['document']['contract_uuid'],
                'status' => 'generating', 'template_version' => $template->version,
            ]);
            $version = (int) $contract->current_document_version + 1;
            $document = EmptyLegContractDocument::query()->create([
                'contract_id' => $contract->id, 'version' => $version, 'template_version' => $template->version,
                'snapshot' => $snapshot, 'snapshot_sha256' => $this->snapshotHash($snapshot),
                'document_name' => 'Contrato Empty Legs '.$booking->folio,
                'signature_anchor' => '/sig_empty_leg_client/', 'signer_user_id' => $booking->client_id,
                'signature_status' => 'not_started',
            ]);
            $contract->forceFill(['status' => 'generating', 'template_version' => $template->version, 'current_document_version' => $version, 'snapshot' => $snapshot, 'failure_code' => null, 'failure_details' => null])->save();
            EmptyLegContractEvent::query()->create([
                'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id, 'actor_user_id' => $actorId,
                'event' => 'generation_started', 'from_status' => $existingContract?->status, 'to_status' => 'generating',
                'idempotency_key_hash' => hash('sha256', $idempotencyKey), 'metadata' => ['document_version' => $version, 'template_version' => $template->version],
            ]);

            $renderView = $this->templates->viewNameFor($template) ?? throw new \RuntimeException('Approved template renderer integrity changed during generation.');
            return ['document_id' => $document->id, 'contract_id' => $contract->id, 'booking_id' => $booking->id, 'contract_uuid' => $contract->contract_uuid, 'version' => $version, 'snapshot' => $snapshot, 'view_name' => $renderView, 'scope' => (bool) $booking->is_test ? 'test' : 'live'];
        }, 3);

        if (! empty($claim['blocked']) || ! empty($claim['in_progress'])) {
            return ['status_code' => 409, 'state' => $claim['state']];
        }
        if (! empty($claim['existing'])) {
            return ['status_code' => 200, 'state' => $this->state(EmptyLegBooking::query()->findOrFail($claim['booking_id']))];
        }

        try {
            $stored = $this->pdf->guardarEmptyLegContract(
                $claim['contract_uuid'], $claim['version'], $claim['snapshot'],
                $claim['scope'] === 'test', $claim['view_name'], $claim['scope'],
            );
            DB::transaction(function () use ($claim, $stored, $actorId, $idempotencyKey): void {
                $document = EmptyLegContractDocument::query()->lockForUpdate()->findOrFail($claim['document_id']);
                $contract = EmptyLegContract::query()->lockForUpdate()->findOrFail($claim['contract_id']);
                $document->forceFill(['pdf_private_path' => $stored['path'], 'pdf_sha256' => $stored['sha256'], 'generated_at' => now()])->save();
                $contract->forceFill(['status' => 'document_available', 'generated_at' => now(), 'failure_code' => null, 'failure_details' => null])->save();
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $contract->id, 'empty_leg_booking_id' => $claim['booking_id'], 'actor_user_id' => $actorId,
                    'event' => 'generation_completed', 'from_status' => 'generating', 'to_status' => 'document_available',
                    'idempotency_key_hash' => hash('sha256', $idempotencyKey), 'metadata' => ['document_version' => $document->version, 'pdf_sha256' => $stored['sha256'], 'snapshot_sha256' => $document->snapshot_sha256],
                ]);
            }, 3);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($claim, $exception, $actorId, $idempotencyKey): void {
                $document = EmptyLegContractDocument::query()->lockForUpdate()->find($claim['document_id']);
                $contract = EmptyLegContract::query()->lockForUpdate()->find($claim['contract_id']);
                $document?->forceFill(['failure_code' => 'pdf_generation_failed', 'failure_details' => ['exception' => class_basename($exception)]])->save();
                $contract?->forceFill(['status' => 'generation_failed', 'failure_code' => 'pdf_generation_failed', 'failure_details' => ['exception' => class_basename($exception)]])->save();
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $claim['contract_id'], 'empty_leg_booking_id' => $claim['booking_id'], 'actor_user_id' => $actorId,
                    'event' => 'generation_failed', 'from_status' => 'generating', 'to_status' => 'generation_failed',
                    'reason_code' => 'pdf_generation_failed', 'idempotency_key_hash' => hash('sha256', $idempotencyKey),
                ]);
            }, 3);

            return ['status_code' => 503, 'state' => $this->state(EmptyLegBooking::query()->findOrFail($claim['booking_id']))];
        }

        return ['status_code' => 201, 'state' => $this->state(EmptyLegBooking::query()->findOrFail($claim['booking_id']))];
    }

    public function documentPath(EmptyLegBooking $booking, bool $signed = false): ?string
    {
        $booking->loadMissing('contract.documents');
        $document = $booking->contract?->documents->first();
        $path = $signed ? $document?->signed_pdf_private_path : $document?->pdf_private_path;

        return $this->documentIntegrity($document, $signed) ? $path : null;
    }

    public function adminState(EmptyLegBooking $booking): array
    {
        $state = $this->state($booking);
        $state['actions'] = [
            'view' => true,
            'view_history' => true,
            'generate' => false,
            'view_document' => $state['document_available'],
            'download_signed_document' => $state['signed_document_available'],
            'sign' => false,
        ];

        return $state;
    }

    public function providerState(EmptyLegBooking $booking): array
    {
        $state = $this->state($booking);
        if (is_array($state['contract'])) {
            unset($state['contract']['uuid'], $state['contract']['id']);
        }
        $state['contract_id'] = null;
        $state['document_snapshot'] = null;
        $state['actions'] = [
            'view' => true,
            'view_document' => false,
            'download_signed_document' => false,
            'generate' => false,
            'sign' => false,
        ];

        return $state;
    }

    public function isDocumentIntegrityValid(?EmptyLegContractDocument $document, bool $signed = false): bool
    {
        return $this->documentIntegrity($document, $signed);
    }

    public function isTemplateIntegrityValid(EmptyLegContractTemplate $template): bool
    {
        return $this->templates->integrityValid($template);
    }

    private function privateFileExists(?string $path): bool
    {
        if (! $path || str_starts_with($path, '/') || str_contains($path, '..')) {
            return false;
        }
        foreach (['charter_private', 'private'] as $disk) {
            try {
                if (Storage::disk($disk)->exists($path)) {
                    return true;
                }
            } catch (Throwable) { /* Unavailable storage is not document availability. */
            }
        }

        return false;
    }

    private function snapshotIntegrity(EmptyLegContractDocument $document): bool
    {
        return $document->snapshot_sha256 !== null
            && hash_equals($document->snapshot_sha256, $this->snapshotHash($document->snapshot ?? []));
    }

    private function documentIntegrity(?EmptyLegContractDocument $document, bool $signed = false): bool
    {
        if (! $document || ! $this->snapshotIntegrity($document)) {
            return false;
        }
        $path = $signed ? $document->signed_pdf_private_path : $document->pdf_private_path;
        $expected = $signed ? $document->signed_pdf_sha256 : $document->pdf_sha256;
        if (! $path || ! $expected) {
            return false;
        }
        foreach (['charter_private', 'private'] as $diskName) {
            try {
                $disk = Storage::disk($diskName);
                if ($disk->exists($path)) {
                    return hash_equals($expected, hash('sha256', $disk->get($path)));
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    private function latestTemplateStatus(): string
    {
        $status = EmptyLegContractTemplate::query()->latest('id')->value('status');
        if ($status === 'active') {
            return 'integrity_invalid';
        }

        return $status ?: 'not_configured';
    }

    private function buildSnapshot(EmptyLegBooking $booking, EmptyLegContractTemplate $template, string $contractUuid): array
    {
        $booking->loadMissing(['publication.emptyLeg.aircraft', 'publication.emptyLeg.originAirport', 'publication.emptyLeg.destinationAirport', 'publication.emptyLeg.provider', 'client', 'passengers', 'paymentAttempts']);
        $leg = $booking->publication?->emptyLeg;
        $currency = strtoupper((string) $booking->currency);
        $succeeded = $booking->paymentAttempts->filter(function ($attempt) use ($currency): bool {
            $status = $attempt->status?->value ?? (string) $attempt->status;

            return $status === 'succeeded' && strtoupper((string) $attempt->amount_received_currency) === $currency;
        });
        $paid = max(0, (int) $booking->paid_minor);
        $balance = max(0, (int) $booking->balance_minor);
        $depositPercent = (int) $booking->deposit_percent;
        $paidPercent = (int) $booking->total_minor > 0
            ? round(min(100, $paid / (int) $booking->total_minor * 100), 2)
            : 0;
        $remainingPercent = max(0, round(100 - $paidPercent, 2));
        $generatedAt = now('UTC');
        $signature = $this->signatories->forBooking($booking, $template);
        $company = (array) $template->company_snapshot;
        $provider = $leg?->provider;
        $durationMinutes = $leg?->departure_at && $leg?->arrival_at && $leg->arrival_at->greaterThan($leg->departure_at)
            ? $leg->departure_at->diffInMinutes($leg->arrival_at)
            : null;
        $refundPolicy = EmptyLegRefundPolicy::query()
            ->where('trigger', EmptyLegRefundPolicyRegistry::TRIGGER)
            ->where('status', 'active')
            ->whereNotNull('approved_at')
            ->whereNotNull('approval_reference')
            ->whereNotNull('activated_at')
            ->latest('activated_at')
            ->first();
        $termsRequired = ! (bool) $booking->is_test;
        $activeTerms = ! $termsRequired ? null : \App\Modelos\EmptyLegTermsVersion::query()
            ->where('status', 'active')->whereNotNull('approved_at')->whereNotNull('approval_reference')->whereNotNull('activated_at')
            ->latest('activated_at')->first();
        $termsAcceptance = $activeTerms
            ? $booking->termsAcceptances()->where('terms_version_id', $activeTerms->id)->first()
            : null;
        $representative = collect($signature['signers'])->firstWhere('role', 'representative');
        if ($representative) {
            $company['signer_name'] = $representative['name'];
            $company['signer_email'] = $representative['email'];
        }

        return [
            'document' => [
                'contract_uuid' => $contractUuid,
                'contract_code' => 'EL-'.strtoupper(substr(str_replace('-', '', $contractUuid), 0, 12)),
                'template_version' => $template->version,
                'generated_at' => $generatedAt->toIso8601String(),
                'environment' => (bool) $booking->is_test ? 'test' : 'live',
                'signature_anchor' => '/sig_empty_leg_client/',
                'financial_scope' => (bool) $booking->is_test ? 'test' : 'live',
            ],
            'company' => $company,
            'signature' => [
                'required_roles' => $signature['order'],
                'signers' => $signature['signers'],
            ],
            'client' => [
                'name' => (string) ($booking->client?->name ?? ''),
                'email' => (string) ($booking->client?->email ?? ''),
                'phone' => (string) ($booking->client?->phone ?? ''),
            ],
            'booking' => [
                'id' => (int) $booking->id,
                'folio' => (string) $booking->folio,
                'quantity' => (int) $booking->quantity,
                'status' => $booking->status?->value ?? (string) $booking->status,
                'synthetic' => (bool) $booking->is_test,
                'commercially_valid' => ! (bool) $booking->is_test,
            ],
            'route' => [
                'origin' => [
                    'city' => (string) ($leg?->originAirport?->city ?: $leg?->originAirport?->name ?: ''),
                    'name' => (string) ($leg?->originAirport?->name ?? ''),
                    'iata' => (string) ($leg?->originAirport?->iata ?? ''),
                    'icao' => (string) ($leg?->originAirport?->icao ?? ''),
                    'code' => (string) ($leg?->originAirport?->iata ?: $leg?->originAirport?->icao ?: ''),
                ],
                'destination' => [
                    'city' => (string) ($leg?->destinationAirport?->city ?: $leg?->destinationAirport?->name ?: ''),
                    'name' => (string) ($leg?->destinationAirport?->name ?? ''),
                    'iata' => (string) ($leg?->destinationAirport?->iata ?? ''),
                    'icao' => (string) ($leg?->destinationAirport?->icao ?? ''),
                    'code' => (string) ($leg?->destinationAirport?->iata ?: $leg?->destinationAirport?->icao ?: ''),
                ],
                'departure' => $this->localFlightTime($leg?->departure_at, (string) ($leg?->origin_timezone ?: $leg?->originAirport?->timezone ?: 'UTC')),
                'arrival' => $this->localFlightTime($leg?->arrival_at, (string) ($leg?->destination_timezone ?: $leg?->destinationAirport?->timezone ?: 'UTC')),
                'duration_minutes' => $durationMinutes,
            ],
            'aircraft' => ['model' => trim(implode(' ', array_filter([$leg?->aircraft?->manufacturer, $leg?->aircraft?->model]))), 'registration' => (string) ($leg?->aircraft?->registration ?? ''), 'category' => (string) ($leg?->aircraft?->category ?? '')],
            'provider' => [
                'name' => (string) ($provider?->legal_name ?: $provider?->commercial_name ?: $provider?->company_name ?: ''),
                'legal_name' => (string) ($provider?->legal_name ?: $provider?->company_name ?: ''),
            ],
            'passengers' => $booking->passengers->map(fn ($passenger) => ['position' => (int) $passenger->position, 'name' => (string) $passenger->full_name])->values()->all(),
            'economics' => [
                'currency' => $currency,
                'unit_price_minor' => (int) $booking->unit_price_minor,
                'total_minor' => (int) $booking->total_minor,
                'deposit_percent' => $depositPercent,
                'deposit_minor' => (int) $booking->deposit_minor,
                'paid_minor' => $paid,
                'balance_minor' => $balance,
                'paid_percent' => $paidPercent,
                'remaining_percent' => $remainingPercent,
                'balance_due_at' => $booking->balance_due_at?->toIso8601String(),
                'financial_status' => $booking->financial_status?->value ?? (string) $booking->financial_status,
                'unit_price_display' => $this->money((int) $booking->unit_price_minor, $currency),
                'total_display' => $this->money((int) $booking->total_minor, $currency),
                'deposit_display' => $this->money((int) $booking->deposit_minor, $currency),
                'paid_display' => $this->money($paid, $currency),
                'balance_display' => $this->money($balance, $currency),
                'balance_status' => $balance === 0 ? 'Liquidado' : 'Pendiente',
                'payments' => $succeeded->map(fn ($attempt) => ['purpose' => $attempt->purpose?->value ?? (string) $attempt->purpose, 'amount_minor' => (int) $attempt->amount_received_minor, 'currency' => $currency, 'confirmed_at' => $attempt->paid_at?->toIso8601String()])->values()->all(),
            ],
            'terms' => [
                'required_before_deposit' => $termsRequired,
                'available' => $activeTerms !== null,
                'accepted' => $termsAcceptance !== null,
                'version' => $activeTerms?->version,
                'content_sha256' => $termsAcceptance?->terms_sha256,
            ],
            'cancellation' => [
                'refund_policy_version' => $refundPolicy?->version,
                'refund_policy_trigger' => $refundPolicy?->trigger,
                'refund_percent' => $refundPolicy?->refund_percent,
                'policy_status' => $refundPolicy?->status ?? 'not_configured',
            ],
            'legal_sections' => array_values($template->legal_sections),
            'demo_scope' => (bool) $booking->is_test
                ? ['synthetic' => true, 'commercially_valid' => false,
                    'signature_provider' => $this->testContractAuthorizations->active($booking) ? 'docusign_demo' : 'none'] : null,
        ];
    }

    private function automationEnabled(string $scope): bool
    {
        return ($this->automationPolicy ?? app(EmptyLegContractAutomationPolicy::class))->enabled($scope);
    }

    private function templateFor(EmptyLegBooking $booking): ?EmptyLegContractTemplate
    {
        if (! (bool) $booking->is_test) return $this->templates->active('live');
        return $this->templates->active('test');
    }

    private function localFlightTime(?CarbonImmutable $time, string $timezone): array
    {
        try {
            $zone = new \DateTimeZone($timezone);
            $local = $time?->setTimezone($zone);

            return ['utc' => $time?->utc()->toIso8601String(), 'local' => $local?->format('Y-m-d H:i T'), 'timezone' => $zone->getName()];
        } catch (Throwable) {
            return ['utc' => $time?->utc()->toIso8601String(), 'local' => $time?->utc()->format('Y-m-d H:i T'), 'timezone' => 'UTC'];
        }
    }

    private function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2, '.', ',');
    }

    private function snapshotHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonicalize($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
