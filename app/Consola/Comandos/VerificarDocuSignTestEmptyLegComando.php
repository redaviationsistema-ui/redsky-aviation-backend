<?php

namespace App\Consola\Comandos;

use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Console\Command;
use Throwable;

final class VerificarDocuSignTestEmptyLegComando extends Command
{
    protected $signature = 'skygroup:verify-empty-leg-docusign-test {--execute : Request a TEST JWT token, never an envelope}';

    protected $description = 'Check Empty Legs DocuSign DEMO configuration and, only with --execute, request a scoped JWT token without creating an envelope.';

    public function handle(EmptyLegDocuSignProfileResolver $profiles, FinancialEnvironmentIdentityResolver $identity): int
    {
        if (config('financial_environment.environment') !== 'demo') {
            $this->error('DocuSign TEST connectivity checks require the separate financial DEMO service.');

            return self::FAILURE;
        }
        $identityStatus = $identity->demoIdentity();
        if (! $identityStatus['verified']) {
            $this->error('DEMO database identity is not verified; no DocuSign request was made.');

            return self::FAILURE;
        }

        $diagnostics = $profiles->diagnostics('test');
        if (! $diagnostics['available']) {
            $this->error('DocuSign TEST configuration is incomplete or incompatible.');
            $this->line('Missing checks: '.implode(', ', $diagnostics['missing']));

            return self::FAILURE;
        }
        $this->info('DocuSign TEST credentials and webhook HMAC configuration are present; no secret values are displayed.');
        if (! $this->option('execute')) {
            $this->comment('No network request made. Pass --execute to perform only the JWT grant check.');

            return self::SUCCESS;
        }

        try {
            $profiles->forScope('test')->verifyJwtConnectivity();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('DocuSign rejected or could not complete the TEST JWT check. Review server logs by request ID; no token or envelope was returned.');

            return self::FAILURE;
        }

        $this->info('DocuSign TEST JWT grant succeeded. The token was not printed and no envelope was created.');

        return self::SUCCESS;
    }
}
