<?php

namespace App\Http\Controladores;

use App\Servicios\Pagos\CharterTestFixtureGenerator;
use Illuminate\Http\Request;

class CharterTestFixtureAdminControlador extends ControladorBase
{
    public function store(Request $request, CharterTestFixtureGenerator $generator)
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'min:1'],
            'origin' => ['required', 'string', 'size:4', 'alpha'],
            'destination' => ['required', 'string', 'size:4', 'alpha', 'different:origin'],
            'departure_at' => ['required', 'date', 'after:now'],
            'passengers' => ['required', 'integer', 'min:1', 'max:20'],
            'amount_minor' => ['required', 'integer', 'min:100', 'max:100000000'],
            'currency' => ['required', 'string', 'in:USD,MXN,CAD,EUR'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $actor = $request->user();
        abort_unless(in_array((int) $actor->id, config('charter_payments.test_payment_admin_user_ids', []), true), 403, 'CHARTER_TEST_FIXTURE_ADMIN_NOT_ALLOWLISTED');
        $result = $generator->create($actor, $data, (string) $request->header('Idempotency-Key', ''),
            $request->ip(), $request->userAgent());

        return response()->json(['success' => true, 'fixture' => $result], $result['replayed'] ? 200 : 201);
    }
}
