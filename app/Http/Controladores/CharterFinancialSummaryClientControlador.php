<?php

namespace App\Http\Controladores;

use App\Modelos\Reserva;
use App\Servicios\Pagos\CharterFinancialSummaryService;
use Illuminate\Http\Request;

class CharterFinancialSummaryClientControlador extends ControladorBase
{
    public function show(Request $request, Reserva $reservation, CharterFinancialSummaryService $service)
    {
        abort_if($reservation->client_id !== $request->user()->id && ! $request->user()->hasRole('admin'), 403);

        $summary = $service->summarize($reservation, includeAuthorization: false);
        return $this->ok(['financial_summary' => [
            'reservation_id' => $summary['reservation_id'],
            'obligation' => $summary['obligation'],
            'totals' => $summary['totals'],
            'financial_status' => $summary['financial_status'],
            // Keep successful Stripe TEST simulations visible to the customer
            // without mixing them into commercial totals or transactions.
            'test_simulations' => array_map(static fn (array $simulation) => [
                'generation' => $simulation['generation'],
                'status' => $simulation['status'],
                'amount_minor' => $simulation['amount_minor'],
                'currency' => $simulation['currency'],
                'mode' => $simulation['mode'],
                'livemode' => $simulation['livemode'],
                'commercial_settlement' => $simulation['commercial_settlement'],
            ], $summary['test_simulations']),
            'refund_status' => $summary['refund_status'],
            'contractual_status' => $summary['contractual_status'],
            'contract' => $summary['contract'],
            'operational_status' => $summary['operational_status'],
            'reservation_operational_status' => $summary['reservation_operational_status'],
            'flight_operational_status' => $summary['flight_operational_status'],
            'transactions' => array_map(static fn (array $transaction) => [
                'method' => $transaction['method'],
                'amount_minor' => $transaction['amount_minor'],
                'currency' => $transaction['currency'],
                'status' => $transaction['status'],
                'created_at' => $transaction['created_at'],
                'confirmed_at' => $transaction['confirmed_at'],
                'refund' => [
                    'status' => $transaction['refund']['status'],
                    'amount_minor' => $transaction['refund']['amount_minor'],
                ],
            ], $summary['transactions']),
        ]]);
    }
}
