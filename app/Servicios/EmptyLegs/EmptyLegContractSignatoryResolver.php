<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\Usuario;

final class EmptyLegContractSignatoryResolver
{
    public function templateRequiresRepresentative(EmptyLegContractTemplate $template): bool
    {
        return $template->view_name === 'pdf.empty_leg_contract_sky_group_draft';
    }

    public function representativeForTemplate(EmptyLegContractTemplate $template): Usuario
    {
        abort_unless($this->templateRequiresRepresentative($template), 409, 'contract_representative_not_required');
        abort_unless(in_array(data_get($template->company_snapshot, 'signature_order', 'representative_first'), ['client_first', 'representative_first'], true), 409, 'contract_signer_order_invalid');
        abort_unless($this->authorityConfirmed($template), 409, 'contract_representative_authority_not_confirmed');
        $representative = $this->configuredRepresentative($template);
        abort_unless($representative, 409, 'contract_representative_not_configured');

        return $representative;
    }

    public function representativeConfigured(EmptyLegContractTemplate $template): bool
    {
        return ! $this->templateRequiresRepresentative($template)
            || ($this->configuredRepresentative($template) !== null
                && $this->authorityConfirmed($template));
    }

    private function authorityConfirmed(EmptyLegContractTemplate $template): bool
    {
        return (bool) data_get($template->company_snapshot, 'authorized_representative_authority_confirmed', false)
            && filled(data_get($template->company_snapshot, 'authorized_representative_authority_reference'))
            && (int) data_get($template->company_snapshot, 'authorized_representative_authority_confirmed_by_user_id', 0) > 0
            && filled(data_get($template->company_snapshot, 'authorized_representative_authority_confirmed_at'));
    }

    private function configuredRepresentative(EmptyLegContractTemplate $template): ?Usuario
    {
        $id = (int) data_get($template->company_snapshot, 'authorized_representative_user_id', 0);
        $representative = $id > 0 ? Usuario::query()->find($id) : null;

        return $representative
            && $representative->role === Usuario::ROLE_ADMIN
            && $representative->status === 'active'
            && filled($representative->email)
            && $representative->email_verified_at !== null ? $representative : null;
    }

    /** @return array{order: array<int, string>, signers: array<int, array<string, mixed>>} */
    public function forBooking(EmptyLegBooking $booking, EmptyLegContractTemplate $template): array
    {
        $booking->loadMissing('client');
        $client = $booking->client;
        abort_unless($client && filled($client->name) && filled($client->email), 409, 'contract_client_signer_not_configured');

        $roles = ['client'];
        $representative = null;
        if ($this->templateRequiresRepresentative($template)) {
            $representative = $this->representativeForTemplate($template);
            $configuredOrder = data_get($template->company_snapshot, 'signature_order', 'representative_first');
            abort_unless(in_array($configuredOrder, ['client_first', 'representative_first'], true), 409, 'contract_signer_order_invalid');
            $roles = $configuredOrder === 'representative_first'
                ? ['representative', 'client']
                : ['client', 'representative'];
        }

        $identity = [
            'client' => ['user_id' => (int) $client->id, 'name' => (string) $client->name, 'email' => (string) $client->email,
                'embedded' => true, 'anchor' => '/sig_empty_leg_client/', 'date_anchor' => '/date_empty_leg_client/'],
        ];
        if ($representative) {
            $identity['representative'] = ['user_id' => (int) $representative->id, 'name' => (string) $representative->name,
                'email' => (string) $representative->email, 'embedded' => false,
                'anchor' => '/sig_empty_leg_representative/', 'date_anchor' => '/date_empty_leg_representative/'];
        }

        $signers = [];
        foreach ($roles as $index => $role) {
            $signers[] = $identity[$role] + ['role' => $role, 'recipient_id' => (string) ($index + 1), 'routing_order' => (string) ($index + 1)];
        }

        return ['order' => $roles, 'signers' => $signers];
    }
}
