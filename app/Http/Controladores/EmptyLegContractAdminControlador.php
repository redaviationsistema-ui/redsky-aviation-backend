<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\RegistroAuditoria;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmptyLegContractAdminControlador extends ControladorBase
{
    private ?bool $docuSignTestConfigured = null;

    public function __construct(
        private readonly EmptyLegContractService $contracts,
        private readonly EmptyLegContractTemplateRegistry $templates,
    ) {}

    public function templates(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'approved', 'active', 'superseded', 'retired'])],
            'version' => ['sometimes', 'string', 'max:80'],
            'created_from' => ['sometimes', 'date_format:Y-m-d'],
            'created_to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('created_from') ? ['after_or_equal:created_from'] : [])],
            'submitted_by_user_id' => ['sometimes', 'integer', 'min:1'],
            'approved_by_user_id' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', Rule::in(['id', 'version', 'status', 'created_at', 'submitted_at', 'approved_at', 'activated_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->templateQuery($filters);
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $templates = $query->orderBy($sort, $direction)->orderBy('id', $direction)->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $actorId = (int) $request->user()->id;
        $templates->through(fn (EmptyLegContractTemplate $template) => $this->templateSummary($template, $actorId));

        return $this->ok(['templates' => $templates, 'filters' => $filters]);
    }

    public function template(Request $request, int $template): JsonResponse
    {
        $record = $this->templateQuery()->findOrFail($template);
        $audit = RegistroAuditoria::query()
            ->with('user:id,name')
            ->where('module', 'empty_legs_contracts')
            ->where('entity', 'empty_leg_contract_template')
            ->where('entity_id', (string) $record->id)
            ->latest('id')
            ->limit(100)
            ->get();

        return $this->ok([
            'template' => $this->templateSummary($record, (int) $request->user()->id) + [
                'company_snapshot' => $record->company_snapshot,
                'legal_sections' => array_values($record->legal_sections ?? []),
                'state_history' => $audit->map(fn (RegistroAuditoria $event) => $this->auditEvent($event))->values(),
            ],
        ]);
    }

    public function templateEvents(Request $request, int $template): JsonResponse
    {
        $record = EmptyLegContractTemplate::query()->findOrFail($template);
        $pagination = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $events = RegistroAuditoria::query()
            ->with('user:id,name')
            ->where('module', 'empty_legs_contracts')
            ->where('entity', 'empty_leg_contract_template')
            ->where('entity_id', (string) $record->id)
            ->latest('id')
            ->paginate((int) ($pagination['per_page'] ?? 20))
            ->withQueryString();
        $events->through(fn (RegistroAuditoria $event) => $this->auditEvent($event));

        return $this->ok(['template_id' => (int) $record->id, 'events' => $events]);
    }

    public function contracts(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending_settlement', 'pending_requirements', 'template_pending', 'available_to_generate', 'generating', 'document_available', 'pending_signature', 'signing', 'signed', 'cancelled', 'generation_failed'])],
            'signature_status' => ['sometimes', Rule::in(['not_started', 'pending', 'sent', 'signing', 'signed', 'failed'])],
            'financial_status' => ['sometimes', Rule::in(['unpaid', 'processing', 'partially_paid', 'paid', 'refund_pending', 'partially_refunded', 'refunded', 'review_required'])],
            'booking_id' => ['sometimes', 'integer', 'min:1'],
            'client_id' => ['sometimes', 'integer', 'min:1'],
            'provider_id' => ['sometimes', 'integer', 'min:1'],
            'folio' => ['sometimes', 'string', 'max:80'],
            'template_version' => ['sometimes', 'string', 'max:80'],
            'generated_from' => ['sometimes', 'date_format:Y-m-d'],
            'generated_to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('generated_from') ? ['after_or_equal:generated_from'] : [])],
            'signed_from' => ['sometimes', 'date_format:Y-m-d'],
            'signed_to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('signed_from') ? ['after_or_equal:signed_from'] : [])],
            'flight_from' => ['sometimes', 'date_format:Y-m-d'],
            'flight_to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('flight_from') ? ['after_or_equal:flight_from'] : [])],
            'sort' => ['sometimes', Rule::in(['id', 'status', 'template_version', 'generated_at', 'signed_at', 'created_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->contractQuery($filters);
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $records = $query->orderBy($sort, $direction)->orderBy('id', $direction)->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $records->through(fn (EmptyLegContract $contract) => $this->contractSummary($contract));

        return $this->ok(['contracts' => $records, 'filters' => $filters]);
    }

    public function contract(int $contract): JsonResponse
    {
        $record = $this->contractQuery()->findOrFail($contract);
        $booking = $record->booking;
        $data = $this->contractSummary($record);
        $data['booking']['passenger_count'] = (int) $booking->quantity;
        $data['booking']['held_at'] = $booking->created_at?->toIso8601String();
        $data['booking']['expires_at'] = $booking->expires_at?->toIso8601String();
        $data['documents'] = $record->documents->map(function ($document) use ($record): array {
            return [
                'version' => (int) $document->version,
                'template_version' => $document->template_version,
                'signature_status' => $document->signature_status,
                'generated_at' => $document->generated_at?->toIso8601String(),
                'signed_at' => $document->signed_at?->toIso8601String(),
                'document_available' => $this->contracts->isDocumentIntegrityValid($document),
                'signed_document_available' => $this->contracts->isDocumentIntegrityValid($document, true),
                'actions' => [
                    'download_document' => $this->contracts->isDocumentIntegrityValid($document),
                    'download_signed_document' => $this->contracts->isDocumentIntegrityValid($document, true),
                ],
            ];
        })->values()->all();

        return $this->ok(['contract' => $data]);
    }

    public function contractEvents(Request $request, int $contract): JsonResponse
    {
        $record = EmptyLegContract::query()->whereHas('booking', fn (Builder $query) => $query->where('is_test', false))->findOrFail($contract);
        $pagination = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $events = EmptyLegContractEvent::query()->with('actor:id,name')->where('contract_id', $record->id)->latest('id')
            ->paginate((int) ($pagination['per_page'] ?? 20))
            ->withQueryString();
        $events->through(fn (EmptyLegContractEvent $event) => [
            'id' => (int) $event->id,
            'event' => $event->event,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'reason' => $event->reason_code,
            'date' => $event->created_at?->toIso8601String(),
            'responsible' => $event->actor?->name,
            'result' => str_ends_with($event->event, '_failed') || str_ends_with($event->event, '_blocked') ? 'blocked' : 'success',
        ]);

        return $this->ok(['contract_id' => (int) $record->id, 'events' => $events]);
    }

    public function summary(): JsonResponse
    {
        $contracts = EmptyLegContract::query()->whereHas('booking', fn (Builder $query) => $query->where('is_test', false));
        $templateCounts = EmptyLegContractTemplate::query()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
        $activeTemplate = app(\App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry::class)->active();
        $eligibleWithoutContract = $activeTemplate ? $this->eligibleBookings()->whereDoesntHave('contract')->count() : 0;
        $pendingSettlement = $this->pendingSettlementBookings()->count();
        $documentCounts = $this->integrityDocumentCounts();

        return $this->ok(['summary' => [
            'eligible_reservations_without_contract' => (int) $eligibleWithoutContract,
            'reservations_pending_settlement' => (int) $pendingSettlement,
            'contracts_pending_generation' => (int) (clone $contracts)->where('status', 'generating')->count(),
            'documents_available' => $documentCounts['available'],
            'signed_documents_available' => $documentCounts['signed_available'],
            'contracts_pending_signature' => (int) (clone $contracts)->whereHas('documents', fn (Builder $query) => $query->whereIn('signature_status', ['pending', 'sent', 'pending_signature', 'signing']))->whereNull('signed_at')->count(),
            'contracts_signed' => (int) (clone $contracts)->where(fn (Builder $query) => $query->where('status', 'signed')->orWhereNotNull('signed_at'))->count(),
            'contracts_cancelled' => (int) (clone $contracts)->where(fn (Builder $query) => $query->where('status', 'cancelled')->orWhereNotNull('cancelled_at'))->count(),
            'contracts_with_errors' => (int) (clone $contracts)->where(fn (Builder $query) => $query->where('status', 'generation_failed')->orWhereNotNull('failure_code'))->count(),
            'templates_pending_approval' => (int) ($templateCounts['pending_approval'] ?? 0),
            'templates_by_status' => $templateCounts->map(fn ($total) => (int) $total)->all(),
            'contracts_total' => (int) (clone $contracts)->count(),
        ]]);
    }

    public function pdf(Request $request, int $contract): StreamedResponse
    {
        return $this->download($request, $contract, false);
    }

    public function signedPdf(Request $request, int $contract): StreamedResponse
    {
        return $this->download($request, $contract, true);
    }

    private function download(Request $request, int $contractId, bool $signed): StreamedResponse
    {
        $contract = EmptyLegContract::query()->with('booking')->whereHas('booking', fn (Builder $query) => $query->where('is_test', false))->findOrFail($contractId);
        $path = $this->contracts->documentPath($contract->booking, $signed);
        abort_unless($path, 404, 'El documento contractual no está disponible.');
        $diskName = $this->privateDisk($path);
        abort_unless($diskName, 404, 'El documento contractual no está disponible.');
        $this->writeAudit($request, $signed ? 'empty_leg_contract_signed_document_downloaded' : 'empty_leg_contract_document_downloaded', 'empty_legs_contracts', context: [
            'entity' => 'empty_leg_contract', 'entity_id' => $contract->id, 'result' => 'success',
            'metadata' => ['document_version' => (int) $contract->current_document_version, 'signed' => $signed],
        ]);

        return Storage::disk($diskName)->download($path, 'empty-leg-contract-'.$contract->booking->folio.($signed ? '-signed' : '').'.pdf', [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function privateDisk(string $path): ?string
    {
        if (str_starts_with($path, '/') || str_contains($path, '..')) return null;
        foreach (['charter_private', 'private'] as $name) {
            try {
                if (Storage::disk($name)->exists($path)) return $name;
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    private function templateQuery(array $filters = []): Builder
    {
        return EmptyLegContractTemplate::query()->with([
            'createdBy:id,name', 'submittedBy:id,name', 'approvedBy:id,name',
        ])
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(isset($filters['version']), fn (Builder $query) => $query->where('version', $filters['version']))
            ->when(isset($filters['created_from']), fn (Builder $query) => $query->whereDate('created_at', '>=', $filters['created_from']))
            ->when(isset($filters['created_to']), fn (Builder $query) => $query->whereDate('created_at', '<=', $filters['created_to']))
            ->when(isset($filters['submitted_by_user_id']), fn (Builder $query) => $query->where('submitted_by_user_id', $filters['submitted_by_user_id']))
            ->when(isset($filters['approved_by_user_id']), fn (Builder $query) => $query->where('approved_by_user_id', $filters['approved_by_user_id']));
    }

    private function templateSummary(EmptyLegContractTemplate $template, int $actorId): array
    {
        $status = (string) $template->status;
        $integrityValid = $this->templates->integrityValid($template);
        $contractualAvailable = $status === 'active' && $integrityValid;
        $this->docuSignTestConfigured ??= app(DocuSignServicio::class)->estaConfiguradoParaTest();
        return [
            'id' => (int) $template->id,
            'name' => 'Contrato Empty Legs',
            'product' => 'empty_legs',
            'version' => $template->version,
            'status' => $status,
            'integrity_valid' => $integrityValid,
            'contractual_available' => $contractualAvailable,
            'mode_compatibility' => [
                'test' => ['template_available' => $contractualAvailable, 'docusign_signing_available' => $contractualAvailable && $this->docuSignTestConfigured],
                'live' => ['template_available' => $contractualAvailable, 'docusign_signing_available' => false],
            ],
            'availability_reasons' => array_values(array_filter([
                $status !== 'active' ? 'template_not_active' : null,
                ! $integrityValid ? 'template_integrity_invalid' : null,
                $contractualAvailable && ! $this->docuSignTestConfigured ? 'docusign_test_unavailable' : null,
                $contractualAvailable ? 'live_docusign_disabled' : null,
            ])),
            'created_at' => $template->created_at?->toIso8601String(),
            'responsible' => [
                'created_by' => $template->createdBy?->name,
                'submitted_by' => $template->submittedBy?->name,
                'approved_by' => $template->approvedBy?->name,
            ],
            'submitted_at' => $template->submitted_at?->toIso8601String(),
            'approval_reference' => $template->approval_reference,
            'approved_at' => $template->approved_at?->toIso8601String(),
            'activated_at' => $template->activated_at?->toIso8601String(),
            'retired_at' => $template->retired_at?->toIso8601String(),
            'actions' => [
                'view' => true,
                'view_content' => true,
                'view_history' => true,
                'submit' => $status === 'draft',
                'approve' => $status === 'pending_approval' && (int) $template->submitted_by_user_id !== $actorId && $integrityValid,
                'activate' => $status === 'approved' && $integrityValid,
                'retire' => in_array($status, ['active', 'approved'], true),
                'edit' => false,
            ],
        ];
    }

    private function auditEvent(RegistroAuditoria $event): array
    {
        $metadata = is_array($event->metadata) ? $event->metadata : [];
        return [
            'id' => (int) $event->id,
            'event' => $event->action,
            'from_status' => data_get($event->before, 'status'),
            'to_status' => data_get($event->after, 'status'),
            'date' => $event->created_at?->toIso8601String(),
            'responsible' => $event->user?->name,
            'result' => $event->result,
            'reason' => $event->reason,
            'approval_reference' => $metadata['approval_reference'] ?? null,
        ];
    }

    private function contractQuery(array $filters = []): Builder
    {
        return EmptyLegContract::query()->with([
            'documents',
            'booking.client:id,name',
            'booking.passengers',
            'booking.paymentAttempts',
            'booking.refunds',
            'booking.financialExceptions',
            'booking.publication.emptyLeg.provider:id,company_name,commercial_name,legal_name',
            'booking.publication.emptyLeg.originAirport:id,name,city,iata,icao,timezone',
            'booking.publication.emptyLeg.destinationAirport:id,name,city,iata,icao,timezone',
        ])
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(isset($filters['signature_status']), fn (Builder $query) => $query->whereHas('documents', fn (Builder $document) => $document->where('signature_status', $filters['signature_status'])))
            ->when(isset($filters['booking_id']), fn (Builder $query) => $query->where('empty_leg_booking_id', $filters['booking_id']))
            ->when(isset($filters['client_id']), fn (Builder $query) => $query->whereHas('booking', fn (Builder $booking) => $booking->where('client_id', $filters['client_id'])))
            ->when(isset($filters['provider_id']), fn (Builder $query) => $query->whereHas('booking.publication.emptyLeg', fn (Builder $leg) => $leg->where('provider_id', $filters['provider_id'])))
            ->when(isset($filters['folio']), fn (Builder $query) => $query->whereHas('booking', fn (Builder $booking) => $booking->where('folio', 'like', '%'.$filters['folio'].'%')))
            ->when(isset($filters['financial_status']), fn (Builder $query) => $query->whereHas('booking', fn (Builder $booking) => $booking->where('financial_status', $filters['financial_status'])))
            ->when(isset($filters['template_version']), fn (Builder $query) => $query->where('template_version', $filters['template_version']))
            ->when(isset($filters['generated_from']), fn (Builder $query) => $query->whereDate('generated_at', '>=', $filters['generated_from']))
            ->when(isset($filters['generated_to']), fn (Builder $query) => $query->whereDate('generated_at', '<=', $filters['generated_to']))
            ->when(isset($filters['signed_from']), fn (Builder $query) => $query->whereDate('signed_at', '>=', $filters['signed_from']))
            ->when(isset($filters['signed_to']), fn (Builder $query) => $query->whereDate('signed_at', '<=', $filters['signed_to']))
            ->when(isset($filters['flight_from']), fn (Builder $query) => $query->whereHas('booking.publication.emptyLeg', fn (Builder $leg) => $leg->whereDate('departure_at', '>=', $filters['flight_from'])))
            ->when(isset($filters['flight_to']), fn (Builder $query) => $query->whereHas('booking.publication.emptyLeg', fn (Builder $leg) => $leg->whereDate('departure_at', '<=', $filters['flight_to'])));
    }

    private function contractSummary(EmptyLegContract $contract): array
    {
        $booking = $contract->booking;
        $leg = $booking->publication?->emptyLeg;
        $document = $contract->documents->firstWhere('version', (int) $contract->current_document_version) ?? $contract->documents->first();
        $state = $this->contracts->adminState($booking);
        $snapshot = is_array($contract->snapshot) ? $contract->snapshot : [];
        $documentSnapshot = data_get($snapshot, 'document', []);
        $provider = $leg?->provider;
        return [
            'id' => (int) $contract->id,
            'folio' => data_get($documentSnapshot, 'contract_code'),
            'booking_id' => (int) $booking->id,
            'booking' => [
                'id' => (int) $booking->id,
                'folio' => $booking->folio,
                'status' => $booking->status?->value ?? (string) $booking->status,
                'financial_status' => $booking->financial_status?->value ?? (string) $booking->financial_status,
            ],
            'client' => ['id' => (int) $booking->client_id, 'name' => $booking->client?->name],
            'provider' => [
                'id' => $leg?->provider_id,
                'name' => $provider?->commercial_name ?: $provider?->legal_name ?: $provider?->company_name,
            ],
            'route' => [
                'origin' => ['city' => $leg?->originAirport?->city, 'name' => $leg?->originAirport?->name, 'code' => $leg?->originAirport?->iata ?: $leg?->originAirport?->icao],
                'destination' => ['city' => $leg?->destinationAirport?->city, 'name' => $leg?->destinationAirport?->name, 'code' => $leg?->destinationAirport?->iata ?: $leg?->destinationAirport?->icao],
            ],
            'flight' => ['departure_at' => $leg?->departure_at?->toIso8601String(), 'arrival_at' => $leg?->arrival_at?->toIso8601String()],
            'status' => $state['status'],
            'signature_status' => $state['signature_status'],
            'template_version' => $contract->template_version,
            'document_version' => (int) $contract->current_document_version,
            'generated_at' => $contract->generated_at?->toIso8601String(),
            'signed_at' => $contract->signed_at?->toIso8601String(),
            'document_available' => $state['document_available'],
            'signed_document_available' => $state['signed_document_available'],
            'snapshot_integrity' => $state['snapshot_integrity'],
            'eligible' => $state['eligible'],
            'reasons' => $state['reasons'],
            'actions' => $state['actions'],
            'failure' => $contract->failure_code ? ['code' => $contract->failure_code] : null,
        ];
    }

    private function eligibleBookings(): Builder
    {
        return EmptyLegBooking::query()->where('is_test', false)
            ->whereIn('status', ['confirmed', 'completed'])
            ->where('financial_status', 'paid')->where('total_minor', '>', 0)
            ->where('balance_minor', 0)->whereColumn('paid_minor', '>=', 'total_minor')
            ->whereRaw('(SELECT COUNT(*) FROM empty_leg_passengers p WHERE p.booking_id = empty_leg_bookings.id AND trim(COALESCE(p.full_name, \'\')) <> \'\') = empty_leg_bookings.quantity')
            ->whereRaw('(SELECT COALESCE(SUM(a.amount_received_minor), 0) FROM empty_leg_payment_attempts a WHERE a.booking_id = empty_leg_bookings.id AND a.status = \'succeeded\' AND a.amount_received_minor > 0 AND UPPER(a.amount_received_currency) = UPPER(a.currency) AND UPPER(a.currency) = UPPER(empty_leg_bookings.currency)) >= empty_leg_bookings.total_minor')
            ->where('refunded_minor', 0)
            ->whereDoesntHave('refunds', fn (Builder $query) => $query->where('status', 'succeeded'))
            ->whereDoesntHave('financialExceptions', fn (Builder $query) => $query->whereIn('status', ['open', 'unresolved']));
    }

    private function pendingSettlementBookings(): Builder
    {
        return EmptyLegBooking::query()->where('is_test', false)->whereIn('status', ['held', 'confirmed', 'completed'])->where(function (Builder $query): void {
            $query->whereNotIn('status', ['confirmed', 'completed'])
                ->orWhere('financial_status', '!=', 'paid')
                ->orWhere('total_minor', '<=', 0)
                ->orWhere('balance_minor', '!=', 0)
                ->orWhereColumn('paid_minor', '<', 'total_minor')
                ->orWhereRaw('(SELECT COALESCE(SUM(a.amount_received_minor), 0) FROM empty_leg_payment_attempts a WHERE a.booking_id = empty_leg_bookings.id AND a.status = \'succeeded\' AND a.amount_received_minor > 0 AND UPPER(a.amount_received_currency) = UPPER(a.currency) AND UPPER(a.currency) = UPPER(empty_leg_bookings.currency)) < empty_leg_bookings.total_minor');
        });
    }

    private function integrityDocumentCounts(): array
    {
        $counts = ['available' => 0, 'signed_available' => 0];
        \App\Modelos\EmptyLegContractDocument::query()->where(function (Builder $query): void {
            $query->whereNotNull('pdf_private_path')->orWhereNotNull('signed_pdf_private_path');
        })->orderBy('id')->chunkById(100, function ($documents) use (&$counts): void {
            foreach ($documents as $document) {
                if ($this->contracts->isDocumentIntegrityValid($document)) $counts['available']++;
                if ($this->contracts->isDocumentIntegrityValid($document, true)) $counts['signed_available']++;
            }
        });

        return $counts;
    }
}
