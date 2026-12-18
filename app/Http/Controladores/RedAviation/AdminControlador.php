<?php

namespace App\Http\Controladores\RedAviation;

use App\Dominio\Sobrecargo\CrewAssignmentStatus;
use App\Http\Controladores\ControladorBase;
use App\Modelos\AccessPayment;
use App\Modelos\Aeronave;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\AsignacionSobrecargo;
use App\Modelos\BanderaAntiBroker;
use App\Modelos\CatalogoDisponibilidadEstatus;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Demo;
use App\Modelos\DocumentoAeronave;
use App\Modelos\LineaTiempoOperacion;
use App\Modelos\Operacion;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\Rol;
use App\Modelos\SobrecargoDisponibilidad;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Suscripcion;
use App\Modelos\SuscripcionAeronave;
use App\Modelos\Usuario;
use App\Servicios\Administracion\AdminAircraftFleetProfiler;
use App\Servicios\Administracion\AdminAuditServicio;
use App\Servicios\Administracion\AdminCotizacionesServicio;
use App\Servicios\Administracion\AdminDashboardServicio;
use App\Servicios\Administracion\AdminDocumentosServicio;
use App\Servicios\Administracion\AdminReportesServicio;
use App\Servicios\Administracion\AdminSettingsServicio;
use App\Servicios\Administracion\AdminVuelosServicio;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Aeronaves\AircraftStateService;
use App\Servicios\Billing\BillingConsistencyServicio;
use App\Servicios\Operaciones\ReservationLifecycleService;
use App\Servicios\RedAviation\KpiSaasServicio;
use App\Servicios\RedAviation\VisibilidadServicio;
use App\Servicios\Sobrecargo\CrewOperationalAuditService;
use App\Servicios\Sobrecargo\CrewOperationalMetricsService;
use App\Servicios\Sobrecargo\CrewOperationalNotificationService;
use App\Servicios\Sobrecargo\CrewOperationWorkflowService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Shuchkin\SimpleXLS;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminControlador extends ControladorBase
{
    private const AIRCRAFT_FLEET_SELECT_COLUMNS = [
        'id',
        'provider_id',
        'model',
        'manufacturer',
        'category',
        'model_year',
        'registration',
        'capacity',
        'base_airport',
        'base_airport_id',
        'range_km',
        'speed_kmh',
        'coverage',
        'amenities',
        'hourly_rate',
        'airport_expenses_usd',
        'minimum_hours',
        'minimum_route_price',
        'climb_descent_minutes',
        'operational_cost',
        'fuel_burn_gph',
        'engine_reserve_rate',
        'insurance_rate',
        'maintenance_rate',
        'crew_rate',
        'repositioning_fee',
        'overnight_fee',
        'currency',
        'status',
        'is_active',
        'operational_status',
        'validation_status',
        'activated_at',
        'approved_at',
        'billing_status',
        'billing_plan_id',
        'subscription_status',
        'subscription_started_at',
        'subscription_ends_at',
        'last_payment_at',
        'security_filter',
        'security_score',
        'airworthiness_status',
        'last_maintenance_at',
        'engine_run_at',
        'captain_training_at',
        'lodging_location',
        'client_fbo',
        'dispatch_center',
        'dispatch_notes',
        'security_notes',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly AircraftAvailabilityService $aircraftAvailabilityService,
        private readonly ReservationLifecycleService $reservationLifecycleService,
        private readonly KpiSaasServicio $kpiSaasServicio,
        private readonly VisibilidadServicio $visibilidadServicio,
        private readonly AdminDashboardServicio $adminDashboardServicio,
        private readonly AdminAuditServicio $adminAuditServicio,
        private readonly AdminSettingsServicio $adminSettingsServicio,
        private readonly AdminReportesServicio $adminReportesServicio,
        private readonly AdminCotizacionesServicio $adminCotizacionesServicio,
        private readonly AdminVuelosServicio $adminVuelosServicio,
        private readonly AdminDocumentosServicio $adminDocumentosServicio,
        private readonly AircraftStateService $aircraftStateService,
        private readonly CrewOperationalAuditService $crewAudit,
        private readonly CrewOperationalNotificationService $crewNotifications,
        private readonly CrewOperationalMetricsService $crewMetrics,
        private readonly CrewOperationWorkflowService $crewOperationWorkflowService,
        private readonly BillingConsistencyServicio $billingConsistencyServicio,
    ) {}

    public function dashboard(Request $request)
    {
        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'currency' => ['nullable', 'string', 'max:10'],
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
        ]);

        return $this->ok($this->adminDashboardServicio->build($filters));
    }

    public function auditLogs(Request $request)
    {
        $filters = $request->validate([
            'admin_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'action' => ['nullable', 'string', 'max:150'],
            'module' => ['nullable', 'string', 'max:150'],
            'entity' => ['nullable', 'string', 'max:150'],
            'entity_id' => ['nullable', 'string', 'max:120'],
            'result' => ['nullable', 'string', 'max:60'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok([
            'audit_logs' => $this->adminAuditServicio->query($filters),
        ]);
    }

    public function crewMetrics(Request $request)
    {
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['today', 'week', 'month', 'custom'])],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'crew_member_id' => ['nullable', 'integer', 'exists:users,id'],
            'base' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:80'],
            'incident_severity' => ['nullable', Rule::in(['baja', 'media', 'alta', 'critica'])],
            'operation_type' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->ok($this->crewMetrics->build($filters));
    }

    public function settings()
    {
        return $this->ok([
            'settings' => $this->adminSettingsServicio->listVisible(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $payload = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*.key' => ['required', 'string', 'max:150'],
            'settings.*.value' => ['nullable'],
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $result = $this->adminSettingsServicio->updateMany($payload['settings'], $payload['reason']);

        if (! empty($result['changes'])) {
            $this->writeAudit(
                $request,
                'admin_settings_updated',
                'admin_settings',
                'Configuración administrativa actualizada.',
                [
                    'entity' => 'system_settings',
                    'entity_id' => collect($result['changes'])->pluck('key')->implode(','),
                    'reason' => $payload['reason'],
                    'before' => collect($result['changes'])->mapWithKeys(fn (array $change) => [$change['key'] => $change['before']])->all(),
                    'after' => collect($result['changes'])->mapWithKeys(fn (array $change) => [$change['key'] => $change['after']])->all(),
                ],
            );
            Cache::flush();
        }

        return $this->ok([
            'settings' => $result['settings'],
            'changes' => $result['changes'],
        ]);
    }

    public function reports(Request $request)
    {
        $filters = $request->validate([
            'report_type' => ['nullable', 'string', 'max:80'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'status' => ['nullable', 'string', 'max:80'],
            'currency' => ['nullable', 'string', 'max:10'],
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
            'client_id' => ['nullable', 'integer', 'exists:users,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok($this->adminReportesServicio->build($filters));
    }

    public function quotes(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:80'],
            'client_id' => ['nullable', 'integer', 'exists:users,id'],
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'origin' => ['nullable', 'string', 'max:50'],
            'destination' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok([
            'quotes' => $this->adminCotizacionesServicio->list($filters),
        ]);
    }

    public function showQuote(Cotizacion $quote)
    {
        return $this->ok([
            'quote' => $this->adminCotizacionesServicio->detail($quote),
        ]);
    }

    public function flights(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:80'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
            'client_id' => ['nullable', 'integer', 'exists:users,id'],
            'crew_id' => ['nullable', 'integer', 'exists:users,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok([
            'flights' => $this->adminVuelosServicio->list($filters),
        ]);
    }

    public function showFlight(SolicitudVuelo $flight)
    {
        return $this->ok([
            'flight' => $this->adminVuelosServicio->detail($flight),
        ]);
    }

    public function documents(Request $request)
    {
        $filters = $request->validate([
            'review_status' => ['nullable', 'string', 'max:80'],
            'expires_before' => ['nullable', 'date'],
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $startedAt = microtime(true);
        Log::info('admin.documents.start', [
            'provider_id' => isset($filters['provider_id']) ? (int) $filters['provider_id'] : null,
            'aircraft_id' => isset($filters['aircraft_id']) ? (int) $filters['aircraft_id'] : null,
            'per_page' => isset($filters['per_page']) ? (int) $filters['per_page'] : null,
            'page' => isset($filters['page']) ? (int) $filters['page'] : null,
            'admin_user_id' => optional($request->user())->id,
        ]);

        $documents = $this->adminDocumentosServicio->list($filters);

        Log::info('admin.documents.query_done', [
            'provider_id' => isset($filters['provider_id']) ? (int) $filters['provider_id'] : null,
            'aircraft_id' => isset($filters['aircraft_id']) ? (int) $filters['aircraft_id'] : null,
            'rows' => $documents->count(),
            'total' => $documents->total(),
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        return $this->ok([
            'documents' => $documents,
        ]);
    }

    public function showDocument(string $document)
    {
        return $this->ok([
            'document' => $this->adminDocumentosServicio->show($document),
        ]);
    }

    public function approveDocument(Request $request, string $document)
    {
        $payload = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $result = $this->adminDocumentosServicio->approve($document, $payload['reason']);
        $this->writeAudit($request, 'admin_document_approved', 'admin_documents', 'Documento aprobado por administración.', [
            'entity' => 'document',
            'entity_id' => $document,
            'reason' => $payload['reason'],
            'before' => $result['before'],
            'after' => $result['after'],
        ]);

        return $this->ok($result);
    }

    public function rejectDocument(Request $request, string $document)
    {
        $payload = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $result = $this->adminDocumentosServicio->reject($document, $payload['reason']);
        $this->writeAudit($request, 'admin_document_rejected', 'admin_documents', 'Documento rechazado por administración.', [
            'entity' => 'document',
            'entity_id' => $document,
            'reason' => $payload['reason'],
            'before' => $result['before'],
            'after' => $result['after'],
        ]);

        return $this->ok($result);
    }

    public function requestDocumentCorrection(Request $request, string $document)
    {
        $payload = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $result = $this->adminDocumentosServicio->requestCorrection($document, $payload['reason']);
        $this->writeAudit($request, 'admin_document_correction_requested', 'admin_documents', 'Corrección documental solicitada por administración.', [
            'entity' => 'document',
            'entity_id' => $document,
            'reason' => $payload['reason'],
            'before' => $result['before'],
            'after' => $result['after'],
        ]);

        return $this->ok($result);
    }

    public function downloadDocument(Request $request, string $document)
    {
        $this->writeAudit($request, 'admin_document_downloaded', 'admin_documents', 'Descarga administrativa de documento sensible.', [
            'entity' => 'document',
            'entity_id' => $document,
        ]);

        return $this->adminDocumentosServicio->download($document);
    }

    public function aircraftCalendar(Request $request)
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'company_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['nullable', 'integer', 'exists:aircraft,id'],
        ]);

        $from = Carbon::parse($data['start_date'])->startOfDay();
        $to = Carbon::parse($data['end_date'])->endOfDay();
        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;
        $aircraftId = isset($data['aircraft_id']) ? (int) $data['aircraft_id'] : null;

        $aircraftCollection = Aeronave::query()
            ->select([
                'aircraft.id',
                'aircraft.provider_id',
                'aircraft.model',
                'aircraft.registration',
                'aircraft.category',
                'aircraft.capacity',
                'aircraft.base_airport',
                'aircraft.status',
            ])
            ->with(['provider:id,company_name,commercial_name'])
            ->when($companyId, fn ($query) => $query->where('provider_id', $companyId))
            ->when($aircraftId, fn ($query) => $query->whereKey($aircraftId))
            ->orderBy('provider_id')
            ->orderBy('registration')
            ->orderBy('model')
            ->get();

        $aircraftIds = $aircraftCollection->pluck('id')->filter()->values();

        if ($aircraftIds->isEmpty()) {
            return $this->ok([
                'calendar' => [],
                'aircraft' => [],
                'companies' => [],
                'filters' => [
                    'start_date' => $from->toDateString(),
                    'end_date' => $to->toDateString(),
                    'company_id' => $companyId,
                    'aircraft_id' => $aircraftId,
                ],
                'summary' => [
                    'total_aircraft' => 0,
                    'available_aircraft' => 0,
                    'occupied_aircraft' => 0,
                    'maintenance_aircraft' => 0,
                    'upcoming_flights_today' => 0,
                    'flights_by_company' => [],
                ],
            ]);
        }

        $blocks = AircraftAvailabilityBlock::query()
            ->with([
                'aircraft:id,provider_id,model,registration,category,status',
                'aircraft.provider:id,company_name,commercial_name',
                'reservation:id,client_id,provider_id,aircraft_id,flight_request_id,reservation_code,status,confirmed_at,cancelled_at',
                'reservation.client:id,name',
                'reservation.flightRequest:id,origin,destination,departure_datetime,return_datetime,payment_status,status',
                'reservation.legs:id,reservation_id,origin,destination,departure_datetime,arrival_datetime',
                'reservation.latestPayment',
            ])
            ->whereIn('aircraft_id', $aircraftIds)
            ->where('start_datetime', '<', $to)
            ->where('end_datetime', '>', $from)
            ->orderBy('start_datetime')
            ->get();

        $events = $blocks
            ->map(fn (AircraftAvailabilityBlock $block) => $this->formatAircraftCalendarEvent($block))
            ->filter()
            ->values();

        $aircraftPayload = $aircraftCollection
            ->map(fn (Aeronave $aircraft) => [
                'id' => $aircraft->id,
                'company_id' => $aircraft->provider_id,
                'company_name' => $aircraft->provider?->commercial_name ?: $aircraft->provider?->company_name ?: 'Operador sin nombre',
                'aircraft_name' => $this->resolveAircraftDisplayName($aircraft),
                'registration' => (string) ($aircraft->registration ?? ''),
                'model' => (string) ($aircraft->model ?? ''),
                'category' => (string) ($aircraft->category ?? ''),
                'status' => (string) ($aircraft->status ?? ''),
                'base_airport' => (string) ($aircraft->base_airport ?? ''),
            ])
            ->values();

        $companies = $aircraftCollection
            ->map(function (Aeronave $aircraft) {
                return [
                    'id' => $aircraft->provider_id,
                    'name' => $aircraft->provider?->commercial_name ?: $aircraft->provider?->company_name ?: 'Operador sin nombre',
                ];
            })
            ->filter(fn (array $company) => ! empty($company['id']))
            ->unique('id')
            ->sortBy('name')
            ->values();

        $activeEvents = $events->filter(fn (array $event) => ($event['block_status'] ?? '') === 'active');
        $occupiedAircraftIds = $activeEvents->pluck('aircraft_id')->unique()->values();
        $maintenanceAircraftIds = $activeEvents
            ->filter(fn (array $event) => in_array($event['status'], ['maintenance', 'out_of_service'], true))
            ->pluck('aircraft_id')
            ->unique()
            ->values();
        $today = now()->toDateString();

        return $this->ok([
            'calendar' => $events,
            'aircraft' => $aircraftPayload,
            'companies' => $companies,
            'filters' => [
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
                'company_id' => $companyId,
                'aircraft_id' => $aircraftId,
            ],
            'summary' => [
                'total_aircraft' => $aircraftCollection->count(),
                'available_aircraft' => max($aircraftCollection->count() - $occupiedAircraftIds->count(), 0),
                'occupied_aircraft' => $occupiedAircraftIds->count(),
                'maintenance_aircraft' => $maintenanceAircraftIds->count(),
                'upcoming_flights_today' => $events
                    ->filter(fn (array $event) => ($event['start_date'] ?? '') === $today)
                    ->count(),
                'flights_by_company' => $events
                    ->groupBy('company_id')
                    ->map(function ($companyEvents, $providerId) {
                        $first = collect($companyEvents)->first();

                        return [
                            'company_id' => $providerId ? (int) $providerId : null,
                            'company_name' => $first['company_name'] ?? 'Operador sin nombre',
                            'total' => count($companyEvents),
                        ];
                    })
                    ->values(),
            ],
        ]);
    }

    public function operationsDashboard(Request $request)
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:providers,id'],
        ]);

        return $this->ok([
            'dashboard' => $this->reservationLifecycleService->operationsDashboard(
                isset($data['company_id']) ? (int) $data['company_id'] : null
            ),
        ]);
    }

    public function operationsHistory(Request $request)
    {
        $data = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok([
            'history' => $this->reservationLifecycleService->operationsHistory((int) ($data['per_page'] ?? 30)),
        ]);
    }

    public function operationsNotifications(Request $request)
    {
        $data = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->ok([
            'notifications' => $this->reservationLifecycleService->adminNotifications((int) ($data['per_page'] ?? 20)),
        ]);
    }

    public function rescheduleReservation(Request $request, Reserva $reservation)
    {
        $data = $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'aircraft_id' => ['required', 'integer', 'exists:aircraft,id'],
            'assigned_aircraft_model' => ['nullable', 'string', 'max:255'],
            'aircraft_model' => ['nullable', 'string', 'max:255'],
            'origin' => ['required_without:legs', 'nullable', 'string', 'max:12'],
            'destination' => ['required_without:legs', 'nullable', 'string', 'max:12'],
            'departure_datetime' => ['required_without:legs', 'nullable', 'date'],
            'return_datetime' => ['nullable', 'date', 'after:departure_datetime'],
            'legs' => ['nullable', 'array', 'min:1'],
            'legs.*.origin' => ['required', 'string', 'max:12'],
            'legs.*.destination' => ['required', 'string', 'max:12'],
            'legs.*.departure_datetime' => ['required', 'date'],
            'legs.*.arrival_datetime' => ['required', 'date', 'after:legs.*.departure_datetime'],
        ]);

        try {
            $reservation = $this->reservationLifecycleService->rescheduleReservation(
                $reservation,
                $data,
                $request->user()
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'code' => 'AIRCRAFT_NOT_AVAILABLE',
                'message' => $exception->getMessage(),
            ], 409);
        }

        return $this->ok([
            'reservation' => $reservation,
        ]);
    }

    public function cancelReservation(Request $request, Reserva $reservation)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $reservation = $this->reservationLifecycleService->cancelReservation(
            $reservation,
            (string) ($data['reason'] ?? ''),
            $request->user()
        );

        return $this->ok([
            'reservation' => $reservation,
        ]);
    }

    public function createAircraftAvailabilityBlock(Request $request)
    {
        $data = $request->validate([
            'aircraft_id' => ['required', 'integer', 'exists:aircraft,id'],
            'start_datetime' => ['required', 'date'],
            'end_datetime' => ['required', 'date', 'after:start_datetime'],
            'block_type' => ['nullable', Rule::in(['maintenance', 'inspection', 'out_of_service', 'manual_block'])],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $block = $this->reservationLifecycleService->createManualAircraftBlock(
                Aeronave::query()->findOrFail($data['aircraft_id']),
                $data,
                $request->user()
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'code' => 'AIRCRAFT_NOT_AVAILABLE',
                'message' => $exception->getMessage(),
            ], 409);
        }

        return $this->ok([
            'block' => $block,
        ], 201);
    }

    public function releaseAircraftAvailabilityBlock(Request $request, AircraftAvailabilityBlock $block)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $released = $this->reservationLifecycleService->releaseAircraftBlock(
            $block,
            (string) ($data['reason'] ?? ''),
            $request->user()
        );

        return $this->ok([
            'block' => $released,
        ]);
    }

    public function users()
    {
        $users = Usuario::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'created_at',
                'role',
                'operational_role',
                'provider_id',
                'status',
                'access_status',
                'trial_started_at',
                'trial_ends_at',
                'free_quote_limit',
                'free_quotes_used',
                'has_paid_access',
                'paid_access_at',
                'access_payment_id',
                'access_expires_at',
                'identity_verification_status',
                'identity_verified',
                'biometric_image_saved',
                'biometric_selfie_path',
                'biometric_selfie_disk',
                'biometric_selfie_uploaded_at',
                'updated_at',
            ])
            ->with([
                'roles:id,code,name',
                'profile:id,user_id,company_name,city,base_airport,tax_data',
                'provider:id,user_id,company_name,commercial_name,approval_status',
                'ownedProvider:id,user_id,company_name,commercial_name,approval_status',
                'demo:id,user_id,status,started_at,expires_at',
                'activeSuscripcion' => fn ($query) => $query->select([
                    'subscriptions.id',
                    'subscriptions.user_id',
                    'subscriptions.plan_id',
                    'subscriptions.status',
                    'subscriptions.started_at',
                    'subscriptions.expires_at',
                ]),
                'activeSuscripcion.plan:id,name,code,billing_cycle',
            ])
            ->latest('id')
            ->paginate(20);

        return $this->ok([
            'users' => $users->through(fn (Usuario $user) => $this->serializeAdminUserSummary($user)),
        ]);
    }

    public function clients()
    {
        $clients = Usuario::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'created_at',
                'role',
                'operational_role',
                'provider_id',
                'status',
                'access_status',
                'trial_started_at',
                'trial_ends_at',
                'free_quote_limit',
                'free_quotes_used',
                'has_paid_access',
                'paid_access_at',
                'access_payment_id',
                'access_expires_at',
                'identity_verification_status',
                'identity_verified',
                'biometric_image_saved',
                'biometric_selfie_path',
                'biometric_selfie_disk',
                'biometric_selfie_uploaded_at',
                'updated_at',
            ])
            ->where(function ($query) {
                $query
                    ->where('role', Usuario::ROLE_CLIENT)
                    ->orWhere('operational_role', Usuario::ROLE_CLIENT);
            })
            ->with([
                'profile:id,user_id,company_name,city,base_airport',
                'demo:id,user_id,status,started_at,expires_at',
            ])
            ->latest('id')
            ->paginate(20);

        return $this->ok([
            'clients' => $clients->through(fn (Usuario $user) => $this->serializeAdminClientSummary($user)),
        ]);
    }

    public function showUser(Usuario $user)
    {
        $user = Usuario::query()->findOrFail($user->id);

        $user->load([
            'roles:id,code,name',
            'profile:id,user_id,company_name,business_type,country,city,base_airport,base_airport_id,address,avatar,avatar_url,tax_data,birth_date,nationality,document_type,document_number,document_expiration,identity_validation_required,ine_curp,ine_cic,ine_ocr,ine_scan_raw,ine_scan_status,ine_front_path,ine_back_path',
            'demo:id,user_id,status,started_at,expires_at',
            'activeSuscripcion' => fn ($query) => $query->select([
                'subscriptions.id',
                'subscriptions.user_id',
                'subscriptions.plan_id',
                'subscriptions.status',
                'subscriptions.started_at',
                'subscriptions.expires_at',
            ]),
            'activeSuscripcion.plan:id,name,code,billing_cycle,price_monthly,price_yearly,max_aircraft,max_users,has_priority,has_concierge,has_reports,is_enterprise',
            'identityVerifications' => fn ($query) => $query->latest()->select([
                'id',
                'user_id',
                'provider',
                'template_type',
                'identity_verified',
                'status',
                'face_confidence',
                'face_match_score',
                'liveness_score',
                'brightness',
                'sharpness',
                'yaw',
                'pitch',
                'roll',
                'face_occluded',
                'image_path',
                'created_at',
            ]),
            'provider:id,user_id,company_name,commercial_name,approval_status,notes',
            'provider.user:id,name,email,phone,status',
            'provider.aircraft:id,provider_id,model,registration,status,category,capacity',
            'provider.companyDocuments:id,provider_id,name,status,expires_at',
            'ownedProvider:id,user_id,company_name,commercial_name,approval_status,notes',
        ]);

        return $this->ok([
            'user' => $this->serializeAdminUserDetail($user),
        ]);
    }

    public function roles()
    {
        return $this->ok([
            'roles' => Cache::remember('admin:red-aviation:active-roles', now()->addMinutes(5), fn () => Rol::query()
                ->select(['id', 'code', 'name', 'type', 'description', 'is_active'])
                ->where('is_active', true)
                ->orderBy('name')
                ->get()),
        ]);
    }

    public function storeUser(Request $request)
    {
        abort_if($request->input('role') === 'sobrecargo', 409, 'Aprueba primero la identidad y la candidatura desde la revisión administrativa.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:8'],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => ['required', Rule::in([
                Usuario::ROLE_CLIENT,
                Usuario::ROLE_PROVIDER,
                Usuario::ROLE_ADMIN,
                Usuario::ROLE_SOBRECARGO,
            ])],
            'provider_id' => ['nullable', 'exists:providers,id'],
            'status' => ['sometimes', 'in:active,inactive,blocked'],
        ]);

        $plainPassword = $data['password'] ?? Str::password(12);
        $user = Usuario::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($plainPassword),
            'phone' => $data['phone'] ?? null,
            'provider_id' => $data['provider_id'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);

        $this->syncUserRoles($user, $data['role']);
        $this->ensureProviderRecord($user, $data);
        if (empty($data['password'])) {
            \Illuminate\Support\Facades\Password::broker()->sendResetLink(['email' => $user->email]);
        }
        $this->writeAudit($request, 'admin_user_created', 'admin_users', sprintf(
            'Admin creo al usuario %s con rol %s.',
            $user->email,
            $data['role']
        ));

        return $this->ok([
            'user' => $this->serializeAdminUserSummary(
                $user->fresh([
                    'roles:id,code,name',
                    'profile:id,user_id,company_name,city,base_airport,tax_data',
                    'provider:id,user_id,company_name,commercial_name,approval_status',
                    'ownedProvider:id,user_id,company_name,commercial_name,approval_status',
                    'demo:id,user_id,status,started_at,expires_at',
                    'activeSuscripcion' => fn ($query) => $query->select([
                        'subscriptions.id',
                        'subscriptions.user_id',
                        'subscriptions.plan_id',
                        'subscriptions.status',
                        'subscriptions.started_at',
                        'subscriptions.expires_at',
                    ]),
                    'activeSuscripcion.plan:id,name,code,billing_cycle',
                ])
            ),
            'message' => 'Usuario creado. Puede establecer su contraseña mediante el enlace de recuperación.',
        ], 201);
    }

    public function updateUser(Request $request, Usuario $user)
    {
        abort_if($request->input('role') === 'sobrecargo' && ! $user->hasRole('sobrecargo'), 409, 'Aprueba primero la identidad y la candidatura desde la revisión administrativa.');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => ['sometimes', Rule::in([
                Usuario::ROLE_CLIENT,
                Usuario::ROLE_PROVIDER,
                Usuario::ROLE_ADMIN,
                Usuario::ROLE_SOBRECARGO,
            ])],
            'provider_id' => ['nullable', 'exists:providers,id'],
            'status' => ['sometimes', 'in:active,inactive,blocked'],
        ]);

        $user->update(collect($data)->except('role')->all());

        if (isset($data['role'])) {
            $this->syncUserRoles($user, $data['role']);
            $this->ensureProviderRecord($user, $data);
        } elseif (array_key_exists('provider_id', $data)) {
            $user->forceFill(['provider_id' => $data['provider_id']])->save();
        }

        $this->writeAudit($request, 'admin_user_updated', 'admin_users', sprintf(
            'Admin actualizo al usuario %s.',
            $user->email
        ));

        return $this->ok([
            'user' => $this->serializeAdminUserSummary(
                $user->fresh([
                    'roles:id,code,name',
                    'profile:id,user_id,company_name,city,base_airport,tax_data',
                    'provider:id,user_id,company_name,commercial_name,approval_status',
                    'ownedProvider:id,user_id,company_name,commercial_name,approval_status',
                    'demo:id,user_id,status,started_at,expires_at',
                    'activeSuscripcion' => fn ($query) => $query->select([
                        'subscriptions.id',
                        'subscriptions.user_id',
                        'subscriptions.plan_id',
                        'subscriptions.status',
                        'subscriptions.started_at',
                        'subscriptions.expires_at',
                    ]),
                    'activeSuscripcion.plan:id,name,code,billing_cycle',
                ])
            ),
        ]);
    }

    public function destroyUser(Request $request, Usuario $user)
    {
        if ($request->user()?->is($user)) {
            return response()->json([
                'success' => false,
                'message' => 'No puedes eliminar tu propio usuario administrador.',
            ], 422);
        }

        $hasOperationalHistory = Operacion::query()->where('sobrecargo_user_id', $user->id)->exists()
            || AsignacionSobrecargo::query()->where('sobrecargo_user_id', $user->id)->exists()
            || DB::table('crew_operation_incidents')->where('crew_id', $user->id)->exists();
        if ($hasOperationalHistory) {
            return response()->json([
                'success' => false,
                'message' => 'El usuario tiene historial operativo y no puede eliminarse. Desactivalo para conservar la trazabilidad.',
            ], 409);
        }

        \App\Servicios\Reservas\CommercialHistoryGuard::user($user->id);
        $email = $user->email;
        $user->delete();

        $this->writeAudit($request, 'admin_user_deleted', 'admin_users', sprintf(
            'Admin elimino al usuario %s.',
            $email
        ));

        return $this->ok([
            'message' => 'Usuario eliminado correctamente.',
        ]);
    }

    public function anonymizeUser(Request $request, Usuario $user)
    {
        if ($request->user()?->is($user)) {
            return response()->json([
                'success' => false,
                'message' => 'No puedes anonimizar tu propio usuario administrador.',
            ], 422);
        }

        if (! $user->hasRole(Usuario::ROLE_CLIENT)) {
            return response()->json([
                'success' => false,
                'message' => 'Por ahora solo los usuarios cliente pueden anonimizarse desde este modulo.',
            ], 422);
        }

        $anonymizedEmail = sprintf('anon+client-%d-%s@redaviation.invalid', $user->id, now()->format('YmdHis'));
        $anonymizedName = sprintf('Cliente anonimizado #%d', $user->id);

        DB::transaction(function () use ($user, $anonymizedEmail, $anonymizedName) {
            $user->demo()->update([
                'status' => 'inactive',
                'expires_at' => now(),
            ]);

            $user->subscriptions()->whereIn('status', ['active', 'pending', 'past_due'])->update([
                'status' => 'cancelled',
                'payment_status' => DB::raw("CASE WHEN payment_status = 'paid' THEN payment_status ELSE 'cancelled' END"),
                'cancelled_at' => now(),
                'renews_at' => null,
            ]);

            $user->paymentMethods()->delete();
            $user->apiTokens()->delete();

            $user->identityVerifications()->update([
                'status' => 'anonymized',
                'identity_verified' => false,
                'face_confidence' => null,
                'face_match_score' => null,
                'liveness_score' => null,
                'brightness' => null,
                'sharpness' => null,
                'yaw' => null,
                'pitch' => null,
                'roll' => null,
                'face_occluded' => null,
                'image_path' => null,
                'aws_request_id' => null,
            ]);

            $user->profile()?->update([
                'company_name' => 'Cliente anonimizado',
                'business_type' => null,
                'birth_date' => null,
                'nationality' => null,
                'document_type' => null,
                'document_number' => null,
                'document_expiration' => null,
                'identity_validation_required' => false,
                'ine_curp' => null,
                'ine_cic' => null,
                'ine_ocr' => null,
                'ine_scan_raw' => null,
                'ine_scan_status' => 'anonymized',
                'ine_front_path' => null,
                'ine_back_path' => null,
                'tax_data' => null,
                'country' => null,
                'city' => null,
                'base_airport' => null,
                'base_airport_id' => null,
                'address' => null,
                'avatar' => null,
                'avatar_url' => null,
            ]);

            $user->forceFill([
                'name' => $anonymizedName,
                'email' => $anonymizedEmail,
                'password' => Hash::make(Str::password(32)),
                'phone' => null,
                'status' => 'inactive',
                'remember_token' => null,
                'contact_strikes' => 0,
                'contact_blocked_until' => null,
                'identity_verification_status' => 'anonymized',
                'identity_verification_message' => 'Datos personales anonimizados por administracion.',
                'identity_verified' => false,
                'face_detected' => false,
                'face_match_score' => null,
                'liveness_score' => null,
                'image_storage_score' => null,
                'biometric_image_saved' => false,
                'biometric_captured_at' => null,
                'biometric_provider' => null,
                'biometric_template_type' => null,
                'biometric_selfie_path' => null,
                'access_status' => 'anonymized',
                'trial_started_at' => null,
                'trial_ends_at' => null,
                'free_quote_limit' => 0,
                'free_quotes_used' => 0,
                'has_paid_access' => false,
                'paid_access_at' => null,
                'access_payment_id' => null,
                'access_expires_at' => null,
            ])->save();
        });

        $this->writeAudit($request, 'admin_user_anonymized', 'admin_users', sprintf(
            'Admin anonimizo al usuario cliente %s.',
            $user->id
        ));

        return $this->ok([
            'message' => 'Cliente anonimizado correctamente. Se conservaron historiales operativos y de pago sin datos personales.',
            'user' => $this->serializeAdminUserSummary(
                $user->fresh([
                    'roles:id,code,name',
                    'profile:id,user_id,company_name,city,base_airport,tax_data',
                    'provider:id,user_id,company_name,commercial_name,approval_status',
                    'ownedProvider:id,user_id,company_name,commercial_name,approval_status',
                    'demo:id,user_id,status,started_at,expires_at',
                    'activeSuscripcion' => fn ($query) => $query->select([
                        'subscriptions.id',
                        'subscriptions.user_id',
                        'subscriptions.plan_id',
                        'subscriptions.status',
                        'subscriptions.started_at',
                        'subscriptions.expires_at',
                    ]),
                    'activeSuscripcion.plan:id,name,code,billing_cycle',
                ])
            ),
        ]);
    }

    public function blockUser(Request $request, Usuario $user)
    {
        $user->update(['status' => 'blocked']);

        $this->writeAudit($request, 'admin_user_blocked', 'admin_users', sprintf(
            'Admin bloqueo al usuario %s.',
            $user->email
        ));

        return $this->ok([
            'user' => $user->fresh(['roles', 'profile', 'provider', 'demo', 'activeSuscripcion.plan']),
        ]);
    }

    public function activateUser(Request $request, Usuario $user)
    {
        $user->update(['status' => 'active']);

        $this->writeAudit($request, 'admin_user_activated', 'admin_users', sprintf(
            'Admin activo al usuario %s.',
            $user->email
        ));

        return $this->ok([
            'user' => $user->fresh(['roles', 'profile', 'provider', 'demo', 'activeSuscripcion.plan']),
        ]);
    }

    public function grantUserTrial(Request $request, Usuario $user)
    {
        if (! $user->hasRole(Usuario::ROLE_CLIENT)) {
            return response()->json([
                'success' => false,
                'message' => 'Solo los usuarios cliente pueden recibir demo comercial.',
            ], 422);
        }

        $demo = Demo::updateOrCreate(
            ['user_id' => $user->id],
            [
                'started_at' => now(),
                'expires_at' => now()->addDays(15),
                'status' => 'active',
            ]
        );

        $this->writeAudit($request, 'admin_user_trial_granted', 'admin_users', sprintf(
            'Admin activo demo comercial para el usuario %s hasta %s.',
            $user->email,
            optional($demo->expires_at)?->toDateTimeString() ?? 'sin fecha'
        ));

        return $this->ok([
            'message' => 'Demo comercial activada correctamente.',
            'demo' => $demo,
            'access' => $user->fresh(['demo', 'activeSuscripcion.plan'])->accessStatus(),
            'user' => $user->fresh(['roles', 'profile', 'provider', 'demo', 'activeSuscripcion.plan']),
        ], 201);
    }

    public function revokeCommercialAccess(Request $request, Usuario $user)
    {
        if (! $user->hasRole(Usuario::ROLE_CLIENT)) {
            return response()->json([
                'success' => false,
                'message' => 'Solo los usuarios cliente pueden modificar acceso comercial.',
            ], 422);
        }

        $user->demo()->update([
            'status' => 'inactive',
            'expires_at' => now(),
        ]);

        $user->subscriptions()
            ->where('status', 'active')
            ->update([
                'status' => 'cancelled',
                'expires_at' => now(),
            ]);

        $this->writeAudit($request, 'admin_user_commercial_access_revoked', 'admin_users', sprintf(
            'Admin desactivo el acceso comercial para el usuario %s.',
            $user->email
        ));

        return $this->ok([
            'message' => 'Acceso comercial desactivado correctamente.',
            'access' => $user->fresh(['demo', 'activeSuscripcion.plan'])->accessStatus(),
            'user' => $user->fresh(['roles', 'profile', 'provider', 'demo', 'activeSuscripcion.plan']),
        ]);
    }

    public function resetUserPassword(Request $request, Usuario $user)
    {
        $status = \Illuminate\Support\Facades\Password::broker()->sendResetLink(['email' => $user->email]);
        if ($status !== \Illuminate\Support\Facades\Password::RESET_LINK_SENT) {
            return response()->json(['success' => false, 'message' => __($status)], 422);
        }
        $this->writeAudit($request, 'admin_user_password_reset_link', 'admin_users', 'Enlace de recuperación solicitado.');
        return $this->ok(['message' => 'Enviamos un enlace de recuperación al correo del usuario.']);
    }

    public function operators()
    {
        $operators = Proveedor::query()
            ->select([
                'id',
                'user_id',
                'company_name',
                'commercial_name',
                'approval_status',
                'notes',
                'created_at',
            ])
            ->with([
                'user:id,name,email,phone',
                'user.profile:id,user_id,company_name,base_airport',
            ])
            ->withCount([
                'aircraft as aircraft_count',
                'aircraft as active_aircraft_count' => fn ($query) => $query->where('status', 'active'),
                'aircraft as trial_aircraft_count' => fn ($query) => $query->where('status', 'trial_active'),
                'aircraft as pending_aircraft_count' => fn ($query) => $query->where('status', '!=', 'active'),
            ])
            ->latest('id')
            ->paginate(20);

        $operators->setCollection(
            $operators->getCollection()->map(function (Proveedor $provider) {
                return [
                    ...$provider->toArray(),
                    'base_airport' => $provider->user?->profile?->base_airport,
                    'contact_name' => $provider->user?->name,
                    'aircraft_metrics' => [
                        'aircraft' => (int) $provider->aircraft_count,
                        'active' => (int) $provider->active_aircraft_count,
                        'trial' => (int) $provider->trial_aircraft_count,
                        'pending' => (int) $provider->pending_aircraft_count,
                    ],
                ];
            })
        );

        return $this->ok(['operators' => $operators]);
    }

    public function sobrecargos(Request $request)
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $skipTotal = $request->boolean('skip_total');
        $crewQuery = Usuario::whereHas('roles', fn ($query) => $query->where('code', Usuario::ROLE_SOBRECARGO))
            ->with([
                'profile',
                'provider',
                'ownedProvider',
                'roles',
                'demo',
                'latestAccessPayment',
                'activeSuscripcion.plan',
            ])
            ->latest('id');

        return $this->ok([
            'sobrecargos' => $skipTotal
                ? $crewQuery->simplePaginate($perPage)
                : $crewQuery->paginate($perPage),
        ]);
    }

    public function updateSobrecargo(Request $request, Usuario $user)
    {
        if (! $user->hasRole(Usuario::ROLE_SOBRECARGO) && $user->operational_role !== Usuario::ROLE_SOBRECARGO) {
            return response()->json([
                'success' => false,
                'message' => 'El usuario seleccionado no corresponde a un sobrecargo.',
            ], 422);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:50'],
            'base' => ['nullable', 'string', 'max:100'],
            'base_airport' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'string', 'max:100'],
            'profile_state' => ['nullable', 'string', 'max:100'],
            'validation_status' => ['nullable', 'string', 'max:100'],
            'admin_notes' => ['nullable', 'string'],
        ]);

        $profile = $user->profile ?: $user->profile()->make(['user_id' => $user->id]);
        $taxData = $profile->tax_data ?? [];

        $nextProfileState = $data['profile_state'] ?? $data['validation_status'] ?? ($taxData['profile_state'] ?? 'Pendiente');
        $normalizedUserStatus = $this->normalizeSobrecargoUserStatus(
            $data['status'] ?? null,
            $nextProfileState,
            $user->status
        );

        $user->fill([
            'name' => $data['name'] ?? $user->name,
            'email' => $data['email'] ?? $user->email,
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $user->phone,
            'status' => $normalizedUserStatus,
            'operational_role' => $user->operational_role ?: Usuario::ROLE_SOBRECARGO,
        ])->save();

        $profile->fill([
            'city' => array_key_exists('base', $data) ? $data['base'] : $profile->city,
            'base_airport' => array_key_exists('base_airport', $data) || array_key_exists('base', $data)
                ? ($data['base_airport'] ?? $data['base'])
                : $profile->base_airport,
            'tax_data' => array_merge($taxData, [
                'profile_state' => $nextProfileState,
                'validation_status' => $data['validation_status'] ?? ($taxData['validation_status'] ?? $nextProfileState),
                'current_status' => match ($normalizedUserStatus) {
                    'active' => 'active',
                    'blocked' => 'suspended',
                    'inactive' => 'inactive',
                    default => $taxData['current_status'] ?? null,
                },
                'admin_notes' => array_key_exists('admin_notes', $data)
                    ? $data['admin_notes']
                    : ($taxData['admin_notes'] ?? null),
            ]),
        ]);
        $profile->save();

        $this->writeAudit($request, 'admin_crew_updated', 'admin_sobrecargos', sprintf(
            'Admin actualizo el expediente operativo del sobrecargo %s.',
            $user->email
        ));

        return $this->ok([
            'user' => $user->fresh(['roles', 'profile', 'provider']),
            'profile' => $profile->fresh(),
        ]);
    }

    public function crewAvailability(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'include_statuses' => ['nullable', 'boolean'],
        ]);

        $from = $data['from'] ?? now()->toDateString();
        $to = $data['to'] ?? now()->addDays(6)->toDateString();
        $includeStatuses = array_key_exists('include_statuses', $data)
            ? filter_var($data['include_statuses'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $statusCatalog = $includeStatuses
            ? CatalogoDisponibilidadEstatus::query()
                ->select([
                    'id',
                    'clave',
                    'nombre',
                    'descripcion',
                    'color',
                    'icono',
                    'orden',
                    'seleccionable_sobrecargo',
                    'seleccionable_admin',
                    'permite_asignacion',
                ])
                ->where('activo', true)
                ->orderBy('orden')
                ->get()
            : collect();

        $defaultStatus = $includeStatuses ? $statusCatalog->firstWhere('clave', 'POR_CONFIRMAR') : null;
        abort_if($includeStatuses && ! $defaultStatus, 500, 'No existe el estatus POR_CONFIRMAR.');

        $crewMembers = Usuario::query()
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.phone',
                'users.provider_id',
                'users.role',
                'users.operational_role',
                'users.status',
                'users.updated_at',
                'profiles.tax_data as profile_tax_data',
                'profiles.city as profile_city',
                'profiles.base_airport as profile_base_airport',
                'profiles.birth_date as profile_birth_date',
                'profiles.nationality as profile_nationality',
                'profiles.document_type as profile_document_type',
                'profiles.document_number as profile_document_number',
                'profiles.document_expiration as profile_document_expiration',
                'profiles.identity_validation_required as profile_identity_validation_required',
                'profiles.ine_scan_status as profile_ine_scan_status',
                'profiles.updated_at as profile_updated_at',
                'providers.id as related_provider_id',
                'providers.commercial_name as related_provider_commercial_name',
                'providers.company_name as related_provider_company_name',
                'providers.approval_status as related_provider_approval_status',
            ])
            ->whereHas('roles', fn ($query) => $query->where('code', Usuario::ROLE_SOBRECARGO))
            ->leftJoin('profiles', 'profiles.user_id', '=', 'users.id')
            ->leftJoin('providers', 'providers.id', '=', 'users.provider_id')
            ->with([
                'disponibilidadesSobrecargo' => fn ($query) => $query
                    ->select([
                        'id',
                        'sobrecargo_id',
                        'fecha',
                        'estatus_id',
                        'motivo',
                        'comentario',
                        'origen',
                        'operacion_id',
                        'created_by',
                        'aprobado_por',
                        'aprobado_at',
                        'created_at',
                        'updated_at',
                    ])
                    ->with(['estatus', 'aprobadoPor:id,name', 'createdBy:id,name'])
                    ->whereDate('fecha', '>=', $from)
                    ->whereDate('fecha', '<=', $to)
                    ->orderBy('fecha'),
            ])
            ->latest('users.id')
            ->get()
            ->map(function (Usuario $crew) use ($defaultStatus, $from, $to) {
                return $this->buildAdminCrewAvailabilityMemberPayload(
                    $crew,
                    $this->buildCrewAvailabilityRangePayload(
                        $crew->disponibilidadesSobrecargo->keyBy(fn (SobrecargoDisponibilidad $item) => $item->fecha?->toDateString()),
                        $from,
                        $to,
                        $defaultStatus
                    )->all()
                );
            })
            ->values();

        return $this->ok([
            'crew_members' => $crewMembers,
            'statuses' => $includeStatuses ? $this->formatAvailabilityStatusesCollection($statusCatalog, true) : [],
            'from' => $from,
            'to' => $to,
        ]);
    }

    public function storeCrewAvailability(Request $request)
    {
        $data = $request->validate([
            'sobrecargo_id' => ['required', 'exists:users,id'],
            'dias' => ['nullable', 'array'],
            'dias.*.fecha' => ['required_with:dias', 'date'],
            'dias.*.estatus_id' => ['nullable', 'integer'],
            'dias.*.status_id' => ['nullable', 'integer'],
            'dias.*.status_key' => ['nullable', 'string', 'max:50'],
            'dias.*.clave' => ['nullable', 'string', 'max:50'],
            'dias.*.status' => ['nullable', 'string', 'max:100'],
            'dias.*.state' => ['nullable', 'string', 'max:100'],
            'dias.*.motivo' => ['nullable', 'string', 'max:255'],
            'dias.*.comentario' => ['nullable', 'string'],
            'fecha' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'estatus_id' => ['nullable', 'integer'],
            'status_id' => ['nullable', 'integer'],
            'status_key' => ['nullable', 'string', 'max:50'],
            'clave' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'motivo' => ['nullable', 'string', 'max:255'],
            'comentario' => ['nullable', 'string'],
            'operacion_id' => ['nullable', 'exists:operations,id'],
        ]);

        $crew = Usuario::query()->findOrFail($data['sobrecargo_id']);
        abort_if(! $crew->hasRole(Usuario::ROLE_SOBRECARGO) && $crew->operational_role !== Usuario::ROLE_SOBRECARGO, 422, 'El usuario seleccionado no corresponde a un sobrecargo.');

        $saved = collect();

        if (! empty($data['dias'])) {
            foreach ($data['dias'] as $day) {
                $status = $this->resolveAdminAvailabilityStatus($day);
                $saved->push($this->upsertAdminCrewAvailability($request, $crew, $status, $day['fecha'], $day));
            }

            return $this->ok([
                'availability' => $saved->map(fn (SobrecargoDisponibilidad $item) => $this->formatAdminAvailabilityPayload($item))->values(),
            ], 201);
        }

        $status = $this->resolveAdminAvailabilityStatus($data);
        $startDate = $data['fecha'] ?? $data['from'] ?? null;
        $endDate = $data['to'] ?? $startDate;

        abort_if(! $startDate || ! $endDate, 422, 'Debes indicar una fecha o rango de fechas.');

        foreach (CarbonPeriod::create(Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->startOfDay()) as $date) {
            $saved->push($this->upsertAdminCrewAvailability($request, $crew, $status, $date->toDateString(), $data));
        }

        return $this->ok([
            'availability' => $saved->map(fn (SobrecargoDisponibilidad $item) => $this->formatAdminAvailabilityPayload($item))->values(),
        ], 201);
    }

    public function approveCrewAvailabilityBlock(Request $request, SobrecargoDisponibilidad $availability)
    {
        $status = CatalogoDisponibilidadEstatus::query()->where('clave', 'BLOQUEO_APROBADO')->firstOrFail();

        $availability->update([
            'estatus_id' => $status->id,
            'aprobado_por' => $request->user()->id,
            'aprobado_at' => now(),
            'updated_by' => $request->user()->id,
            'bitacora' => $this->appendAvailabilityLog($availability, $status, $request->user()->id, [
                'motivo' => 'Bloqueo aprobado',
                'comentario' => (string) $request->input('comentario', 'Aprobado por administracion.'),
            ]),
        ]);

        return $this->ok([
            'availability' => $this->formatAdminAvailabilityPayload($availability->fresh(['estatus', 'aprobadoPor:id,name', 'createdBy:id,name'])),
        ]);
    }

    public function rejectCrewAvailabilityBlock(Request $request, SobrecargoDisponibilidad $availability)
    {
        $status = CatalogoDisponibilidadEstatus::query()->where('clave', 'BLOQUEO_RECHAZADO')->firstOrFail();

        $availability->update([
            'estatus_id' => $status->id,
            'aprobado_por' => $request->user()->id,
            'aprobado_at' => now(),
            'updated_by' => $request->user()->id,
            'bitacora' => $this->appendAvailabilityLog($availability, $status, $request->user()->id, [
                'motivo' => 'Bloqueo rechazado',
                'comentario' => (string) $request->input('comentario', 'Rechazado por administracion.'),
            ]),
        ]);

        return $this->ok([
            'availability' => $this->formatAdminAvailabilityPayload($availability->fresh(['estatus', 'aprobadoPor:id,name', 'createdBy:id,name'])),
        ]);
    }

    public function crewAvailabilityLog(SobrecargoDisponibilidad $availability)
    {
        return $this->ok([
            'availability' => $this->formatAdminAvailabilityPayload($availability->loadMissing(['estatus', 'aprobadoPor:id,name', 'createdBy:id,name'])),
            'bitacora' => collect($availability->bitacora ?? [])->values(),
        ]);
    }

    public function requests(Request $request)
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $skipTotal = $request->boolean('skip_total');

        $requestsQuery = SolicitudVuelo::query()
            ->select([
                'id',
                'client_id',
                'assigned_provider_id',
                'assigned_aircraft_id',
                'assigned_aircraft_model',
                'origin',
                'destination',
                'departure_datetime',
                'passengers',
                'trip_type',
                'aircraft_type',
                'requirements',
                'visibility_payload',
                'base_price',
                'operational_fee',
                'priority_price',
                'final_price',
                'currency',
                'pricing_context',
                'payment_status',
                'status',
                'workflow_status',
            ])
            ->with([
                'client:id,name',
                'matches' => fn ($query) => $query->select([
                    'id',
                    'flight_request_id',
                    'aircraft_id',
                    'provider_id',
                    'estimated_price',
                    'status',
                    'visibility_payload',
                ]),
                'matches.aircraft:id,model,category,capacity',
                'legs:id,flight_request_id,leg_order,origin,destination,departure_datetime,arrival_datetime,passengers,distance_km',
                'reservation:id,flight_request_id,status',
                'reservation.contract:id,reservation_id,status',
                'reservation.latestPayment' => fn ($query) => $query->select([
                    'payments.id',
                    'payments.reservation_id',
                    'payments.status',
                ]),
                'latestOperation' => fn ($query) => $query->select([
                    'operations.id',
                    'operations.flight_request_id',
                    'operations.status',
                    'operations.sobrecargo_user_id',
                    'operations.crew_status',
                    'operations.crew_notes',
                ]),
                'latestOperation.sobrecargo:id,name',
                'latestOperation.latestCrewAssignment' => fn ($query) => $query->select([
                    'sobrecargo_assignments.id',
                    'sobrecargo_assignments.operation_id',
                    'sobrecargo_assignments.sobrecargo_user_id',
                    'sobrecargo_assignments.role',
                    'sobrecargo_assignments.status',
                    'sobrecargo_assignments.assigned_at',
                    'sobrecargo_assignments.response_deadline',
                    'sobrecargo_assignments.presentation_time',
                    'sobrecargo_assignments.accepted_at',
                    'sobrecargo_assignments.rejected_at',
                    'sobrecargo_assignments.rejection_reason',
                    'sobrecargo_assignments.cancelled_at',
                    'sobrecargo_assignments.cancellation_reason',
                ]),
                'latestOperation.timeline' => fn ($query) => $query
                    ->select([
                        'operation_timeline.id',
                        'operation_timeline.operation_id',
                        'operation_timeline.status',
                        'operation_timeline.title',
                        'operation_timeline.description',
                        'operation_timeline.created_at',
                    ])
                    ->latest('id')
                    ->limit(20),
            ])
            ->latest('id');

        $requestsPaginator = $skipTotal
            ? $requestsQuery->simplePaginate($perPage)
            : $requestsQuery->paginate($perPage);

        $requests = $requestsPaginator->getCollection()
            ->map(fn ($solicitud) => $this->visibilidadServicio->solicitudParaAdmin($solicitud))
            ->values();

        $requestsPaginator->setCollection($requests);
        $supportsTotals = method_exists($requestsPaginator, 'total');
        $supportsLastPage = method_exists($requestsPaginator, 'lastPage');

        return $this->ok([
            'requests' => $requests,
            'pagination' => [
                'current_page' => $requestsPaginator->currentPage(),
                'last_page' => $supportsLastPage ? $requestsPaginator->lastPage() : null,
                'per_page' => $requestsPaginator->perPage(),
                'total' => $supportsTotals ? $requestsPaginator->total() : null,
                'has_more_pages' => $requestsPaginator->hasMorePages(),
            ],
        ]);
    }

    public function crewOperationWorkflow(Operacion $operation): JsonResponse
    {
        $operation->loadMissing('latestCrewAssignment');

        abort_if(! $operation->latestCrewAssignment, 404, 'La operacion no tiene asignacion activa de sobrecargo.');
        abort_if(
            in_array(
                CrewAssignmentStatus::normalize($operation->latestCrewAssignment->status),
                [CrewAssignmentStatus::REJECTED, CrewAssignmentStatus::CANCELLED],
                true
            ),
            409,
            'La operacion no tiene una asignacion activa de sobrecargo.'
        );

        return $this->ok($this->crewOperationWorkflowService->buildWorkflowPayload($operation));
    }

    private function normalizeSobrecargoUserStatus(?string $requestedStatus, ?string $profileState, string $fallback): string
    {
        $normalizedStatus = Str::lower(trim((string) $requestedStatus));
        $normalizedProfileState = Str::lower(trim((string) $profileState));

        if (in_array($normalizedStatus, ['active', 'inactive', 'blocked'], true)) {
            return $normalizedStatus;
        }

        if (in_array($normalizedStatus, ['suspendido', 'suspended', 'blocked'], true)
            || in_array($normalizedProfileState, ['suspendido', 'suspended', 'blocked'], true)) {
            return 'blocked';
        }

        if (in_array($normalizedProfileState, ['aprobado', 'approved', 'activo', 'active'], true)) {
            return 'active';
        }

        return $fallback;
    }

    private function availabilityStatusesPayload(bool $forAdmin = false)
    {
        return $this->formatAvailabilityStatusesCollection(
            CatalogoDisponibilidadEstatus::query()
                ->where('activo', true)
                ->orderBy('orden')
                ->get(),
            $forAdmin
        );
    }

    private function formatAvailabilityStatusesCollection($statuses, bool $forAdmin = false)
    {
        return collect($statuses)
            ->filter(fn (CatalogoDisponibilidadEstatus $status) => $forAdmin ? $status->seleccionable_admin : $status->seleccionable_sobrecargo)
            ->map(fn (CatalogoDisponibilidadEstatus $status) => [
                'id' => $status->id,
                'clave' => $status->clave,
                'nombre' => $status->nombre,
                'descripcion' => $status->descripcion,
                'color' => $status->color,
                'icono' => $status->icono,
                'orden' => $status->orden,
                'seleccionable_sobrecargo' => $status->seleccionable_sobrecargo,
                'seleccionable_admin' => $status->seleccionable_admin,
                'permite_asignacion' => $status->permite_asignacion,
            ])
            ->values();
    }

    private function resolveAdminAvailabilityStatus(array $data): CatalogoDisponibilidadEstatus
    {
        $statusId = $data['estatus_id'] ?? $data['status_id'] ?? null;
        $statusKey = $data['status_key'] ?? $data['clave'] ?? null;
        $statusLabel = $data['state'] ?? $data['status'] ?? null;

        $query = CatalogoDisponibilidadEstatus::query()->where('activo', true)->where('seleccionable_admin', true);

        if ($statusId) {
            $query->whereKey($statusId);
        } elseif ($statusKey) {
            $query->where('clave', strtoupper(trim($statusKey)));
        } elseif ($statusLabel) {
            $query->where('clave', $this->normalizeAvailabilityStatusKey($statusLabel));
        } else {
            abort(422, 'Debes indicar un estatus de disponibilidad.');
        }

        $status = $query->first();
        abort_if(! $status, 422, 'El estatus de disponibilidad no existe o no esta disponible para admin.');

        return $status;
    }

    private function normalizeAvailabilityStatusKey(string $value): string
    {
        return match (strtoupper(trim($value))) {
            'DISPONIBLE' => 'DISPONIBLE',
            'NO DISPONIBLE', 'NO_DISPONIBLE' => 'NO_DISPONIBLE',
            'DESCANSO' => 'DESCANSO',
            'EN OPERACION', 'EN_OPERACION' => 'EN_OPERACION',
            'BLOQUEO SOLICITADO', 'BLOQUEO_SOLICITADO' => 'BLOQUEO_SOLICITADO',
            'BLOQUEO APROBADO', 'BLOQUEO_APROBADO' => 'BLOQUEO_APROBADO',
            'BLOQUEO RECHAZADO', 'BLOQUEO_RECHAZADO' => 'BLOQUEO_RECHAZADO',
            'POR CONFIRMAR', 'POR_CONFIRMAR' => 'POR_CONFIRMAR',
            default => strtoupper(str_replace(' ', '_', trim($value))),
        };
    }

    private function formatAdminAvailabilityPayload(SobrecargoDisponibilidad $availability): array
    {
        $status = $availability->estatus;

        return [
            'id' => $availability->id,
            'sobrecargo_id' => $availability->sobrecargo_id,
            'fecha' => $availability->fecha?->toDateString(),
            'from' => $availability->fecha?->toDateString(),
            'to' => $availability->fecha?->toDateString(),
            'estatus_id' => $availability->estatus_id,
            'status_id' => $availability->estatus_id,
            'clave' => $status?->clave,
            'status' => $status?->clave,
            'nombre' => $status?->nombre,
            'state' => $status?->nombre,
            'descripcion' => $status?->descripcion,
            'color' => $status?->color,
            'icono' => $status?->icono,
            'permite_asignacion' => (bool) $status?->permite_asignacion,
            'motivo' => $availability->motivo,
            'comentario' => $availability->comentario,
            'reason' => $availability->comentario,
            'origen' => $availability->origen,
            'created_by' => $availability->created_by,
            'created_by_nombre' => $availability->createdBy?->name,
            'operacion_id' => $availability->operacion_id,
            'aprobado_por' => $availability->aprobado_por,
            'aprobado_por_nombre' => $availability->aprobadoPor?->name,
            'aprobado_at' => optional($availability->aprobado_at)?->toISOString(),
            'created_at' => optional($availability->created_at)?->toISOString(),
            'updated_at' => optional($availability->updated_at)?->toISOString(),
        ];
    }

    private function formatSyntheticAdminAvailabilityPayload(string $date, CatalogoDisponibilidadEstatus $status): array
    {
        return [
            'id' => null,
            'sobrecargo_id' => null,
            'fecha' => $date,
            'from' => $date,
            'to' => $date,
            'estatus_id' => $status->id,
            'status_id' => $status->id,
            'clave' => $status->clave,
            'status' => $status->clave,
            'nombre' => $status->nombre,
            'state' => $status->nombre,
            'descripcion' => $status->descripcion,
            'color' => $status->color,
            'icono' => $status->icono,
            'permite_asignacion' => (bool) $status->permite_asignacion,
            'motivo' => null,
            'comentario' => null,
            'reason' => null,
            'origen' => 'SISTEMA',
            'created_by' => null,
            'created_by_nombre' => null,
            'operacion_id' => null,
            'aprobado_por' => null,
            'aprobado_por_nombre' => null,
            'aprobado_at' => null,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    private function buildCrewAvailabilityRangePayload($storedAvailability, string $from, string $to, ?CatalogoDisponibilidadEstatus $defaultStatus = null)
    {
        $days = collect();

        foreach (CarbonPeriod::create(Carbon::parse($from)->startOfDay(), Carbon::parse($to)->startOfDay()) as $date) {
            $dateKey = $date->toDateString();
            $stored = $storedAvailability->get($dateKey);
            $days->push(
                $stored
                    ? $this->formatAdminAvailabilityPayload($stored)
                    : ($defaultStatus
                        ? $this->formatSyntheticAdminAvailabilityPayload($dateKey, $defaultStatus)
                        : $this->formatFallbackSyntheticAdminAvailabilityPayload($dateKey))
            );
        }

        return $days->values();
    }

    private function formatFallbackSyntheticAdminAvailabilityPayload(string $date): array
    {
        return [
            'id' => null,
            'sobrecargo_id' => null,
            'fecha' => $date,
            'from' => $date,
            'to' => $date,
            'estatus_id' => null,
            'status_id' => null,
            'clave' => 'POR_CONFIRMAR',
            'status' => 'POR_CONFIRMAR',
            'nombre' => 'Por confirmar',
            'state' => 'Por confirmar',
            'descripcion' => 'Disponibilidad pendiente de confirmar.',
            'color' => '#d6b98c',
            'icono' => null,
            'permite_asignacion' => false,
            'motivo' => null,
            'comentario' => null,
            'reason' => null,
            'origen' => 'SISTEMA',
            'created_by' => null,
            'created_by_nombre' => null,
            'operacion_id' => null,
            'aprobado_por' => null,
            'aprobado_por_nombre' => null,
            'aprobado_at' => null,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    private function buildAdminCrewAvailabilityMemberPayload(Usuario $crew, array $availability): array
    {
        $taxData = $this->normalizeJoinedProfileTaxData($crew->profile_tax_data ?? null);
        $hasProfileData =
            $crew->profile_base_airport ||
            $crew->profile_city ||
            $taxData !== [] ||
            $crew->profile_birth_date ||
            $crew->profile_document_type ||
            $crew->profile_document_number;

        return [
            'id' => $crew->id,
            'name' => $crew->name,
            'email' => $crew->email,
            'phone' => $crew->phone,
            'provider_id' => $crew->provider_id ?: $crew->related_provider_id,
            'role' => $crew->role,
            'operational_role' => $crew->operational_role ?: Usuario::ROLE_SOBRECARGO,
            'status' => $crew->status,
            'current_status' => $taxData['current_status'] ?? $crew->status,
            'profile_state' => $taxData['profile_state'] ?? $taxData['validation_status'] ?? null,
            'validation_status' => $taxData['validation_status'] ?? $taxData['profile_state'] ?? null,
            'admin_notes' => $taxData['admin_notes'] ?? null,
            'updated_at' => optional($crew->updated_at)?->toISOString(),
            'base_airport' => $crew->profile_base_airport,
            'city' => $crew->profile_city,
            'roles' => [
                [
                    'code' => Usuario::ROLE_SOBRECARGO,
                    'name' => 'Sobrecargo',
                ],
            ],
            'profile' => $hasProfileData ? [
                'user_id' => $crew->id,
                'tax_data' => $taxData,
                'city' => $crew->profile_city,
                'base_airport' => $crew->profile_base_airport,
                'birth_date' => $crew->profile_birth_date,
                'nationality' => $crew->profile_nationality,
                'document_type' => $crew->profile_document_type,
                'document_number' => $crew->profile_document_number,
                'document_expiration' => $crew->profile_document_expiration,
                'ine_scan_status' => $crew->profile_ine_scan_status,
                'identity_validation_required' => $crew->profile_identity_validation_required,
                'updated_at' => $crew->profile_updated_at ? Carbon::parse($crew->profile_updated_at)->toISOString() : null,
            ] : null,
            'provider' => $crew->related_provider_id ? [
                'id' => $crew->related_provider_id,
                'commercial_name' => $crew->related_provider_commercial_name,
                'company_name' => $crew->related_provider_company_name,
                'approval_status' => $crew->related_provider_approval_status,
            ] : null,
            'availability' => $availability,
        ];
    }

    private function normalizeJoinedProfileTaxData(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function appendAvailabilityLog(
        SobrecargoDisponibilidad $availability,
        CatalogoDisponibilidadEstatus $status,
        int $userId,
        array $data
    ): array {
        $log = collect($availability->bitacora ?? []);
        $log->push([
            'timestamp' => now()->toISOString(),
            'user_id' => $userId,
            'previous_estatus_id' => $availability->estatus_id,
            'new_estatus_id' => $status->id,
            'motivo' => $data['motivo'] ?? null,
            'comentario' => $data['comentario'] ?? null,
        ]);

        return $log->values()->all();
    }

    private function upsertAdminCrewAvailability(
        Request $request,
        Usuario $crew,
        CatalogoDisponibilidadEstatus $status,
        string $date,
        array $data
    ): SobrecargoDisponibilidad {
        $existing = SobrecargoDisponibilidad::query()
            ->where('sobrecargo_id', $crew->id)
            ->whereDate('fecha', $date)
            ->first();

        return SobrecargoDisponibilidad::query()->updateOrCreate(
            [
                'sobrecargo_id' => $crew->id,
                'fecha' => $date,
            ],
            [
                'estatus_id' => $status->id,
                'motivo' => $data['motivo'] ?? null,
                'comentario' => $data['comentario'] ?? $data['reason'] ?? null,
                'origen' => 'ADMIN',
                'operacion_id' => $data['operacion_id'] ?? null,
                'created_by' => $existing?->created_by ?? $request->user()->id,
                'updated_by' => $request->user()->id,
                'bitacora' => $this->appendAvailabilityLog(
                    $existing ?: new SobrecargoDisponibilidad(['estatus_id' => null, 'bitacora' => []]),
                    $status,
                    $request->user()->id,
                    $data
                ),
                'aprobado_por' => in_array($status->clave, ['BLOQUEO_APROBADO', 'BLOQUEO_RECHAZADO'], true) ? $request->user()->id : ($existing?->aprobado_por),
                'aprobado_at' => in_array($status->clave, ['BLOQUEO_APROBADO', 'BLOQUEO_RECHAZADO'], true) ? now() : ($existing?->aprobado_at),
            ],
        )->loadMissing(['estatus', 'aprobadoPor:id,name', 'createdBy:id,name']);
    }

    public function releases()
    {
        $releases = SolicitudVuelo::query()
            ->select([
                'id',
                'client_id',
                'assigned_provider_id',
                'assigned_aircraft_id',
                'assigned_aircraft_model',
                'origin',
                'destination',
                'departure_datetime',
                'passengers',
                'trip_type',
                'aircraft_type',
                'visibility_payload',
                'requirements',
                'base_price',
                'operational_fee',
                'priority_price',
                'final_price',
                'currency',
                'pricing_context',
                'payment_status',
                'status',
                'workflow_status',
            ])
            ->with([
                'client:id,name',
                'assignedAircraft:id,model,category,capacity',
                'legs:id,flight_request_id,leg_order,origin,destination,departure_datetime,arrival_datetime,passengers,distance_km',
                'reservation:id,flight_request_id,status',
                'reservation.contract:id,reservation_id,status',
                'reservation.latestPayment' => fn ($query) => $query->select([
                    'payments.id',
                    'payments.reservation_id',
                    'payments.status',
                ]),
                'latestOperation' => fn ($query) => $query->select([
                    'operations.id',
                    'operations.flight_request_id',
                    'operations.status',
                    'operations.sobrecargo_user_id',
                    'operations.crew_status',
                ]),
                'latestOperation.sobrecargo:id,name',
                'latestOperation.timeline' => fn ($query) => $query
                    ->select([
                        'operation_timeline.id',
                        'operation_timeline.operation_id',
                        'operation_timeline.status',
                        'operation_timeline.title',
                        'operation_timeline.description',
                        'operation_timeline.created_at',
                    ])
                    ->latest('id')
                    ->limit(20),
            ])
            ->latest()
            ->limit(120)
            ->get()
            ->map(fn ($solicitud) => $this->visibilidadServicio->solicitudParaAdmin($solicitud))
            ->filter(function ($solicitud) {
                return ! empty($solicitud['provider_operational_release'])
                    || ! empty($solicitud['operational_status'])
                    || ! empty($solicitud['aircraft_confirmed'])
                    || ! empty($solicitud['crew_confirmed'])
                    || ! empty($solicitud['operational_ready']);
            })
            ->values();

        return $this->ok([
            'requests' => $releases,
            'releases' => $releases,
        ]);
    }

    public function contracts()
    {
        return $this->ok([
            'contracts' => ContratoReserva::query()
                ->with([
                    'signedBy:id,name,email',
                    'reservation:id,client_id,provider_id,aircraft_id,reservation_code,status,total_amount,currency,confirmed_at',
                    'reservation.client:id,name,email',
                    'reservation.provider:id,company_name,commercial_name',
                    'reservation.aircraft:id,model,registration',
                ])
                ->latest('generated_at')
                ->latest('id')
                ->paginate(20),
        ]);
    }

    public function assign(Request $request, SolicitudVuelo $flightRequest)
    {
        $data = $request->validate([
            'provider_id' => ['required', 'exists:providers,id'],
            'aircraft_id' => ['required', 'exists:aircraft,id'],
            'sobrecargo_user_id' => ['nullable', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:1000'],
            'briefing_time' => ['nullable', 'string', 'max:120'],
            'presentation_time' => ['nullable', 'string', 'max:120'],
            'presentation_place' => ['nullable', 'string', 'max:255'],
            'presentation_address' => ['nullable', 'string', 'max:500'],
            'presentation_instructions' => ['nullable', 'string', 'max:2000'],
            'presentation_maps_url' => ['nullable', 'url', 'max:2048'],
        ]);

        $hasAssignedCrew = ! empty($data['sobrecargo_user_id']);
        $currentWorkflowStatus = Str::lower(trim((string) ($flightRequest->workflow_status ?? '')));
        $crewNote = trim((string) ($data['note'] ?? ''));
        $existingOperation = Operacion::query()
            ->where('flight_request_id', $flightRequest->id)
            ->latest('id')
            ->first();
        $assignedCrew = null;

        if (
            $hasAssignedCrew
            && ! in_array($currentWorkflowStatus, ['flight_confirmed', 'vuelo confirmado', 'tracking_live', 'tracking en vivo'], true)
        ) {
            throw ValidationException::withMessages([
                'sobrecargo_user_id' => 'La sobrecargo solo puede asignarse cuando el vuelo ya esta confirmado para despacho operativo.',
            ]);
        }

        if ($hasAssignedCrew) {
            $assignedCrew = Usuario::query()
                ->with(['roles', 'profile'])
                ->findOrFail((int) $data['sobrecargo_user_id']);

            if (! $assignedCrew->hasRole(Usuario::ROLE_SOBRECARGO) && $assignedCrew->operational_role !== Usuario::ROLE_SOBRECARGO) {
                throw ValidationException::withMessages([
                    'sobrecargo_user_id' => 'El usuario seleccionado no corresponde a un sobrecargo.',
                ]);
            }

            $normalizedCrewStatus = Str::lower(trim((string) ($assignedCrew->status ?? '')));

            if (in_array($normalizedCrewStatus, ['blocked', 'bloqueado', 'suspended', 'suspendido', 'inactive', 'inactivo'], true)) {
                throw ValidationException::withMessages([
                    'sobrecargo_user_id' => 'La sobrecargo seleccionada no se encuentra activa para recibir asignaciones.',
                ]);
            }

            $taxData = $this->normalizeJoinedProfileTaxData($assignedCrew->profile?->tax_data ?? $assignedCrew->profile_tax_data ?? null);
            $validationState = Str::lower(trim((string) ($taxData['validation_status'] ?? $taxData['profile_state'] ?? '')));
            $currentProfileState = Str::lower(trim((string) ($taxData['current_status'] ?? '')));

            if ($validationState !== '' && ! in_array($validationState, ['approved', 'aprobado', 'active', 'activo'], true)) {
                throw ValidationException::withMessages([
                    'sobrecargo_user_id' => 'La sobrecargo seleccionada no tiene validacion administrativa aprobada.',
                ]);
            }

            if ($currentProfileState !== '' && in_array($currentProfileState, ['blocked', 'bloqueado', 'suspended', 'suspendido', 'inactive', 'inactivo'], true)) {
                throw ValidationException::withMessages([
                    'sobrecargo_user_id' => 'La sobrecargo seleccionada tiene el perfil bloqueado para operar.',
                ]);
            }

        }

        $nextWorkflowStatus = $hasAssignedCrew
            ? 'tracking_live'
            : ($flightRequest->workflow_status ?: 'operador_asignado');
        $nextOperationStatus = $hasAssignedCrew ? 'tracking_live' : 'operador_asignado';

        $operacion = DB::transaction(function () use ($flightRequest, $data, $hasAssignedCrew, $nextOperationStatus, $crewNote, $existingOperation, $request) {
            $lockedFlightRequest = SolicitudVuelo::query()->whereKey($flightRequest->id)->lockForUpdate()->firstOrFail();
            $lockedExistingOperation = Operacion::query()->where('flight_request_id', $flightRequest->id)->lockForUpdate()->first();
            $previousCrewId = $lockedExistingOperation?->sobrecargo_user_id;
            $operation = Operacion::updateOrCreate(
                ['flight_request_id' => $flightRequest->id],
                [
                    'provider_id' => $data['provider_id'],
                    'aircraft_id' => $data['aircraft_id'],
                    'sobrecargo_user_id' => $data['sobrecargo_user_id'] ?? null,
                    'status' => $nextOperationStatus,
                    'crew_status' => $hasAssignedCrew ? 'pending_crew_response' : null,
                    'crew_confirmed_at' => null,
                    'crew_decline_reason' => null,
                    'crew_notes' => $hasAssignedCrew
                        ? ($crewNote !== '' ? $crewNote : $existingOperation?->crew_notes)
                        : null,
                ]
            );

            if ($hasAssignedCrew) {
                $assignedAt = now();
                $existingCrewAssignment = AsignacionSobrecargo::query()->where('operation_id', $operation->id)
                    ->where('sobrecargo_user_id', (int) $data['sobrecargo_user_id'])->lockForUpdate()->first();
                $scheduleChanged = $lockedExistingOperation && (
                    (int) $lockedExistingOperation->provider_id !== (int) $data['provider_id']
                    || (int) $lockedExistingOperation->aircraft_id !== (int) $data['aircraft_id']
                );
                AsignacionSobrecargo::query()->where('operation_id', $operation->id)
                    ->where('sobrecargo_user_id', '!=', (int) $data['sobrecargo_user_id'])
                    ->whereNotIn('status', [CrewAssignmentStatus::CANCELLED, CrewAssignmentStatus::REJECTED])
                    ->update(['status' => CrewAssignmentStatus::CANCELLED, 'cancelled_at' => now(), 'cancellation_reason' => 'Reasignada por administracion.']);
                $assignment = AsignacionSobrecargo::query()->updateOrCreate(
                    ['operation_id' => $operation->id, 'sobrecargo_user_id' => (int) $data['sobrecargo_user_id']],
                    [
                        'role' => 'sobrecargo', 'status' => CrewAssignmentStatus::PENDING_CONFIRMATION,
                        'assigned_by' => $request->user()->id, 'assigned_at' => $assignedAt,
                        'response_deadline' => null,
                        'presentation_time' => null, 'accepted_at' => null, 'rejected_at' => null,
                        'rejection_reason' => null, 'cancelled_at' => null, 'cancellation_reason' => null,
                    ]
                );
                $isReassignment = $previousCrewId && (int) $previousCrewId !== (int) $data['sobrecargo_user_id'];
                $this->crewAudit->record(
                    $request, $request->user(), $operation, $isReassignment ? 'assignment_reassigned' : 'assignment_created',
                    CrewAssignmentStatus::normalize($lockedExistingOperation?->crew_status),
                    CrewAssignmentStatus::PENDING_CONFIRMATION,
                    $crewNote !== '' ? $crewNote : null,
                    ['assignment_id' => $assignment->id],
                );
                DB::afterCommit(fn () => $this->crewNotifications->send(
                    Usuario::query()->findOrFail((int) $data['sobrecargo_user_id']),
                    $operation,
                    $isReassignment ? 'assignment_reassigned' : 'new_assignment',
                    $isReassignment ? 'Operacion reasignada' : 'Nueva asignacion operativa',
                    $isReassignment ? 'La operacion fue reasignada a tu perfil.' : 'Tienes una nueva asignacion pendiente de respuesta.',
                    'info',
                    $assignment->id,
                    [],
                ));
                if ($isReassignment) {
                    DB::afterCommit(function () use ($previousCrewId, $operation, $assignment) {
                        $previousCrew = Usuario::query()->find($previousCrewId);
                        if ($previousCrew) {
                            $this->crewNotifications->send($previousCrew, $operation, 'assignment_reassigned', 'Asignacion reasignada', 'Esta operacion fue reasignada a otra sobrecargo.', 'warning', $assignment->id, ['idempotency_context' => 'previous_crew']);
                        }
                    });
                }
                if ($scheduleChanged) {
                    DB::afterCommit(fn () => $this->crewNotifications->send(
                        Usuario::query()->findOrFail((int) $data['sobrecargo_user_id']), $operation,
                        'schedule_changed', 'Datos operativos actualizados',
                        'El proveedor o la aeronave de la operacion cambio. Revisa el briefing.', 'warning', $assignment->id,
                    ));
                }
            }

            $operation->timeline()->create([
                'status' => $nextOperationStatus, 'title' => 'Asignacion manual',
                'description' => $hasAssignedCrew ? 'Admin Red Aviation asigno proveedor, aeronave y sobrecargo. La operacion paso a tracking en vivo.' : 'Admin Red Aviation realizo el matching manual.',
                'created_by' => $request->user()->id,
            ]);

            return $operation;
        }, 3);

        $aircraft = Aeronave::find($data['aircraft_id']);
        $visibilityPayload = $flightRequest->visibility_payload ?? [];
        $existingBriefing = is_array($visibilityPayload['briefing'] ?? null) ? $visibilityPayload['briefing'] : [];
        $resolvedPresentationTime = $hasAssignedCrew
            ? (trim((string) ($data['presentation_time'] ?? $data['briefing_time'] ?? '')) ?: null)
            : null;
        $resolvedPresentationPlace = trim((string) ($data['presentation_place'] ?? '')) ?: null;
        $resolvedBriefingDeparture = $flightRequest->departure_datetime;
        $reservation = Reserva::query()
            ->where('flight_request_id', $flightRequest->id)
            ->latest('id')
            ->first();

        if ($reservation) {
            [$requestedStart, $requestedEnd] = $this->aircraftAvailabilityService->resolveWindowFromPayload([
                'departure_datetime' => $flightRequest->departure_datetime,
                'return_datetime' => $flightRequest->return_datetime,
                'legs' => $flightRequest->legs()->get(['departure_datetime', 'arrival_datetime'])->map(
                    fn ($leg) => [
                        'departure_datetime' => $leg->departure_datetime,
                        'arrival_datetime' => $leg->arrival_datetime,
                    ]
                )->values()->all(),
            ]);

            $this->aircraftAvailabilityService->ensureAircraftAvailable(
                (int) $data['aircraft_id'],
                $requestedStart,
                $requestedEnd,
                (int) $reservation->id,
            );
        }

        $flightRequest->update([
            'workflow_status' => $nextWorkflowStatus,
            'assigned_provider_id' => $data['provider_id'],
            'assigned_aircraft_id' => $data['aircraft_id'],
            'assigned_aircraft_model' => $aircraft?->model,
            'visibility_payload' => [
                ...$visibilityPayload,
                'selected_provider_id' => $data['provider_id'],
                'selected_aircraft_id' => $data['aircraft_id'],
                'aircraft_model' => $aircraft?->model,
                'aircraft_category' => $aircraft?->category,
                'aircraft_capacity' => $aircraft?->capacity,
                'operational_status' => $nextWorkflowStatus,
                'operational_ready' => (bool) ($visibilityPayload['operational_ready'] ?? false),
                'presentation_time' => $hasAssignedCrew ? $resolvedPresentationTime : ($visibilityPayload['presentation_time'] ?? null),
                'presentation_place' => $resolvedPresentationPlace ?? ($visibilityPayload['presentation_place'] ?? null),
                'presentation_location' => $resolvedPresentationPlace ?? ($visibilityPayload['presentation_location'] ?? null),
                'presentation_address' => trim((string) ($data['presentation_address'] ?? '')) ?: ($visibilityPayload['presentation_address'] ?? null),
                'presentation_instructions' => trim((string) ($data['presentation_instructions'] ?? '')) ?: ($visibilityPayload['presentation_instructions'] ?? null),
                'presentation_maps_url' => trim((string) ($data['presentation_maps_url'] ?? '')) ?: ($visibilityPayload['presentation_maps_url'] ?? null),
                'crew_notes' => $hasAssignedCrew
                    ? ($crewNote !== '' ? $crewNote : ($visibilityPayload['crew_notes'] ?? $existingOperation?->crew_notes))
                    : null,
                'briefing' => [
                    ...$existingBriefing,
                    'origen' => $flightRequest->origin,
                    'destino' => $flightRequest->destination,
                    'salida' => $hasAssignedCrew ? $resolvedBriefingDeparture : $flightRequest->departure_datetime,
                    'pasajeros_autorizados' => $flightRequest->passengers,
                    'hora_presentacion' => $hasAssignedCrew ? $resolvedPresentationTime : ($existingBriefing['hora_presentacion'] ?? null),
                    'lugar_presentacion' => $resolvedPresentationPlace ?? ($existingBriefing['lugar_presentacion'] ?? null),
                ],
            ],
        ]);

        if ($reservation) {
            $reservation->update([
                'provider_id' => $data['provider_id'],
                'aircraft_id' => $data['aircraft_id'],
            ]);

            $resolvedPaymentStatus = Str::lower(trim((string) ($flightRequest->payment_status ?: $reservation->latestPayment?->status ?: '')));
            if ($resolvedPaymentStatus === 'paid') {
                $this->aircraftAvailabilityService->blockAircraftForPaidReservation($reservation->fresh(['flightRequest.legs', 'legs']));
            } else {
                $this->aircraftAvailabilityService->releaseReservationBlock(
                    $reservation->fresh(['flightRequest', 'latestPayment']),
                    'Bloqueo anterior liberado por cambio administrativo de aeronave.'
                );
            }
        }

        return $this->ok(['operation' => $operacion->load('timeline')]);
    }

    public function transitionCrewOperation(Request $request, Operacion $operation)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([
                CrewAssignmentStatus::IN_FLIGHT, CrewAssignmentStatus::LANDED,
                CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED, CrewAssignmentStatus::CANCELLED,
                CrewAssignmentStatus::NO_SHOW,
            ])],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($operation, $data, $request) {
            $locked = Operacion::query()->lockForUpdate()->findOrFail($operation->id);
            $current = CrewAssignmentStatus::normalize($locked->crew_status);
            $target = $data['status'];
            if (in_array($target, [CrewAssignmentStatus::IN_FLIGHT, CrewAssignmentStatus::LANDED], true)) {
                app(\App\Servicios\Sobrecargo\CrewOperationWorkflowService::class)->assertActionAllowed($locked, 'transition', $target);
            }
            abort_unless(CrewAssignmentStatus::canTransition($current, $target), 409, 'La transicion administrativa no corresponde al estado actual.');
            abort_if($target === CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED && ! $locked->crew_report_submitted_at, 409, 'El reporte final de sobrecargo sigue pendiente.');

            $updates = ['crew_status' => $target];
            if ($target === CrewAssignmentStatus::IN_FLIGHT) {
                $updates += ['crew_service_started_at' => now(), 'started_at' => now(), 'status' => 'in_progress'];
            }
            if ($target === CrewAssignmentStatus::LANDED) {
                $updates['crew_landed_at'] = now();
            }
            if ($target === CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED) {
                $updates += ['crew_administratively_closed_at' => now(), 'crew_administratively_closed_by' => $request->user()->id, 'completed_at' => now(), 'status' => 'completed'];
            }
            if ($target === CrewAssignmentStatus::CANCELLED) {
                $updates += ['status' => 'cancelled', 'crew_decline_reason' => $data['reason'] ?? 'Cancelada por administracion'];
                AsignacionSobrecargo::query()->where('operation_id', $locked->id)->update(['status' => $target, 'cancelled_at' => now(), 'cancellation_reason' => $data['reason'] ?? null]);
            }
            $locked->update($updates);
            $this->crewAudit->record(
                $request, $request->user(), $locked,
                $target === CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED ? 'administratively_closed' : ($target === CrewAssignmentStatus::CANCELLED ? 'assignment_cancelled' : $target),
                $current, $target, $data['reason'] ?? null,
                ['assignment_id' => AsignacionSobrecargo::query()->where('operation_id', $locked->id)->latest('id')->value('id')],
            );
            if ($locked->sobrecargo_user_id) {
                DB::afterCommit(fn () => $this->crewNotifications->send(
                    Usuario::query()->findOrFail($locked->sobrecargo_user_id),
                    $locked,
                    $target === CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED ? 'operation_closed' : $target,
                    $target === CrewAssignmentStatus::ADMINISTRATIVELY_CLOSED ? 'Operacion cerrada' : 'Actualizacion de operacion',
                    'El estado operativo cambio a '.str_replace('_', ' ', $target).'.',
                    $target === CrewAssignmentStatus::CANCELLED ? 'critical' : 'info',
                ));
            }
            if ($target === CrewAssignmentStatus::NO_SHOW) {
                DB::afterCommit(function () use ($locked) {
                    Usuario::query()->where(fn ($query) => $query->where('role', Usuario::ROLE_ADMIN)->orWhere('operational_role', Usuario::ROLE_ADMIN))
                        ->each(fn (Usuario $admin) => $this->crewNotifications->send($admin, $locked, 'no_show', 'No show de sobrecargo', 'La operacion fue marcada como no show.', 'critical'));
                });
            }
            $timeline = LineaTiempoOperacion::create([
                'operation_id' => $locked->id, 'status' => $target,
                'title' => 'Actualizacion administrativa: '.str_replace('_', ' ', $target),
                'description' => $data['reason'] ?? null, 'created_by' => $request->user()->id,
            ]);

            return $this->ok(['operation' => $locked->fresh(), 'timeline_item' => $timeline]);
        }, 3);
    }

    public function updateRequestWorkflow(Request $request, SolicitudVuelo $flightRequest)
    {
        $this->rejectForbiddenPayloadFields($request, ['payment_order', 'paid_at', 'stripe_payment_intent_id', 'stripe_checkout_session_id'], 'Los estados financieros requieren sus flujos verificados.');
        $requestedPaymentStatus = $request->input('payment_status');
        if ($requestedPaymentStatus !== null && $requestedPaymentStatus !== '') {
            $priorReservation = Reserva::query()->where('flight_request_id', $flightRequest->id)->latest('id')->first();
            $normalizedPaymentStatus = is_string($requestedPaymentStatus)
                ? $this->normalizeWorkflowPaymentStatus($requestedPaymentStatus)
                : null;
            abort_if($normalizedPaymentStatus !== 'pending'
                || strtolower((string) $flightRequest->payment_status) === 'paid'
                || ($priorReservation && $priorReservation->payments()->where('status', 'paid')->exists()),
                422, 'financial_confirmation_requires_payment_workflow');
        }
        $financialState = Str::lower(trim((string) $request->input('workflow_status')));
        $financialStatus = Str::lower(trim((string) $request->input('status')));
        abort_if(in_array($financialState, ['pago confirmado', 'payment confirmed', 'payment_confirmed'], true)
            || in_array($financialStatus, ['paid', 'pago confirmado', 'payment confirmed', 'payment_confirmed', 'confirmed'], true), 422, 'financial_confirmation_requires_payment_workflow');
        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:120'],
            'workflow_status' => ['nullable', 'string', 'max:120'],
            'payment_status' => ['nullable', 'string', 'max:120'],
            'contract_status' => ['nullable', 'string', 'max:120'],
            'admin_flow_state' => ['nullable', Rule::in(['active', 'delayed', 'blocked'])],
            'flow_control_state' => ['nullable', Rule::in(['active', 'delayed', 'blocked'])],
            'admin_delay_reason' => ['nullable', 'string', 'max:1000'],
            'delay_reason' => ['nullable', 'string', 'max:1000'],
            'hold_reason' => ['nullable', 'string', 'max:1000'],
            'admin_delay_eta' => ['nullable', 'string', 'max:120'],
            'delay_eta' => ['nullable', 'string', 'max:120'],
            'hold_eta' => ['nullable', 'string', 'max:120'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $result = DB::transaction(function () use ($request, $flightRequest, $data) {
            $visibilityPayload = is_array($flightRequest->visibility_payload) ? $flightRequest->visibility_payload : [];
            $adminFlowState = $data['admin_flow_state'] ?? $data['flow_control_state'] ?? 'active';
            $adminReason = $data['admin_delay_reason'] ?? $data['delay_reason'] ?? $data['hold_reason'] ?? '';
            $adminEta = $data['admin_delay_eta'] ?? $data['delay_eta'] ?? $data['hold_eta'] ?? '';
            $adminNote = $data['admin_note'] ?? '';
            $contractStatus = null;
            $normalizedRequestedPaymentStatus = $this->normalizeWorkflowPaymentStatus($data['payment_status'] ?? null);
            $paymentStatus = $normalizedRequestedPaymentStatus ?? $this->normalizeWorkflowPaymentStatus($flightRequest->payment_status);
            $operation = Operacion::query()
                ->where('flight_request_id', $flightRequest->id)
                ->latest('id')
                ->first();

            $requestedWorkflowStatus = $data['workflow_status'] ?? $flightRequest->workflow_status;
            $normalizedWorkflowStatus = Str::lower(trim((string) ($requestedWorkflowStatus ?? '')));
            $operationHasAssignedCrew = (bool) $operation?->sobrecargo_user_id;

            if (
                in_array($normalizedWorkflowStatus, ['tracking_live', 'tracking en vivo'], true)
                && ! $operationHasAssignedCrew
            ) {
                throw ValidationException::withMessages([
                    'workflow_status' => 'No puedes mover el vuelo a tracking en vivo sin una sobrecargo asignada.',
                ]);
            }

            if (
                $operationHasAssignedCrew
                && in_array($normalizedWorkflowStatus, ['flight_confirmed', 'vuelo confirmado', 'tracking_live', 'tracking en vivo'], true)
            ) {
                $requestedWorkflowStatus = 'tracking_live';
                $normalizedWorkflowStatus = 'tracking_live';
            }

            $nextRequestStatus = $this->resolveFlightRequestStatusForWorkflow(
                $data['status'] ?? null,
                $normalizedWorkflowStatus,
                $flightRequest->status
            );

            $flightRequest->fill([
                'status' => $nextRequestStatus,
                'workflow_status' => $requestedWorkflowStatus ?? $flightRequest->workflow_status,
                'payment_status' => $normalizedRequestedPaymentStatus ?? $flightRequest->payment_status,
                'notes' => $data['notes'] ?? $flightRequest->notes,
                'visibility_payload' => [
                    ...$visibilityPayload,
                    'operational_status' => $requestedWorkflowStatus ?? ($visibilityPayload['operational_status'] ?? null),
                    'operational_ready' => (bool) ($visibilityPayload['operational_ready'] ?? false),
                    'admin_flow' => [
                        'state' => $adminFlowState,
                        'reason' => $adminReason,
                        'eta' => $adminEta,
                        'note' => $adminNote,
                        'updated_at' => now()->toIso8601String(),
                        'updated_by' => $request->user()?->id,
                    ],
                ],
            ]);
            $flightRequest->save();

            $reservation = Reserva::query()
                ->where('flight_request_id', $flightRequest->id)
                ->latest('id')
                ->first();

            if ($reservation) {
                $reservationUpdates = [];

                if ($requestedWorkflowStatus) {
                    $reservationUpdates['status'] = match ($requestedWorkflowStatus) {
                        'cancelada', 'cancelled' => 'cancelled',
                        'pago confirmado', 'payment_confirmed' => 'confirmed',
                        'tracking en vivo', 'tracking_live', 'vuelo confirmado', 'flight_confirmed' => 'confirmed',
                        'finalizada', 'completed' => 'completed',
                        default => $reservation->status,
                    };
                }

                if (($reservationUpdates['status'] ?? null) === 'confirmed' && ! $reservation->confirmed_at) {
                    $reservationUpdates['confirmed_at'] = now();
                }

                if (! empty($reservationUpdates)) {
                    $reservation->update($reservationUpdates);
                }

                if (! empty($data['contract_status'])) {
                    $contract = $reservation->contract;
                    if ($contract) {
                        $normalizedContractStatus = Str::lower(trim((string) $data['contract_status']));
                        $contract->update([
                            'status' => $normalizedContractStatus === 'signed' ? 'signed' : 'generated',
                            'signed_at' => $normalizedContractStatus === 'signed'
                                ? ($contract->signed_at ?? now())
                                : null,
                        ]);
                        $contractStatus = $contract->status;
                    }
                }

                if (! empty($data['payment_status'])) {
                    $payment = $reservation->payments()->latest('id')->first();
                    if ($payment) {
                        $normalizedPaymentStatus = $this->normalizeWorkflowPaymentStatus($data['payment_status']);
                        $payment->update([
                            'status' => match ($normalizedPaymentStatus) {
                                'paid' => 'paid',
                                'pending' => 'pending',
                                'held' => 'held',
                                'refunded' => 'refunded',
                                'failed' => 'failed',
                                default => $payment->status,
                            },
                            'paid_at' => $normalizedPaymentStatus === 'paid'
                                ? ($payment->paid_at ?? now())
                                : $payment->paid_at,
                        ]);
                        $paymentStatus = $payment->status;
                    }
                }

                $contractStatus ??= $reservation->contract?->status;
                $paymentStatus ??= $reservation->latestPayment?->status ?? $reservation->status;

                $normalizedResolvedPaymentStatus = Str::lower(trim((string) $paymentStatus));
                $normalizedReservationStatus = Str::lower(trim((string) $reservation->status));
                $normalizedRequestStatus = Str::lower(trim((string) $flightRequest->status));
                $normalizedWorkflowStatus = Str::lower(trim((string) ($requestedWorkflowStatus ?? '')));

                if ($normalizedResolvedPaymentStatus === 'paid') {
                    $this->aircraftAvailabilityService->blockAircraftForPaidReservation($reservation->fresh(['flightRequest.legs', 'legs']));
                } elseif (
                    in_array($normalizedResolvedPaymentStatus, ['cancelled', 'failed', 'refunded'], true)
                    || in_array($normalizedReservationStatus, ['cancelled', 'canceled'], true)
                    || in_array($normalizedRequestStatus, ['cancelled', 'cancelada'], true)
                    || in_array($normalizedWorkflowStatus, ['cancelled', 'cancelada'], true)
                ) {
                    $this->aircraftAvailabilityService->releaseReservationBlock($reservation->fresh(['flightRequest', 'latestPayment']));
                }
            }

            if ($operation && $requestedWorkflowStatus) {
                if (in_array($normalizedWorkflowStatus, ['tracking_live', 'tracking en vivo'], true)) {
                    $operation->update(['status' => 'tracking_live']);
                }

                $operation->timeline()->create([
                    'status' => $requestedWorkflowStatus,
                    'title' => 'Actualizacion manual del flujo',
                    'description' => $adminNote ?: 'Admin actualizo el flujo de la solicitud.',
                    'created_by' => $request->user()->id,
                ]);
            }

            return [
                'request' => [
                    'id' => $flightRequest->id,
                    'request_id' => $flightRequest->id,
                    'flight_request_id' => $flightRequest->id,
                    'reservation_id' => $reservation?->id,
                    'status' => $flightRequest->status,
                    'workflow_status' => $flightRequest->workflow_status,
                    'payment_status' => $paymentStatus,
                    'contract_status' => $contractStatus,
                    'notes' => $flightRequest->notes,
                    'visibility_payload' => $flightRequest->visibility_payload,
                    'reservation' => $reservation ? [
                        'id' => $reservation->id,
                        'status' => $reservation->status,
                        'contract_status' => $contractStatus,
                        'payment_status' => $paymentStatus,
                    ] : null,
                    'operation' => $operation ? [
                        'id' => $operation->id,
                        'status' => $operation->status,
                    ] : null,
                ],
            ];
        });

        try {
            $this->writeAudit($request, 'admin_request_workflow_updated', 'admin_requests', sprintf(
                'Admin actualizo el flujo de la solicitud %s a %s.',
                $flightRequest->id,
                $data['workflow_status'] ?? $flightRequest->workflow_status
            ));
        } catch (\Throwable) {
            // Audit failures should not block the admin flow update response.
        }

        return $this->ok($result);
    }

    private function resolveFlightRequestStatusForWorkflow(?string $requestedStatus, string $workflowStatus, ?string $currentStatus): string
    {
        $allowedStatuses = ['pending', 'matched', 'quoted', 'reserved', 'cancelled', 'expired'];
        $normalizedRequestedStatus = Str::lower(trim((string) $requestedStatus));

        if (in_array($normalizedRequestedStatus, $allowedStatuses, true)) {
            return $normalizedRequestedStatus;
        }

        return match ($workflowStatus) {
            'cotizada', 'quoted' => 'quoted',
            'cancelada', 'cancelled' => 'cancelled',
            'expirada', 'expired' => 'expired',
            'proveedor aceptado', 'provider accepted', 'provider_accepted', 'aceptada', 'accepted', 'operador asignado', 'operador_asignado' => 'matched',
            'contrato pendiente', 'contract pending', 'contract_pending',
            'contrato firmado', 'contract signed', 'contract_signed',
            'pago pendiente', 'payment pending', 'payment_pending',
            'pago confirmado', 'payment confirmed', 'payment_confirmed',
            'vuelo confirmado', 'flight confirmed', 'flight_confirmed',
            'tracking en vivo', 'tracking live', 'tracking_live',
            'finalizada', 'completed' => 'reserved',
            default => $currentStatus ?: 'pending',
        };
    }

    public function subscriptions()
    {
        return $this->ok(['subscriptions' => Suscripcion::with(['user', 'plan'])->latest()->paginate(20)]);
    }

    public function clientAccessPayments()
    {
        $latestPaymentIds = AccessPayment::query()
            ->selectRaw('MAX(id)')
            ->groupBy('user_id');

        $payments = AccessPayment::query()
            ->select([
                'id',
                'user_id',
                'billing_plan_id',
                'amount',
                'currency',
                'status',
                'provider',
                'provider_payment_id',
                'provider_checkout_id',
                'billing_period_start',
                'billing_period_end',
                'paid_at',
                'card_brand',
                'card_last4',
                'gateway_response',
            ])
            ->whereIn('id', $latestPaymentIds)
            ->with([
                'user:id,name,email,phone,access_status,has_paid_access,paid_access_at,access_expires_at,access_payment_id',
                'user.profile:id,user_id,company_name',
                'billingPlan:id,name,code,billing_cycle,amount,currency',
            ])
            ->latest('id')
            ->paginate(50);

        return $this->ok([
            'access_payments' => $payments->through(function (AccessPayment $payment) {
                $user = $payment->user;

                $storedPricing = is_array(data_get($payment->gateway_response, 'pricing')) ? data_get($payment->gateway_response, 'pricing') : [];
                $baseAmount = (float) ($storedPricing['base_amount'] ?? ($payment->billingPlan?->amount ?? $payment->amount ?? 0));
                $stripeFee = (float) ($storedPricing['stripe_fee'] ?? max(round(((float) $payment->amount) - $baseAmount, 2), 0));
                $totalAmount = (float) ($storedPricing['total_amount'] ?? $payment->amount);

                return [
                    'id' => $payment->id,
                    'user_id' => $payment->user_id,
                    'billing_plan_id' => $payment->billing_plan_id,
                    'plan_code' => $payment->billingPlan?->code,
                    'plan_name' => $payment->billingPlan?->name,
                    'billing_cycle' => $payment->billingPlan?->billing_cycle,
                    'amount' => $payment->amount,
                    'base_amount' => round($baseAmount, 2),
                    'stripe_fee' => round($stripeFee, 2),
                    'administrative_fee' => round((float) ($storedPricing['administrative_fee'] ?? 0), 2),
                    'total_amount' => round($totalAmount, 2),
                    'currency' => $payment->currency,
                    'status' => $payment->status,
                    'provider' => $payment->provider,
                    'provider_payment_id' => $payment->provider_payment_id,
                    'provider_checkout_id' => $payment->provider_checkout_id,
                    'billing_period_start' => $payment->billing_period_start,
                    'billing_period_end' => $payment->billing_period_end,
                    'paid_at' => $payment->paid_at,
                    'card_brand' => $payment->card_brand,
                    'card_last4' => $payment->card_last4,
                    'is_current' => (int) ($user?->access_payment_id ?? 0) === (int) $payment->id,
                    'user' => $user ? [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'phone' => $user->phone,
                        'access_status' => $user->access_status,
                        'has_paid_access' => (bool) $user->has_paid_access,
                        'paid_access_at' => $user->paid_access_at,
                        'access_expires_at' => $user->access_expires_at,
                        'company_name' => $user->profile?->company_name,
                    ] : null,
                    'plan' => $payment->billingPlan ? [
                        'id' => $payment->billingPlan->id,
                        'name' => $payment->billingPlan->name,
                        'code' => $payment->billingPlan->code,
                        'billing_cycle' => $payment->billingPlan->billing_cycle,
                        'amount' => $payment->billingPlan->amount,
                        'currency' => $payment->billingPlan->currency,
                    ] : null,
                ];
            }),
        ]);
    }

    public function reconcilePendingClientAccessPayments(): JsonResponse
    {
        if ($response = $this->ensureStripeConfigured()) {
            return $response;
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));

        $payments = AccessPayment::query()
            ->with('user:id,access_status,has_paid_access,access_payment_id,access_expires_at')
            ->whereIn('status', ['pending', 'processing', 'requires_payment_method', 'requires_confirmation', 'requires_action', 'payment_pending'])
            ->latest('id')
            ->limit(100)
            ->get();

        $reconciled = 0;
        $checked = 0;
        $failures = [];

        foreach ($payments as $payment) {
            $checked++;

            try {
                $sessionId = trim((string) $payment->provider_checkout_id);
                $paymentIntentId = trim((string) $payment->provider_payment_id);

                if ($sessionId !== '') {
                    $session = Session::retrieve($sessionId);
                    $sessionPaymentStatus = strtolower((string) ($session->payment_status ?? ''));
                    $sessionStatus = strtolower((string) ($session->status ?? ''));

                    if ($sessionPaymentStatus === 'paid' || $sessionStatus === 'complete') {
                        $resolvedPaymentIntentId = is_string($session->payment_intent ?? null) ? (string) $session->payment_intent : $paymentIntentId;
                        $paymentIntent = $resolvedPaymentIntentId !== '' ? PaymentIntent::retrieve($resolvedPaymentIntentId) : null;
                        $this->markAdminAccessPaymentPaid($payment, $resolvedPaymentIntentId, $sessionId, $paymentIntent, $session);
                        $reconciled++;
                    }

                    continue;
                }

                if ($paymentIntentId !== '') {
                    $paymentIntent = PaymentIntent::retrieve($paymentIntentId);
                    if (strtolower((string) ($paymentIntent->status ?? '')) === 'succeeded') {
                        $this->markAdminAccessPaymentPaid($payment, $paymentIntentId, '', $paymentIntent, null);
                        $reconciled++;
                    }
                }
            } catch (\Throwable $error) {
                $failures[] = [
                    'payment_id' => $payment->id,
                    'user_id' => $payment->user_id,
                    'message' => $error->getMessage(),
                ];
            }
        }

        return $this->ok([
            'checked' => $checked,
            'reconciled' => $reconciled,
            'failures' => $failures,
        ]);
    }

    public function previewClientAccessSubscriptionReconcile(Usuario $user): JsonResponse
    {
        $latestPayment = AccessPayment::query()
            ->with('billingPlan:id,code,name,billing_cycle,status,is_active')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        return $this->ok([
            'user_id' => $user->id,
            'payment_id' => $latestPayment?->id,
            'consistency' => $this->billingConsistencyServicio->checkUser($user, $latestPayment),
            'differences' => $this->buildClientAccessReconcileDifferences($user, $latestPayment, null),
            'safe_fixes' => [],
            'dry_run' => true,
        ]);
    }

    public function reconcileClientAccessSubscription(Usuario $user): JsonResponse
    {
        if ($response = $this->ensureStripeConfigured()) {
            return $response;
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));

        $latestPayment = AccessPayment::query()
            ->with('billingPlan:id,code,name,billing_cycle,status,is_active')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();
        $subscriptionId = trim((string) ($user->provider_subscription_id ?: $latestPayment?->provider_subscription_id));
        abort_if($subscriptionId === '', 422, 'El usuario no tiene provider_subscription_id para reconciliar.');

        $subscription = StripeSubscription::retrieve($subscriptionId);
        $differences = $this->buildClientAccessReconcileDifferences($user, $latestPayment, $subscription);
        $safeFixes = [];

        DB::transaction(function () use ($user, $latestPayment, $subscription, $subscriptionId, &$safeFixes) {
            $lockedUser = Usuario::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $lockedPayment = $latestPayment
                ? AccessPayment::query()->whereKey($latestPayment->id)->lockForUpdate()->first()
                : null;

            $status = strtolower((string) ($subscription->status ?? ''));
            $periodStart = ! empty($subscription->current_period_start)
                ? Carbon::createFromTimestamp((int) $subscription->current_period_start)->toDateString()
                : $lockedPayment?->billing_period_start?->toDateString();
            $periodEnd = ! empty($subscription->current_period_end)
                ? Carbon::createFromTimestamp((int) $subscription->current_period_end)->toDateString()
                : $lockedPayment?->billing_period_end?->toDateString();
            $periodStillActive = $periodEnd && Carbon::parse($periodEnd)->endOfDay()->isFuture();

            if ($lockedPayment) {
                $gatewayResponse = is_array($lockedPayment->gateway_response) ? $lockedPayment->gateway_response : [];
                $gatewayResponse['subscription'] = array_merge(
                    is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [],
                    [
                        'status' => $status,
                        'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
                        'current_period_start' => $periodStart,
                        'current_period_end' => $periodEnd,
                        'provider_subscription_id' => $subscriptionId,
                        'provider_customer_id' => (string) ($subscription->customer ?? $lockedUser->provider_customer_id ?? ''),
                        'source' => 'admin_reconcile',
                        'synced_at' => now()->toIso8601String(),
                    ],
                );

                $lockedPayment->update([
                    'provider_subscription_id' => $subscriptionId,
                    'provider_customer_id' => (string) ($subscription->customer ?? $lockedPayment->provider_customer_id),
                    'billing_period_start' => $periodStart ?: $lockedPayment->billing_period_start,
                    'billing_period_end' => $periodEnd ?: $lockedPayment->billing_period_end,
                    'gateway_response' => $gatewayResponse,
                ]);
                $safeFixes[] = 'subscription_snapshot';
            }

            $updates = [
                'provider_subscription_id' => $subscriptionId,
                'provider_customer_id' => (string) ($subscription->customer ?? $lockedUser->provider_customer_id),
                'access_expires_at' => $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : $lockedUser->access_expires_at,
                'updated_at' => now(),
            ];

            if (in_array($status, ['active', 'trialing'], true)) {
                $updates['access_status'] = 'active';
                $updates['has_paid_access'] = true;
                $updates['grace_period_ends_at'] = null;
                $updates['next_retry_at'] = null;
            } elseif ($status === 'past_due') {
                $updates['access_status'] = 'past_due';
                $updates['has_paid_access'] = true;
                $updates['grace_period_ends_at'] = $lockedUser->grace_period_ends_at ?: now()->addDays(7);
            } elseif (in_array($status, ['unpaid', 'paused', 'incomplete_expired', 'canceled'], true)) {
                $updates['access_status'] = $periodStillActive ? 'active' : 'expired';
                $updates['has_paid_access'] = $periodStillActive;
                $updates['grace_period_ends_at'] = null;
                $updates['next_retry_at'] = null;
            }

            DB::table('users')->where('id', $lockedUser->id)->update($updates);
            $safeFixes[] = 'user_access_state';
        });

        $freshUser = $user->fresh();
        $freshPayment = $latestPayment?->fresh('billingPlan');

        Log::info('client_access_subscription_admin_reconciled', [
            'user_id' => $user->id,
            'access_payment_id' => $freshPayment?->id,
            'billing_plan_id' => $freshPayment?->billing_plan_id,
            'provider_invoice_id' => $freshPayment?->provider_invoice_id,
            'provider_subscription_id' => $subscriptionId,
            'old_status' => $user->access_status,
            'new_status' => $freshUser->access_status,
            'safe_fixes' => $safeFixes,
        ]);

        return $this->ok([
            'user_id' => $freshUser->id,
            'payment_id' => $freshPayment?->id,
            'differences' => $differences,
            'safe_fixes' => $safeFixes,
            'consistency' => $this->billingConsistencyServicio->checkUser($freshUser, $freshPayment),
        ]);
    }

    private function buildClientAccessReconcileDifferences(Usuario $user, ?AccessPayment $payment, mixed $subscription): array
    {
        if (! $subscription) {
            return [];
        }

        $stripeStatus = strtolower((string) ($subscription->status ?? ''));
        $stripePeriodEnd = ! empty($subscription->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscription->current_period_end)->endOfDay()->toDateTimeString()
            : null;
        $localPeriodEnd = $user->access_expires_at ? Carbon::parse($user->access_expires_at)->endOfDay()->toDateTimeString() : null;
        $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
        $snapshot = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];

        return collect([
            [
                'field' => 'access_status',
                'local' => $user->access_status,
                'stripe' => $stripeStatus,
            ],
            [
                'field' => 'access_expires_at',
                'local' => $localPeriodEnd,
                'stripe' => $stripePeriodEnd,
            ],
            [
                'field' => 'subscription.cancel_at_period_end',
                'local' => $snapshot['cancel_at_period_end'] ?? null,
                'stripe' => (bool) ($subscription->cancel_at_period_end ?? false),
            ],
        ])->filter(fn (array $difference) => $difference['local'] !== $difference['stripe'])->values()->all();
    }

    public function subscriptionPayments()
    {
        $payments = Pago::query()
            ->with([
                'user:id,name,email,phone',
                'subscription:id,user_id,plan_id,status,payment_status,started_at,expires_at,provider_subscription_id',
                'subscription.plan:id,name,code,billing_cycle',
            ])
            ->where('payment_type', 'subscription')
            ->latest('id')
            ->paginate(50);

        return $this->ok([
            'subscription_payments' => $payments->through(function (Pago $payment) {
                return [
                    'id' => $payment->id,
                    'user_id' => $payment->user_id,
                    'subscription_id' => $payment->subscription_id,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'provider' => $payment->provider,
                    'transaction_reference' => $payment->transaction_reference,
                    'stripe_checkout_session_id' => $payment->stripe_checkout_session_id,
                    'stripe_payment_intent_id' => $payment->stripe_payment_intent_id,
                    'status' => $payment->status,
                    'paid_at' => $payment->paid_at,
                    'failure_reason' => $payment->failure_reason,
                    'gateway_response' => $payment->gateway_response,
                    'user' => $payment->user ? [
                        'id' => $payment->user->id,
                        'name' => $payment->user->name,
                        'email' => $payment->user->email,
                        'phone' => $payment->user->phone,
                    ] : null,
                    'subscription' => $payment->subscription ? [
                        'id' => $payment->subscription->id,
                        'status' => $payment->subscription->status,
                        'payment_status' => $payment->subscription->payment_status,
                        'started_at' => $payment->subscription->started_at,
                        'expires_at' => $payment->subscription->expires_at,
                        'provider_subscription_id' => $payment->subscription->provider_subscription_id,
                        'plan' => $payment->subscription->plan ? [
                            'id' => $payment->subscription->plan->id,
                            'name' => $payment->subscription->plan->name,
                            'code' => $payment->subscription->plan->code,
                            'billing_cycle' => $payment->subscription->plan->billing_cycle,
                        ] : null,
                    ] : null,
                ];
            }),
        ]);
    }

    private function ensureStripeConfigured(): ?JsonResponse
    {
        if (! config('services.stripe.secret') || ! config('services.stripe.publishable')) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe no esta configurado en el servidor.',
            ], 503);
        }

        return null;
    }

    private function markAdminAccessPaymentPaid(
        AccessPayment $payment,
        string $providerPaymentId = '',
        string $checkoutSessionId = '',
        mixed $paymentIntent = null,
        mixed $checkoutSession = null,
    ): void {
        DB::transaction(function () use ($payment, $providerPaymentId, $checkoutSessionId, $paymentIntent, $checkoutSession) {
            $gatewayPayload = [
                'payment_intent' => $paymentIntent ? json_decode(json_encode($paymentIntent), true) : null,
                'checkout_session' => $checkoutSession ? json_decode(json_encode($checkoutSession), true) : null,
            ];
            $cardBrand = (string) (
                data_get($gatewayPayload, 'payment_intent.payment_method_details.card.brand')
                ?? data_get($gatewayPayload, 'payment_intent.charges.data.0.payment_method_details.card.brand')
                ?? ''
            );
            $cardLast4 = (string) (
                data_get($gatewayPayload, 'payment_intent.payment_method_details.card.last4')
                ?? data_get($gatewayPayload, 'payment_intent.charges.data.0.payment_method_details.card.last4')
                ?? ''
            );
            $subscriptionId = (string) (
                data_get($gatewayPayload, 'checkout_session.subscription')
                ?? $payment->provider_subscription_id
                ?? ''
            );
            $customerId = (string) (
                data_get($gatewayPayload, 'checkout_session.customer')
                ?? $payment->provider_customer_id
                ?? ''
            );

            $periodStart = $payment->billing_period_start ?: now()->toDateString();
            $periodEnd = $payment->billing_period_end ?: now()->addMonthNoOverflow()->toDateString();

            $payment->update([
                'status' => 'paid',
                'provider_payment_id' => $providerPaymentId !== '' ? $providerPaymentId : $payment->provider_payment_id,
                'provider_checkout_id' => $checkoutSessionId !== '' ? $checkoutSessionId : $payment->provider_checkout_id,
                'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : $payment->provider_subscription_id,
                'provider_customer_id' => $customerId !== '' ? $customerId : $payment->provider_customer_id,
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'card_brand' => $cardBrand !== '' ? $cardBrand : $payment->card_brand,
                'card_last4' => $cardLast4 !== '' ? $cardLast4 : $payment->card_last4,
                'paid_at' => $payment->paid_at ?: now(),
                'gateway_response' => $gatewayPayload,
            ]);

            DB::table('users')
                ->where('id', $payment->user_id)
                ->where(function ($query) use ($payment) {
                    $query->whereNull('access_payment_id')
                        ->orWhere('access_payment_id', '<=', $payment->id);
                })
                ->update([
                    'access_status' => 'active',
                    'has_paid_access' => true,
                    'paid_access_at' => DB::raw('coalesce(paid_access_at, now())'),
                    'access_expires_at' => Carbon::parse($periodEnd)->endOfDay(),
                    'access_payment_id' => $payment->id,
                    'provider_subscription_id' => $subscriptionId !== '' ? $subscriptionId : DB::raw('provider_subscription_id'),
                    'provider_customer_id' => $customerId !== '' ? $customerId : DB::raw('provider_customer_id'),
                    'updated_at' => now(),
                ]);
        });
    }

    public function aircraftFleet(Request $request)
    {
        $filters = $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $providerId = (int) ($filters['provider_id'] ?? 0);
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 40)));
        $startedAt = microtime(true);

        Log::info('admin.aircraft_fleet.start', [
            'provider_id' => $providerId ?: null,
            'per_page' => $perPage,
            'admin_user_id' => optional($request->user())->id,
        ]);

        $profiler = $this->adminAircraftFleetProfiler();
        $selectedColumns = $this->resolveAircraftFleetColumns();

        $query = Aeronave::query()
            ->select($selectedColumns)
            ->withCount('documents')
            ->withExists(['availability as availability_configured'])
            ->with([
                'provider:id,user_id,company_name,commercial_name,approval_status,admin_validation_status,status,access_enabled',
                'baseAirport:id,icao,iata',
                'documents:id,aircraft_id,provider_id,document_type,type,document_name,document_url,file_url,storage_path,expires_at,status,verified_by_admin,created_at,updated_at',
                'images:id,aircraft_id,kind,title,image_url,sort_order,is_main,visible_to_client',
            ])
            ->when($providerId > 0, fn ($builder) => $builder->where('provider_id', $providerId))
            ->latest();

        Log::info('admin.aircraft_fleet.query_ready', [
            'provider_id' => $providerId ?: null,
        ]);

        $queryStartedAt = microtime(true);
        $aircraft = $query->simplePaginate($perPage);
        $profiler?->recordPhaseDuration('query_and_eager_loading_ms', (microtime(true) - $queryStartedAt) * 1000);

        Log::info('admin.aircraft_fleet.query_done', [
            'provider_id' => $providerId ?: null,
            'rows' => $aircraft->count(),
            'total' => method_exists($aircraft, 'total') ? $aircraft->total() : null,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        $transformStartedAt = microtime(true);
        $aircraft->setCollection(
            $aircraft->getCollection()->map(function (Aeronave $item) use ($profiler) {
                $itemStartedAt = microtime(true);
                $provider = $item->provider;
                $evaluateStartedAt = microtime(true);
                $state = $this->aircraftStateService->evaluate($item);
                $profiler?->recordPhaseDuration('evaluate_total_ms', (microtime(true) - $evaluateStartedAt) * 1000);
                $providerDisplayName =
                    $provider?->commercial_name ?:
                    $provider?->company_name;

                $payload = [
                    ...$item->attributesToArray(),
                    'documents' => $this->aircraftStateService->canonicalAircraftDocuments($item->documents)
                        ->map(fn ($document) => $this->aircraftStateService->serializeAircraftDocument($document))
                        ->values()
                        ->all(),
                    'documents_summary' => data_get($state, 'documents.summary'),
                    'documentation_status' => data_get($state, 'documents.status'),
                    'documentation_status_label' => data_get($state, 'documents.status_label'),
                    'images' => $item->images->map(fn ($image) => [
                        'id' => $image->id,
                        'aircraft_id' => $image->aircraft_id,
                        'kind' => $image->kind,
                        'title' => $image->title,
                        'image_url' => $image->image_url,
                        'sort_order' => $image->sort_order,
                        'is_main' => $image->is_main,
                        'visible_to_client' => $image->visible_to_client,
                    ])->values()->all(),
                    'suscripcionesAeronave' => ($item->relationLoaded('suscripcionesAeronave') ? $item->suscripcionesAeronave : collect())
                        ->map(function ($subscription) {
                            return [
                                ...$subscription->attributesToArray(),
                                'plan' => $subscription->plan?->attributesToArray(),
                            ];
                        })
                        ->values(),
                    'provider_display_name' => $providerDisplayName,
                    'provider_name' => $providerDisplayName,
                    'provider' => $provider ? [
                        'id' => $provider->id,
                        'user_id' => $provider->user_id,
                        'company_name' => $provider->company_name,
                        'commercial_name' => $provider->commercial_name,
                        'display_name' => $providerDisplayName,
                        'status' => $provider->resolvedApprovalStatus(),
                        'approval_status' => $provider->approval_status,
                        'admin_validation_status' => $provider->admin_validation_status,
                        'is_approved' => $provider->isAdministrativelyApproved(),
                        'access_enabled' => $provider->access_enabled,
                    ] : null,
                    'aircraft_state' => $state,
                    'commercial_status' => data_get($state, 'activation.commercial_status'),
                    'commercial_status_label' => data_get($state, 'activation.commercial_status_label'),
                    'commercial_block_reason' => data_get($state, 'activation.commercial_block_reason'),
                    'payment_status' => data_get($state, 'payment.status'),
                    'payment_status_label' => data_get($state, 'payment.label'),
                    'ready_to_quote' => $state['ready_to_quote'] ?? false,
                    'ready_to_book' => $state['ready_to_book'] ?? false,
                ];

                $profiler?->recordAircraftTransform((int) $item->id, (microtime(true) - $itemStartedAt) * 1000);

                return $payload;
            })
        );
        $profiler?->recordPhaseDuration('response_transform_ms', (microtime(true) - $transformStartedAt) * 1000);

        Log::info('admin.aircraft_fleet.response_ready', [
            'provider_id' => $providerId ?: null,
            'rows' => $aircraft->count(),
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        $response = $this->ok([
            'aircraft' => $aircraft,
        ]);

        $profiler?->capturePayloadFromResponse($response, $aircraft->items());

        return $response;
    }

    public function aircraftSubscriptionsPerFleet(Request $request)
    {
        $filters = $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:providers,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $providerId = (int) ($filters['provider_id'] ?? 0);
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 40)));
        $startedAt = microtime(true);

        Log::info('admin.aircraft_subscriptions.start', [
            'provider_id' => $providerId ?: null,
            'per_page' => $perPage,
            'admin_user_id' => optional($request->user())->id,
        ]);

        $query = SuscripcionAeronave::query()
            ->with(['aircraft.provider', 'plan', 'user'])
            ->when($providerId > 0, fn ($builder) => $builder->whereHas('aircraft', fn ($aircraftQuery) => $aircraftQuery->where('provider_id', $providerId)))
            ->latest();

        Log::info('admin.aircraft_subscriptions.query_ready', [
            'provider_id' => $providerId ?: null,
        ]);

        $subscriptions = $query->paginate($perPage);

        Log::info('admin.aircraft_subscriptions.query_done', [
            'provider_id' => $providerId ?: null,
            'rows' => $subscriptions->count(),
            'total' => $subscriptions->total(),
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        return $this->ok([
            'aircraft_subscriptions' => $subscriptions,
        ]);
    }

    private function resolveAircraftFleetColumns(): array
    {
        static $resolvedColumns = null;

        if (is_array($resolvedColumns)) {
            return $resolvedColumns;
        }

        $cacheKey = sprintf(
            'admin:aircraft_fleet_columns:%s:%s',
            config('database.default'),
            (string) config('database.connections.'.config('database.default').'.database', 'default'),
        );

        $resolvedColumns = Cache::remember($cacheKey, now()->addHours(12), function () {
            $availableColumns = array_flip(Schema::getColumnListing('aircraft'));

            return array_values(array_filter(
                self::AIRCRAFT_FLEET_SELECT_COLUMNS,
                fn (string $column) => isset($availableColumns[$column]),
            ));
        });

        return $resolvedColumns;
    }

    private function adminAircraftFleetProfiler(): ?AdminAircraftFleetProfiler
    {
        return app()->bound(AdminAircraftFleetProfiler::class)
            ? app(AdminAircraftFleetProfiler::class)
            : null;
    }

    public function kpis()
    {
        return $this->ok(['kpis' => $this->kpiSaasServicio->resumen()]);
    }

    public function antiBrokerFlags()
    {
        return $this->ok(['flags' => BanderaAntiBroker::latest()->paginate(20)]);
    }

    public function dataTransferSchema(Request $request)
    {
        $connection = $this->resolveConnection($request->query('connection'));
        $tables = collect(Schema::connection($connection)->getTableListing())
            ->map(fn (string $table) => [
                'name' => $table,
                'columns' => Schema::connection($connection)->getColumnListing($table),
            ])
            ->values();

        return $this->ok([
            'connection' => $connection,
            'tables' => $tables,
        ]);
    }

    public function importDataTransfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'connection' => ['required', 'string'],
            'resource' => ['required', 'string'],
            'mode' => ['required', 'in:append,replace'],
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
        ]);

        $connection = $this->resolveConnection($data['connection']);
        $table = $this->resolveTable($connection, $data['resource']);
        $columns = Schema::connection($connection)->getColumnListing($table);
        $allowedColumns = array_values(array_diff($columns, ['id']));
        $rows = $this->parseSpreadsheetFile($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalExtension());

        if (empty($rows)) {
            return response()->json([
                'success' => false,
                'message' => 'El archivo no contiene filas para importar.',
            ], 422);
        }

        $normalizedRows = collect($rows)
            ->map(fn (array $row) => $this->applyTableAliases($table, $row))
            ->map(function (array $row) use ($allowedColumns) {
                $filtered = [];

                foreach ($allowedColumns as $column) {
                    if (array_key_exists($column, $row)) {
                        $filtered[$column] = $row[$column] === '' ? null : $row[$column];
                    }
                }

                return $filtered;
            })
            ->filter(fn (array $row) => ! empty($row))
            ->values()
            ->all();

        if (empty($normalizedRows)) {
            return response()->json([
                'success' => false,
                'message' => 'Ninguna columna del archivo coincide con la tabla seleccionada.',
            ], 422);
        }

        $missingColumns = $this->detectMissingRequiredColumns($table, $normalizedRows);

        if ($missingColumns !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Faltan columnas obligatorias para importar en la tabla seleccionada.',
                'missing_columns' => $missingColumns,
            ], 422);
        }

        try {
            DB::connection($connection)->transaction(function () use ($connection, $table, $data, $normalizedRows) {
                $query = DB::connection($connection)->table($table);

                if ($data['mode'] === 'replace') {
                    $query->delete();
                }

                foreach (array_chunk($normalizedRows, 500) as $chunk) {
                    $query->insert($chunk);
                }
            });
        } catch (QueryException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'La base de datos rechazo la importacion. Revisa columnas obligatorias, duplicados o tipos de dato.',
                'detail' => $exception->getMessage(),
            ], 422);
        }

        $this->writeAudit($request, 'data_transfer_import', 'admin_data_transfer', sprintf(
            'Importacion a %s.%s con %d filas',
            $connection,
            $table,
            count($normalizedRows)
        ));

        return $this->ok([
            'summary' => [
                'connection' => $connection,
                'table' => $table,
                'inserted_rows' => count($normalizedRows),
                'message' => sprintf('Se importaron %d filas en %s.%s.', count($normalizedRows), $connection, $table),
            ],
        ]);
    }

    public function exportDataTransfer(Request $request): StreamedResponse|JsonResponse|Response
    {
        $connection = $this->resolveConnection($request->query('connection'));
        $table = $this->resolveTable($connection, (string) $request->query('resource'));
        $format = strtolower((string) $request->query('format', 'xlsx'));
        $columns = Schema::connection($connection)->getColumnListing($table);
        $rows = DB::connection($connection)->table($table)->limit(5000)->get($columns);

        if ($format === 'csv') {
            $filename = sprintf('%s-%s.csv', $table, now()->format('Y-m-d'));

            return response()->streamDownload(function () use ($columns, $rows) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, $columns);

                foreach ($rows as $row) {
                    fputcsv($handle, array_map(fn (string $column) => $row->{$column}, $columns));
                }

                fclose($handle);
            }, $filename, [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        if ($format === 'xlsx') {
            $sheetRows = [$columns];

            foreach ($rows as $row) {
                $sheetRows[] = array_map(fn (string $column) => $row->{$column}, $columns);
            }

            $binary = (string) SimpleXLSXGen::fromArray($sheetRows, $table);
            $filename = sprintf('%s-%s.xlsx', $table, now()->format('Y-m-d'));

            return response($binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Formato de exportacion no soportado. Usa csv o xlsx.',
        ], 422);
    }

    private function resolveConnection(?string $connection): string
    {
        $requested = $connection ?: config('database.default');
        $allowed = ['pgsql', 'sqlite', 'sqlite-test'];

        if (! in_array($requested, $allowed, true)) {
            abort(response()->json([
                'success' => false,
                'message' => 'La conexion solicitada no esta permitida para importaciones.',
            ], 422));
        }

        if ($requested === 'sqlite-test') {
            config(['database.connections.sqlite-test' => [
                'driver' => 'sqlite',
                'database' => database_path('test.sqlite'),
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]]);
        }

        return $requested;
    }

    private function resolveTable(string $connection, string $table): string
    {
        $availableTables = Schema::connection($connection)->getTableListing();

        if (! in_array($table, $availableTables, true)) {
            abort(response()->json([
                'success' => false,
                'message' => 'La tabla seleccionada no existe en la conexion indicada.',
            ], 422));
        }

        return $table;
    }

    private function parseSpreadsheetFile(string $path, string $extension): array
    {
        $extension = strtolower($extension);

        return match ($extension) {
            'csv', 'txt' => $this->parseCsvFile($path),
            'xlsx' => $this->parseXlsxFile($path),
            'xls' => $this->parseXlsFile($path),
            default => [],
        };
    }

    private function parseCsvFile(string $path): array
    {
        $handle = fopen($path, 'r');

        if (! $handle) {
            return [];
        }

        $headers = fgetcsv($handle);

        if (! is_array($headers)) {
            fclose($handle);

            return [];
        }

        $headers = $this->normalizeHeaders($headers);
        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (count(array_filter($row, fn ($value) => $value !== null && $value !== '')) === 0) {
                continue;
            }

            $rows[] = array_combine($headers, array_pad($row, count($headers), null));
        }

        fclose($handle);

        return $rows;
    }

    private function parseXlsxFile(string $path): array
    {
        $xlsx = SimpleXLSX::parse($path);

        if (! $xlsx) {
            return [];
        }

        return $this->rowsToAssociative($xlsx->rows());
    }

    private function parseXlsFile(string $path): array
    {
        $xls = SimpleXLS::parse($path);

        if (! $xls) {
            return [];
        }

        return $this->rowsToAssociative($xls->rows());
    }

    private function rowsToAssociative(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        $headers = $this->normalizeHeaders((array) array_shift($rows));
        $output = [];

        foreach ($rows as $row) {
            $row = array_map(fn ($value) => is_string($value) ? trim($value) : $value, (array) $row);

            if (count(array_filter($row, fn ($value) => $value !== null && $value !== '')) === 0) {
                continue;
            }

            $output[] = array_combine($headers, array_pad($row, count($headers), null));
        }

        return $output;
    }

    private function normalizeHeaders(array $headers): array
    {
        return array_map(function ($header) {
            $header = (string) $header;
            $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
            $header = strtolower(trim($header));
            $header = preg_replace('/\s+/', '_', $header);

            return $header;
        }, $headers);
    }

    private function applyTableAliases(string $table, array $row): array
    {
        if ($table === 'airports') {
            if (! array_key_exists('icao', $row) && array_key_exists('icao_code', $row)) {
                $row['icao'] = $row['icao_code'];
            }

            if (! array_key_exists('iata', $row) && array_key_exists('iata_code', $row)) {
                $row['iata'] = $row['iata_code'];
            }

            if (! array_key_exists('status', $row) || $row['status'] === '' || $row['status'] === null) {
                $row['status'] = 'active';
            }
        }

        return $row;
    }

    private function detectMissingRequiredColumns(string $table, array $rows): array
    {
        $requiredColumns = match ($table) {
            'airports' => ['icao', 'name'],
            default => [],
        };

        if ($requiredColumns === []) {
            return [];
        }

        $missing = [];

        foreach ($requiredColumns as $column) {
            $hasValue = collect($rows)->contains(function (array $row) use ($column) {
                return array_key_exists($column, $row) && $row[$column] !== null && $row[$column] !== '';
            });

            if (! $hasValue) {
                $missing[] = $column;
            }
        }

        return $missing;
    }

    private function syncUserRoles(Usuario $user, string $selectedRole): void
    {
        $roles = $selectedRole === Usuario::ROLE_SOBRECARGO
            ? [Usuario::ROLE_CLIENT, Usuario::ROLE_SOBRECARGO]
            : [$selectedRole];

        $user->syncRoles($roles, $selectedRole);
    }

    private function ensureProviderRecord(Usuario $user, array $data = []): void
    {
        if (! $user->hasRole(Usuario::ROLE_PROVIDER)) {
            $user->forceFill(['provider_id' => null])->saveQuietly();

            return;
        }

        if (! empty($data['provider_id'])) {
            $provider = Proveedor::findOrFail($data['provider_id']);
            $user->forceFill(['provider_id' => $provider->id])->saveQuietly();

            if (! $provider->user_id) {
                $provider->forceFill(['user_id' => $user->id])->saveQuietly();
            }

            return;
        }

        $provider = $user->ownedProvider()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'company_name' => $user->profile?->company_name ?: '',
                'commercial_name' => $user->profile?->company_name ?: '',
                'status' => 'pending',
                'approval_status' => 'pending',
            ]
        );

        if ($user->provider_id !== $provider->id) {
            $user->forceFill(['provider_id' => $provider->id])->saveQuietly();
        }
    }

    private function serializeAdminUserSummary(Usuario $user): array
    {
        $commercialAccess = $this->serializeAdminCommercialAccess($user);
        $biometricSelfiePath = $user->resolvedBiometricSelfiePath();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'created_at' => $user->created_at,
            'role' => $user->role,
            'operational_role' => $user->operational_role,
            'effective_role' => $user->effectiveRole(),
            'provider_id' => $user->provider_id,
            'proveedor_id' => $user->provider_id,
            'status' => $user->status,
            'access_status' => $user->access_status,
            'trial_started_at' => $user->trial_started_at,
            'trial_ends_at' => $user->trial_ends_at,
            'free_quote_limit' => (int) ($user->free_quote_limit ?? 1),
            'free_quotes_used' => (int) ($user->free_quotes_used ?? 0),
            'has_paid_access' => (bool) $user->has_paid_access,
            'paid_access_at' => $user->paid_access_at,
            'access_payment_id' => $user->access_payment_id,
            'access_expires_at' => $user->access_expires_at,
            'updated_at' => $user->updated_at,
            'access' => $user->accessStatus(),
            'commercial_access' => $commercialAccess,
            'roles' => $user->roles->map(fn ($role) => [
                'id' => $role->id,
                'code' => $role->code,
                'name' => $role->name,
            ])->values(),
            'profile' => $user->profile ? [
                'company_name' => $user->profile->company_name,
                'city' => $user->profile->city,
                'base_airport' => $user->profile->base_airport,
                'tax_data' => $user->profile->tax_data,
            ] : null,
            'identity_verification_status' => $user->identity_verification_status,
            'identity_verified' => (bool) $user->identity_verified,
            'biometric_image_saved' => (bool) $user->biometric_image_saved,
            'has_biometric_selfie' => filled($biometricSelfiePath),
            'biometric_selfie_path' => $biometricSelfiePath,
            'biometric_selfie_url' => filled($biometricSelfiePath) ? $user->biometric_selfie_url : null,
            'provider' => $user->provider ? [
                'id' => $user->provider->id,
                'company_name' => $user->provider->company_name,
                'commercial_name' => $user->provider->commercial_name,
                'approval_status' => $user->provider->approval_status,
            ] : null,
            'owned_provider' => $user->ownedProvider ? [
                'id' => $user->ownedProvider->id,
                'company_name' => $user->ownedProvider->company_name,
                'commercial_name' => $user->ownedProvider->commercial_name,
                'approval_status' => $user->ownedProvider->approval_status,
            ] : null,
            'ownedProvider' => $user->ownedProvider ? [
                'id' => $user->ownedProvider->id,
                'company_name' => $user->ownedProvider->company_name,
                'commercial_name' => $user->ownedProvider->commercial_name,
                'approval_status' => $user->ownedProvider->approval_status,
            ] : null,
            'demo' => $user->demo ? [
                'status' => $user->demo->status,
                'started_at' => $user->demo->started_at,
                'expires_at' => $user->demo->expires_at,
            ] : null,
            'active_suscripcion' => $user->activeSuscripcion ? [
                'id' => $user->activeSuscripcion->id,
                'plan_id' => $user->activeSuscripcion->plan_id,
                'status' => $user->activeSuscripcion->status,
                'started_at' => $user->activeSuscripcion->started_at,
                'expires_at' => $user->activeSuscripcion->expires_at,
                'plan' => $user->activeSuscripcion->plan ? [
                    'id' => $user->activeSuscripcion->plan->id,
                    'name' => $user->activeSuscripcion->plan->name,
                    'code' => $user->activeSuscripcion->plan->code,
                    'billing_cycle' => $user->activeSuscripcion->plan->billing_cycle,
                ] : null,
            ] : null,
            'activeSuscripcion' => $user->activeSuscripcion ? [
                'id' => $user->activeSuscripcion->id,
                'plan_id' => $user->activeSuscripcion->plan_id,
                'status' => $user->activeSuscripcion->status,
                'started_at' => $user->activeSuscripcion->started_at,
                'expires_at' => $user->activeSuscripcion->expires_at,
                'plan' => $user->activeSuscripcion->plan ? [
                    'id' => $user->activeSuscripcion->plan->id,
                    'name' => $user->activeSuscripcion->plan->name,
                    'code' => $user->activeSuscripcion->plan->code,
                    'billing_cycle' => $user->activeSuscripcion->plan->billing_cycle,
                ] : null,
            ] : null,
        ];
    }

    private function serializeAdminClientSummary(Usuario $user): array
    {
        $biometricSelfiePath = $user->resolvedBiometricSelfiePath();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'created_at' => $user->created_at,
            'role' => $user->role,
            'operational_role' => $user->operational_role,
            'provider_id' => $user->provider_id,
            'proveedor_id' => $user->provider_id,
            'status' => $user->status,
            'access_status' => $user->access_status,
            'trial_started_at' => $user->trial_started_at,
            'trial_ends_at' => $user->trial_ends_at,
            'free_quote_limit' => (int) ($user->free_quote_limit ?? 1),
            'free_quotes_used' => (int) ($user->free_quotes_used ?? 0),
            'has_paid_access' => (bool) $user->has_paid_access,
            'paid_access_at' => $user->paid_access_at,
            'access_payment_id' => $user->access_payment_id,
            'access_expires_at' => $user->access_expires_at,
            'updated_at' => $user->updated_at,
            'commercial_access' => $this->serializeAdminCommercialAccess($user),
            'profile' => $user->profile ? [
                'company_name' => $user->profile->company_name,
                'city' => $user->profile->city,
                'base_airport' => $user->profile->base_airport,
                'identity_validation_required' => $user->profile->identity_validation_required,
            ] : null,
            'identity_verification_status' => $user->identity_verification_status,
            'identity_verified' => (bool) $user->identity_verified,
            'biometric_image_saved' => (bool) $user->biometric_image_saved,
            'has_biometric_selfie' => filled($biometricSelfiePath),
            'biometric_selfie_path' => $biometricSelfiePath,
            'biometric_selfie_url' => filled($biometricSelfiePath) ? $user->biometric_selfie_url : null,
            'demo' => $user->demo ? [
                'status' => $user->demo->status,
                'started_at' => $user->demo->started_at,
                'expires_at' => $user->demo->expires_at,
            ] : null,
        ];
    }

    private function serializeAdminCommercialAccess(Usuario $user): array
    {
        $status = (string) ($user->access_status ?: 'trial_active');
        $freeQuoteLimit = (int) ($user->free_quote_limit ?? 1);
        $freeQuotesUsed = (int) ($user->free_quotes_used ?? 0);
        $remainingQuotes = max(0, $freeQuoteLimit - $freeQuotesUsed);

        $stage = match (true) {
            (bool) $user->has_paid_access && $user->paid_access_at !== null => 'paid',
            $freeQuotesUsed >= $freeQuoteLimit => 'trial_used',
            $freeQuotesUsed > 0 => 'trial_in_progress',
            in_array($status, ['registered', 'trial_active', 'payment_failed', 'payment_pending'], true) => 'new',
            default => 'blocked',
        };

        $label = match ($stage) {
            'paid' => 'Pago activo',
            'trial_used' => 'Prueba consumida',
            'trial_in_progress' => 'Prueba iniciada',
            'new' => 'Registro nuevo',
            default => 'Acceso bloqueado',
        };

        return [
            'status' => $status,
            'stage' => $stage,
            'label' => $label,
            'has_paid_access' => (bool) $user->has_paid_access,
            'paid_access_at' => $user->paid_access_at,
            'access_payment_id' => $user->access_payment_id,
            'access_expires_at' => $user->access_expires_at,
            'trial_started_at' => $user->trial_started_at,
            'trial_ends_at' => $user->trial_ends_at,
            'free_quote_limit' => $freeQuoteLimit,
            'free_quotes_used' => $freeQuotesUsed,
            'remaining_free_quotes' => $remainingQuotes,
            'trial_consumed' => $freeQuotesUsed >= $freeQuoteLimit,
            'is_new_registration' => $freeQuotesUsed === 0 && ! $user->has_paid_access,
        ];
    }


    private function resolveAdminBiometricSelfieUrl(?string $path, ?string $disk, int $userId): ?string
    {
        $normalizedPath = trim((string) $path);

        if ($normalizedPath === '') {
            return null;
        }

        $resolvedDisk = trim((string) ($disk ?: 'public'));

        if ($resolvedDisk === 'public') {
            return Storage::disk('public')->url($normalizedPath);
        }

        if ($resolvedDisk === 's3') {
            return Storage::disk('s3')->temporaryUrl($normalizedPath, now()->addMinutes(10));
        }

        return URL::temporarySignedRoute(
            'public.biometric-selfies.show',
            now()->addMinutes(10),
            ['user' => $userId],
            absolute: false,
        );
    }

    private function serializeAdminUserDetail(Usuario $user): array
    {
        $summary = $this->serializeAdminUserSummary($user);
        $biometricRow = DB::table('users')->select([
            'biometric_selfie_path',
            'biometric_selfie_disk',
            'biometric_selfie_uploaded_at',
        ])->where('id', $user->id)->first();
        $summary['profile'] = $user->profile ? [
            'company_name' => $user->profile->company_name,
            'business_type' => $user->profile->business_type,
            'country' => $user->profile->country,
            'city' => $user->profile->city,
            'base_airport' => $user->profile->base_airport,
            'base_airport_id' => $user->profile->base_airport_id,
            'address' => $user->profile->address,
            'avatar' => $user->profile->avatar,
            'avatar_url' => $user->profile->avatar_url,
            'tax_data' => $user->profile->tax_data,
            'birth_date' => $user->profile->birth_date,
            'nationality' => $user->profile->nationality,
            'document_type' => $user->profile->document_type,
            'document_number' => $user->profile->document_number,
            'document_expiration' => $user->profile->document_expiration,
            'identity_validation_required' => $user->profile->identity_validation_required,
            'ine_curp' => $user->profile->ine_curp,
            'ine_cic' => $user->profile->ine_cic,
            'ine_ocr' => $user->profile->ine_ocr,
            'ine_scan_raw' => $user->profile->ine_scan_raw,
            'ine_scan_status' => $user->profile->ine_scan_status,
            'ine_front_path' => $user->profile->ine_front_path,
            'ine_back_path' => $user->profile->ine_back_path,
            'ine_front_url' => $user->profile->ine_front_url,
            'ine_back_url' => $user->profile->ine_back_url,
        ] : null;
        $summary['identity_verification_status'] = $user->identity_verification_status;
        $summary['identity_verification_message'] = $user->identity_verification_message;
        $summary['identity_verified'] = $user->identity_verified;
        $summary['face_detected'] = $user->face_detected;
        $summary['face_match_score'] = $user->face_match_score;
        $summary['liveness_score'] = $user->liveness_score;
        $latestVerification = $user->identityVerifications->sortByDesc('created_at')->first();
        $summary['biometric_selfie_path'] = trim((string) ($biometricRow?->biometric_selfie_path ?? '')) ?: $latestVerification?->image_path;
        $summary['biometric_selfie_disk'] = trim((string) ($biometricRow?->biometric_selfie_disk ?? '')) ?: ($summary['biometric_selfie_path'] ? 'private' : null);
        $summary['biometric_selfie_uploaded_at'] = $biometricRow?->biometric_selfie_uploaded_at
            ?? $latestVerification?->created_at;
        $summary['biometric_selfie_url'] = $this->resolveAdminBiometricSelfieUrl(
            $summary['biometric_selfie_path'],
            $summary['biometric_selfie_disk'],
            $user->id,
        );
        $summary['identityVerifications'] = $user->identityVerifications->map(fn ($verification) => [
            'id' => $verification->id,
            'provider' => $verification->provider,
            'template_type' => $verification->template_type,
            'identity_verified' => $verification->identity_verified,
            'status' => $verification->status,
            'face_confidence' => $verification->face_confidence,
            'face_match_score' => $verification->face_match_score,
            'liveness_score' => $verification->liveness_score,
            'brightness' => $verification->brightness,
            'sharpness' => $verification->sharpness,
            'yaw' => $verification->yaw,
            'pitch' => $verification->pitch,
            'roll' => $verification->roll,
            'face_occluded' => $verification->face_occluded,
            'image_path' => $verification->image_path,
            'created_at' => $verification->created_at,
        ])->values();
        $summary['identity_verifications'] = $summary['identityVerifications'];
        $summary['provider'] = $user->provider ? [
            'id' => $user->provider->id,
            'company_name' => $user->provider->company_name,
            'commercial_name' => $user->provider->commercial_name,
            'approval_status' => $user->provider->approval_status,
            'notes' => $user->provider->notes,
            'user' => $user->provider->user ? [
                'id' => $user->provider->user->id,
                'name' => $user->provider->user->name,
                'email' => $user->provider->user->email,
                'phone' => $user->provider->user->phone,
                'status' => $user->provider->user->status,
            ] : null,
            'aircraft' => $user->provider->aircraft->map(fn ($aircraft) => [
                'id' => $aircraft->id,
                'model' => $aircraft->model,
                'registration' => $aircraft->registration,
                'status' => $aircraft->status,
                'category' => $aircraft->category,
                'capacity' => $aircraft->capacity,
            ])->values(),
            'company_documents' => $user->provider->companyDocuments->map(fn ($document) => [
                'id' => $document->id,
                'name' => $document->name,
                'status' => $document->status,
                'expires_at' => $document->expires_at,
            ])->values(),
        ] : null;

        return $summary;
    }

    private function formatAircraftCalendarEvent(AircraftAvailabilityBlock $block): ?array
    {
        $reservation = $block->reservation;
        $aircraft = $block->aircraft;
        if (! $aircraft) {
            return null;
        }

        $provider = $aircraft?->provider;
        $flightRequest = $reservation?->flightRequest;
        $firstLeg = $reservation?->legs?->sortBy('departure_datetime')->first();
        $lastLeg = $reservation?->legs?->sortByDesc('arrival_datetime')->first();

        $origin = $firstLeg?->origin ?: $flightRequest?->origin ?: '';
        $destination = $lastLeg?->destination ?: $flightRequest?->destination ?: '';
        $eventStatus = $this->resolveAircraftCalendarEventStatus($block);
        $reason = trim((string) ($block->reason ?: $this->resolveAircraftCalendarReason($block, $eventStatus)));

        return [
            'id' => $block->id,
            'aircraft_id' => $block->aircraft_id,
            'aircraft_name' => $this->resolveAircraftDisplayName($aircraft),
            'registration' => (string) ($aircraft?->registration ?? ''),
            'model' => (string) ($aircraft?->model ?? ''),
            'company_id' => $provider?->id,
            'company_name' => $provider?->commercial_name ?: $provider?->company_name ?: 'Operador sin nombre',
            'reservation_id' => $reservation?->id,
            'reservation_code' => (string) ($reservation?->reservation_code ?? ''),
            'flight_request_id' => $reservation?->flight_request_id,
            'client_name' => (string) ($reservation?->client?->name ?? ''),
            'origin' => (string) $origin,
            'destination' => (string) $destination,
            'start' => optional($block->start_datetime)?->toIso8601String(),
            'end' => optional($block->end_datetime)?->toIso8601String(),
            'start_date' => optional($block->start_datetime)?->toDateString(),
            'end_date' => optional($block->end_datetime)?->toDateString(),
            'status' => $eventStatus,
            'block_status' => (string) ($block->status ?? ''),
            'payment_status' => (string) ($flightRequest?->payment_status ?: $reservation?->latestPayment?->status ?: ''),
            'reservation_status' => (string) ($reservation?->status ?? ''),
            'reason' => $reason,
            'color' => $this->resolveAircraftCalendarEventColor($eventStatus),
        ];
    }

    private function resolveAircraftCalendarEventStatus(AircraftAvailabilityBlock $block): string
    {
        $reason = Str::lower(trim((string) ($block->reason ?? '')));
        $blockStatus = Str::lower(trim((string) ($block->status ?? '')));
        $blockType = Str::lower(trim((string) ($block->block_type ?? '')));
        $reservation = $block->reservation;
        $aircraftStatus = Str::lower(trim((string) ($block->aircraft?->status ?? '')));
        $paymentStatus = Str::lower(trim((string) ($reservation?->flightRequest?->payment_status ?: $reservation?->latestPayment?->status ?: '')));

        if (in_array($aircraftStatus, ['out_of_service', 'fuera_de_servicio', 'suspended', 'suspendida', 'blocked', 'bloqueada'], true)) {
            return 'out_of_service';
        }

        if ($blockType === 'out_of_service') {
            return 'out_of_service';
        }

        if (in_array($blockType, ['maintenance', 'inspection'], true)) {
            return 'maintenance';
        }

        if ($blockType === 'manual_block') {
            return 'manual_block';
        }

        if (str_contains($reason, 'mantenimiento') || str_contains($reason, 'maintenance')) {
            return 'maintenance';
        }

        if ($reservation && $block->start_datetime && $block->end_datetime && now()->between($block->start_datetime, $block->end_datetime)) {
            return 'in_flight';
        }

        if ($paymentStatus === 'paid') {
            return 'paid';
        }

        if (in_array($paymentStatus, ['pending', 'processing', 'pending_manual_payment', 'pending_manual_validation'], true)) {
            return 'pending_payment';
        }

        if ($blockStatus === 'cancelled') {
            return 'cancelled';
        }

        if ($blockStatus === 'released') {
            return 'released';
        }

        return $reservation ? 'reserved' : 'manual_block';
    }

    private function resolveAircraftCalendarReason(AircraftAvailabilityBlock $block, string $eventStatus): string
    {
        return match ($eventStatus) {
            'paid' => 'Reserva pagada',
            'pending_payment' => 'Pago pendiente',
            'in_flight' => 'Vuelo en curso',
            'maintenance' => 'Mantenimiento',
            'out_of_service' => 'Aeronave fuera de servicio',
            'released' => 'Bloqueo liberado',
            'cancelled' => 'Bloqueo cancelado',
            default => $block->reservation_id ? 'Reserva bloqueada' : 'Bloqueo manual',
        };
    }

    private function normalizeWorkflowPaymentStatus(?string $value): ?string
    {
        $normalizedValue = Str::lower(trim((string) ($value ?? '')));

        return match ($normalizedValue) {
            '', null => null,
            'pagado', 'paid', 'pago confirmado', 'payment_confirmed', 'confirmado', 'confirmed' => 'paid',
            'pendiente', 'pending', 'pendiente de pago', 'payment_pending', 'processing', 'en proceso' => 'pending',
            'retenido', 'held' => 'held',
            'reembolsado', 'refunded' => 'refunded',
            'cancelado', 'cancelled', 'canceled' => 'cancelled',
            'fallido', 'failed' => 'failed',
            default => $normalizedValue,
        };
    }

    private function resolveAircraftCalendarEventColor(string $eventStatus): string
    {
        return match ($eventStatus) {
            'paid' => '#22c55e',
            'pending_payment' => '#eab308',
            'in_flight' => '#3b82f6',
            'maintenance' => '#f97316',
            'out_of_service' => '#ef4444',
            'released', 'cancelled', 'manual_block', 'reserved' => '#9ca3af',
            default => '#9ca3af',
        };
    }

    private function deduplicateAircraftDocuments(iterable $documents)
    {
        return collect($documents)
            ->filter(fn ($document) => $document instanceof DocumentoAeronave)
            ->sortByDesc(fn (DocumentoAeronave $document) => (int) $document->id)
            ->unique(function (DocumentoAeronave $document) {
                $aircraftId = (int) ($document->aircraft_id ?: 0);
                $type = trim((string) ($document->document_type ?: $document->type ?: ''));
                $storagePath = trim((string) ($document->storage_path ?: ''));
                $documentUrl = trim((string) ($document->document_url ?: $document->file_url ?: ''));
                $documentName = trim((string) ($document->document_name ?: ''));

                if ($storagePath !== '') {
                    return sprintf('storage:%d:%s:%s', $aircraftId, $type, $storagePath);
                }

                if ($documentUrl !== '') {
                    return sprintf('url:%d:%s:%s', $aircraftId, $type, $documentUrl);
                }

                return sprintf('logical:%d:%s:%s', $aircraftId, $type, $documentName);
            })
            ->sortBy('id')
            ->values();
    }

    private function resolveAircraftDisplayName(?Aeronave $aircraft): string
    {
        if (! $aircraft) {
            return 'Aeronave sin nombre';
        }

        $registration = trim((string) ($aircraft->registration ?? ''));
        $model = trim((string) ($aircraft->model ?? ''));

        return trim(implode(' · ', array_filter([$registration, $model]))) ?: ($model !== '' ? $model : 'Aeronave sin nombre');
    }
}
