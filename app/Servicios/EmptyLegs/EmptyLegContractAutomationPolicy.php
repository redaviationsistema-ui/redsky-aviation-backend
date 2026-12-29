<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\ConfiguracionSistema;
use App\Modelos\Usuario;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Support\Facades\DB;

/** Fail-closed, separately scoped contract automation policy. */
final class EmptyLegContractAutomationPolicy
{
    private const TEST_KEY = 'empty_legs.contract_automation.test';
    private const LIVE_KEY = 'empty_legs.contract_automation.live';

    public function __construct(
        private readonly EmptyLegFinancialIsolation $isolation,
        private readonly EmptyLegContractTemplateRegistry $templates,
    ) {}

    public function enabled(string $scope): bool
    {
        abort_unless(in_array($scope, ['test', 'live'], true), 404, 'contract_automation_scope_invalid');
        $requested = (bool) ConfiguracionSistema::query()->where('key', $scope === 'test' ? self::TEST_KEY : self::LIVE_KEY)->first()?->value;
        if (! $requested) return false;

        if ($scope === 'test') {
            return (bool) config('financial_environment.empty_leg_contract_auto_test_allowed', false)
                && config('financial_environment.environment') === 'live'
                && (bool) config('financial_environment.empty_legs_enabled')
                && $this->isolation->status()['verified'];
        }

        return (bool) config('financial_environment.empty_leg_contract_auto_live_allowed', false)
            && config('financial_environment.environment') === 'live'
            && (bool) config('financial_environment.empty_legs_enabled');
    }

    public function status(): array
    {
        $testIsolation = $this->isolation->status();
        $requestedTest = (bool) ConfiguracionSistema::query()->where('key', self::TEST_KEY)->first()?->value;
        $requestedLive = (bool) ConfiguracionSistema::query()->where('key', self::LIVE_KEY)->first()?->value;

        return [
            'test' => ['requested' => $requestedTest, 'enabled' => $this->enabled('test'),
                'environment' => 'per_booking', 'deployment_gate' => (bool) config('financial_environment.empty_leg_contract_auto_test_allowed', false),
                'isolation' => $testIsolation,
                'template' => $this->templateStatus('test')],
            'live' => ['requested' => $requestedLive, 'enabled' => $this->enabled('live'),
                'environment' => config('financial_environment.environment'),
                'deployment_gate' => (bool) config('financial_environment.empty_leg_contract_auto_live_allowed', false),
                'template' => $this->templateStatus('live')],
        ];
    }

    private function templateStatus(string $scope): array
    {
        $template = $this->templates->active($scope);

        return ['available' => $template !== null, 'version' => $template?->version,
            'integrity_valid' => $template !== null];
    }

    public function update(Usuario $actor, bool $test, bool $live, string $reason, ?string $ip, ?string $agent, ?string $requestId): array
    {
        abort_unless(trim($reason) !== '', 422, 'automation_policy_reason_required');
        if ($live) {
            abort_unless((bool) config('financial_environment.empty_leg_contract_auto_live_allowed', false)
                && config('financial_environment.environment') === 'live', 409, 'live_contract_automation_requires_deployment_gate');
        }
        if ($test) {
            abort_unless((bool) config('financial_environment.empty_leg_contract_auto_test_allowed', false), 409, 'test_contract_automation_requires_deployment_gate');
            abort_unless(config('financial_environment.environment') === 'live', 409, 'single_backend_financial_environment_required');
            abort_unless((bool) config('financial_environment.empty_legs_enabled'), 409, 'empty_legs_disabled');
            abort_unless($this->isolation->status()['verified'], 409, 'test_financial_scope_unverified');
        }
        $before = $this->status();
        DB::transaction(function () use ($test, $live, $actor, $before, $reason, $ip, $agent, $requestId): void {
            ConfiguracionSistema::query()->updateOrCreate(['key' => self::TEST_KEY], ['group' => 'empty_legs_contracts', 'value' => $test]);
            ConfiguracionSistema::query()->updateOrCreate(['key' => self::LIVE_KEY], ['group' => 'empty_legs_contracts', 'value' => $live]);
            $after = $this->status();
            app(AdminAuditServicio::class)->record(
                actor: $actor, action: 'empty_leg_contract_automation_policy_updated', module: 'empty_legs_contracts',
                entity: 'contract_automation_policy', before: $before, after: $after, reason: $reason,
                metadata: ['scope' => 'test'], ipAddress: $ip, userAgent: $agent, requestId: $requestId,
            );
        }, 3);
        $after = $this->status();

        return $after;
    }
}
