<?php

namespace App\Consola\Comandos;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Illuminate\Console\Command;

class BootstrapFinancialPermissionsAdminCommand extends Command
{
    protected $signature = 'financial-permissions:bootstrap-admin {user_id : Existing active administrator user ID} {--reason= : Required audit reason}';
    protected $description = 'Explicitly bootstrap the first financial permissions administrator from the local CLI';

    public function handle(FinancialPermissionService $permissions): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Bootstrap requires an interactive CLI session.');
            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));
        if (mb_strlen($reason) < 8 || mb_strlen($reason) > 500) {
            $this->error('Provide --reason with 8 to 500 characters.');
            return self::FAILURE;
        }

        $user = Usuario::query()->find((int) $this->argument('user_id'));
        if (! $user || $user->status !== 'active' || ! $user->hasRole(Usuario::ROLE_ADMIN)) {
            $this->error('The target must be an existing active administrator.');
            return self::FAILURE;
        }

        $this->warn('This grants financial_permissions.read, assign and revoke to the selected administrator.');
        if (! $this->confirm("Confirm bootstrap for user {$user->id} ({$user->email})?", false)) {
            $this->info('No permission assignments were made.');
            return self::SUCCESS;
        }

        $permissions->bootstrapGrant($user, $user, $reason);
        $this->info('Financial permission administration bootstrapped and audited.');
        return self::SUCCESS;
    }
}
