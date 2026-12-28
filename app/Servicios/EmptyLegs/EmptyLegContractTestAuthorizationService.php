<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractTestAuthorization;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Usuario;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmptyLegContractTestAuthorizationService
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $testAccess,
        private readonly EmptyLegContractTemplateRegistry $templates,
        private readonly EmptyLegDocuSignProfileResolver $profiles,
    ) {}

    public function active(EmptyLegBooking $booking): bool
    {
        if (! (bool) $booking->is_test || ! $this->demoIdentityVerified() || ! $this->testAccess->bookingIsSynthetic($booking)) {
            return false;
        }
        if (! Schema::hasTable('empty_leg_contract_test_authorizations')) return false;

        $authorization = EmptyLegContractTestAuthorization::query()
            ->where('empty_leg_booking_id', $booking->id)->where('status', 'active')
            ->where('expires_at', '>', now())->first();
        $template = $this->templates->active('test');

        return $authorization !== null && $template !== null
            && hash_equals((string) $authorization->template_version, (string) $template->version);
    }

    public function show(EmptyLegBooking $booking): ?EmptyLegContractTestAuthorization
    {
        abort_unless((bool) $booking->is_test, 404);
        if (! Schema::hasTable('empty_leg_contract_test_authorizations')) return null;

        return EmptyLegContractTestAuthorization::query()->with(['authorizedBy:id,name', 'revokedBy:id,name'])
            ->where('empty_leg_booking_id', $booking->id)->latest('id')->first();
    }

    /** An explicit administrator revocation remains a per-booking veto under the global TEST policy. */
    public function hasRevokedException(EmptyLegBooking $booking): bool
    {
        if (! (bool) $booking->is_test || ! Schema::hasTable('empty_leg_contract_test_authorizations')) return false;

        return EmptyLegContractTestAuthorization::query()->where('empty_leg_booking_id', $booking->id)
            ->latest('id')->value('status') === 'revoked';
    }

    public function authorize(
        EmptyLegBooking $booking,
        Usuario $actor,
        string $reason,
        \DateTimeInterface $expiresAt,
        ?string $ip,
        ?string $agent,
    ): EmptyLegContractTestAuthorization {
        abort_unless((bool) $booking->is_test, 409, 'test_booking_required');
        abort_unless($this->demoIdentityVerified(), 409, 'financial_demo_identity_unverified');
        abort_unless($this->testAccess->bookingIsSynthetic($booking), 409, 'test_booking_not_authorized_or_synthetic');
        $template = $this->templates->active('test');
        abort_unless($template !== null, 409, 'approved_test_contract_template_unavailable');
        abort_unless($this->profiles->unavailableReason($booking) === null, 409, 'docusign_test_unavailable');

        return DB::transaction(function () use ($booking, $actor, $reason, $expiresAt, $ip, $agent, $template): EmptyLegContractTestAuthorization {
            EmptyLegBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $now = now();
            $active = EmptyLegContractTestAuthorization::query()->where('empty_leg_booking_id', $booking->id)
                ->where('status', 'active')->lockForUpdate()->first();
            if ($active && $active->expires_at->lte($now)) {
                $active->forceFill(['status' => 'expired'])->save();
                $active = null;
            }
            abort_if($active !== null, 409, 'test_contract_authorization_already_active');

            $authorization = EmptyLegContractTestAuthorization::query()->create([
                'empty_leg_booking_id' => $booking->id,
                'authorized_by_user_id' => $actor->id,
                'template_version' => (string) $template->version,
                'status' => 'active', 'reason' => $reason, 'authorized_at' => $now,
                'expires_at' => $expiresAt, 'ip_address' => $ip, 'user_agent' => $agent,
            ]);
            $this->audit($actor, 'authorized', $authorization, $reason, $ip, $agent, null);

            return $authorization->load('authorizedBy:id,name');
        }, 3);
    }

    public function revoke(
        EmptyLegContractTestAuthorization $authorization,
        Usuario $actor,
        string $reason,
        ?string $ip,
        ?string $agent,
    ): EmptyLegContractTestAuthorization {
        return DB::transaction(function () use ($authorization, $actor, $reason, $ip, $agent): EmptyLegContractTestAuthorization {
            $row = EmptyLegContractTestAuthorization::query()->whereKey($authorization->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->status === 'active', 409, 'test_contract_authorization_not_active');
            $before = ['status' => $row->status, 'expires_at' => $row->expires_at?->toIso8601String()];
            $row->forceFill(['status' => 'revoked', 'revoked_by_user_id' => $actor->id,
                'revoked_at' => now(), 'revoked_reason' => $reason])->save();
            $this->audit($actor, 'revoked', $row, $reason, $ip, $agent, $before);

            return $row->load(['authorizedBy:id,name', 'revokedBy:id,name']);
        }, 3);
    }

    private function demoIdentityVerified(): bool
    {
        if (config('financial_environment.environment') !== 'demo') return false;

        return app(FinancialEnvironmentIdentityResolver::class)->demoIdentity()['verified'] === true;
    }

    private function audit(Usuario $actor, string $action, EmptyLegContractTestAuthorization $row, string $reason, ?string $ip, ?string $agent, ?array $before): void
    {
        abort_unless(Schema::hasTable('audit_logs'), 503, 'audit_unavailable');
        RegistroAuditoria::query()->create([
            'admin_user_id' => $actor->id, 'user_id' => null,
            'action' => $action, 'module' => 'empty_legs_test_contracts',
            'entity' => 'empty_leg_contract_test_authorization', 'entity_id' => $row->id,
            'reason' => $reason, 'result' => 'success', 'old_values' => $before,
            'new_values' => ['booking_id' => (int) $row->empty_leg_booking_id, 'template_version' => $row->template_version, 'status' => $row->status,
                'expires_at' => $row->expires_at?->toIso8601String()],
            'description' => "Empty Legs TEST contract authorization {$action}",
            'ip_address' => $ip, 'user_agent' => $agent,
        ]);
    }
}
