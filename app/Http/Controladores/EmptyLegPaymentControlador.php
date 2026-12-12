<?php

namespace App\Http\Controladores;

use App\Enumeraciones\EmptyLegPaymentPurpose;
use App\Http\Requests\CreateEmptyLegPaymentIntentRequest;
use App\Servicios\EmptyLegs\EmptyLegPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegPaymentControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegPaymentService $payments) {}

    public function availability(Request $request, int $booking): JsonResponse
    {
        return $this->ok(['availability' => $this->payments->availability((int) $request->user()->id, $booking)]);
    }

    public function createIntent(CreateEmptyLegPaymentIntentRequest $request, int $booking): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        $result = $this->payments->createIntent(
            (int) $request->user()->id,
            $booking,
            EmptyLegPaymentPurpose::from($request->validated('purpose')),
            $key,
        );

        return $this->ok($result, 201);
    }

    public function index(Request $request, int $booking): JsonResponse
    {
        $payments = $this->payments->listForClient((int) $request->user()->id, $booking)
            ->map(fn ($attempt) => $this->payments->attemptResponse($attempt)['payment'])->values();

        return $this->ok(['payments' => $payments, 'server_time' => now('UTC')->toISOString()]);
    }

    public function show(Request $request, int $booking, string $payment): JsonResponse
    {
        return $this->ok(['payment' => $this->payments->attemptResponse(
            $this->payments->getForClient((int) $request->user()->id, $booking, $payment)
        )['payment']]);
    }

    public function reconcile(Request $request, int $booking, string $payment): JsonResponse
    {
        return $this->ok($this->payments->reconcile((int) $request->user()->id, $booking, $payment));
    }

    public function recover(Request $request, int $booking, string $payment): JsonResponse
    {
        $response = $this->payments->recoverExistingIntent((int) $request->user()->id, $booking, $payment);

        return $this->ok($response)->withHeaders(['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }
}
