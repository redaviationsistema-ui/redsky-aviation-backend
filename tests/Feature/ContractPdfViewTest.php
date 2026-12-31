<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\ContratoReserva;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\TramoReserva;
use App\Modelos\Usuario;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use ReflectionClass;
use Tests\TestCase;

class ContractPdfViewTest extends TestCase
{
    public function test_contract_pdf_view_renders_reference_style_with_dynamic_data(): void
    {
        $client = new Usuario([
            'name' => 'Jose Luis Hernandez',
            'email' => 'jose@example.com',
        ]);

        $provider = new Proveedor([
            'commercial_name' => 'Red Aviation',
            'company_name' => 'Red Aviation Company',
        ]);

        $aircraft = new Aeronave([
            'model' => 'Learjet 31A',
            'category' => 'Light Jet',
        ]);

        $reservation = new Reserva([
            'id' => 15,
            'reservation_code' => 'PV-260703-LOSJOS',
            'total_amount' => 2931.50,
            'currency' => 'USD',
        ]);
        $reservation->setRelation('client', $client);
        $reservation->setRelation('provider', $provider);
        $reservation->setRelation('aircraft', $aircraft);

        $contract = new ContratoReserva([
            'id' => 7,
            'contract_code' => 'CTR-260703-9HDVXN',
            'generated_at' => Carbon::parse('2026-07-03 12:00:00'),
        ]);

        $html = view('pdf.contract', [
            'contract' => $contract,
            'reservation' => $reservation,
            'snapshot' => [],
            'clientSnapshot' => [],
            'conditions' => [
                'Pago requerido antes de confirmacion final.',
                'Operacion sujeta a condiciones de seguridad y slot.',
            ],
            'segments' => [
                [
                    'order' => 1,
                    'origin' => 'MMTO',
                    'destination' => 'MMQT',
                    'departure' => '2026-07-03 15:00:00',
                ],
            ],
            'route' => 'MMTO + MMQT',
            'departureDate' => '03/07/2026 15:00',
            'aircraft' => 'Learjet 31A',
            'aircraftCategory' => 'Light Jet',
            'passengers' => '1 pasajero',
            'customerName' => 'Jose Luis Hernandez',
            'customerRepresentative' => 'Jose Luis Hernandez',
            'customerAddress' => 'Domicilio por confirmar',
            'serviceTier' => 'Servicio ejecutivo privado',
            'operator' => 'Sky Group Aviation',
            'contractDate' => '03/07/2026',
            'finalPrice' => '$2,931.50 USD',
            'depositText' => '$1,465.75 USD (50% del costo total)',
            'balanceText' => '$1,465.75 USD',
            'pricingRows' => [
                ['label' => 'Costo total del servicio', 'amount' => 2931.50],
                ['label' => 'Depósito requerido', 'amount' => 1465.75],
                ['label' => 'Saldo pendiente estimado', 'amount' => 1465.75],
            ],
            'logoPath' => public_path('logo.png'),
            'providerSignaturePath' => public_path('AUTOGRAFO/AUTOGRAFO JEFE.png'),
            'clientSignatureDataUrl' => '',
            'bankAccounts' => [
                [
                    'bank' => 'BANBAJIO',
                    'account' => '046 76313 20201',
                    'clabe' => '0304 209000 4337 2636',
                    'beneficiary' => 'TRANSPORTACION EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
                [
                    'bank' => 'BANREGIO',
                    'account' => '247 96234 0011',
                    'clabe' => '05842 0000 150761410',
                    'beneficiary' => 'TRANSPORTACION EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
                [
                    'bank' => 'BBVA',
                    'account' => '0122 912627',
                    'clabe' => '01243 800122 9126272',
                    'beneficiary' => 'TRANSPORTACION EXITOSA BELLIKAI S.A. DE C.V.',
                    'rfc' => 'TEB231030NU9',
                ],
            ],
            'includesItems' => [
                'Aeronave y tripulacion asignada para la ruta contratada.',
            ],
            'excludesItems' => [
                'Cambios de itinerario solicitados despues de la firma.',
            ],
        ])->render();

        $this->assertStringContainsString('Contrato de prestación de servicios de aviación ejecutiva', $html);
        $this->assertStringContainsString('SKY GROUP LLC', $html);
        $this->assertStringNotContainsString('SKY GROUP AVIATION', $html);
        $this->assertStringNotContainsString('Sky Group Aviation', $html);
        $this->assertStringContainsString('ANEXO A — DATOS COMERCIALES DE LA RESERVA', $html);
        $this->assertStringContainsString('Folio MUESTRA · PV-260703-LOSJOS', $html);
        $this->assertStringContainsString('CTR-260703-9HDVXN', $html);
        $this->assertStringContainsString('Learjet 31A', $html);
        $this->assertStringContainsString('Jose Luis Hernandez', $html);
        $this->assertStringContainsString('Itinerario contratado', $html);
        $this->assertStringContainsString('/sig_cliente/', $html);
        $this->assertStringContainsString('Aeropuerto de origen', $html);
        $this->assertStringContainsString('Hora local de salida', $html);
        $this->assertStringNotContainsString('Fecha de llegada', $html);
        $this->assertStringContainsString('MMTO', $html);
        $this->assertStringContainsString('MMQT', $html);
        $this->assertStringContainsString('Cuentas recaudadoras autorizadas', $html);
        $this->assertStringNotContainsString('Reservar', $html);
        $this->assertStringNotContainsString('Aircraft maintenance services', $html);
        $this->assertStringNotContainsString('Undefined variable', $html);
    }

    public function test_persisted_charter_itinerary_keeps_order_repeats_and_verified_local_times(): void
    {
        $reservation = new Reserva();
        $legs = new Collection([
            $this->leg(1, 'MMTO', 'MMUN', '2027-01-12 08:15:00', '2027-01-12 12:45:00'),
            $this->leg(2, 'MMUN', 'MMML', '2027-01-13 11:20:00', null),
            $this->leg(3, 'MMML', 'MMPR', '2027-01-15 14:05:00', null),
            $this->leg(4, 'MMPR', 'MMTO', '2027-01-18 17:40:00', null),
            $this->leg(5, 'MMTO', 'MMPR', '2027-01-19 06:00:00', null, true),
        ]);
        $reservation->setRelation('legs', $legs);
        $reservation->setRelation('flightRequest', null);

        $controller = (new ReflectionClass(\App\Http\Controladores\ReservaControlador::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'contractItinerarySegments');
        $segments = $method->invoke($controller, $reservation);

        $this->assertCount(4, $segments);
        $this->assertSame([1, 2, 3, 4], array_column($segments, 'order'));
        $this->assertSame(['MMUN', 'MMML', 'MMPR', 'MMTO'], array_column($segments, 'destination'));
        $this->assertSame('12/01/2027', $segments[0]['departure_date']);
        $this->assertSame('08:15', $segments[0]['departure_time']);
        $this->assertSame('12:45', $segments[0]['arrival_time']);
        $this->assertSame('', $segments[1]['arrival_date']);
        $this->assertSame('18/01/2027', $segments[3]['departure_date']);
        $this->assertSame('', $segments[3]['departure_timezone']);
    }

    private function leg(int $order, string $origin, string $destination, string $departure, ?string $arrival, bool $repositioning = false): TramoReserva
    {
        $leg = new TramoReserva([
            'leg_order' => $order,
            'origin' => $origin,
            'destination' => $destination,
            'departure_datetime' => Carbon::parse($departure),
            'arrival_datetime' => $arrival === null ? null : Carbon::parse($arrival),
        ]);
        $leg->setAttribute('id', $order);
        $leg->setAttribute('is_repositioning', $repositioning);
        $leg->setRelation('originAirport', new Aeropuerto([
            'icao' => $origin,
            'city' => $origin,
            'timezone' => $this->airportTimezone($origin),
        ]));
        $leg->setRelation('destinationAirport', new Aeropuerto([
            'icao' => $destination,
            'city' => $destination,
            'timezone' => $this->airportTimezone($destination),
        ]));

        return $leg;
    }

    private function airportTimezone(string $code): ?string
    {
        return match ($code) {
            'MMTO' => 'America/Mexico_City',
            'MMUN' => 'America/Cancun',
            'MMML' => 'UTC',
            default => null,
        };
    }
}
