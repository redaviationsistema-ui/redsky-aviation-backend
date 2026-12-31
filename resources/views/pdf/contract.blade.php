<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $contract->contract_code ?: 'Contrato de reserva' }}</title>
    <style>
        @page { size: letter portrait; margin: 56px 52px 56px; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #202936;
            background: #ffffff;
            font-family: DejaVu Sans, sans-serif;
            font-size: 10pt;
            line-height: 1.36;
        }
        table { border-collapse: collapse; }
        .cover-head { width: 100%; margin: 0 0 5px; }
        .cover-head td { vertical-align: middle; }
        .contract-logo { display: block; width: 45mm; max-width: 100%; height: auto; }
        .cover-brand { display: block; margin-top: 1px; color: #101D2C; font-size: 7.5pt; font-weight: 700; letter-spacing: .08em; }
        .cover-meta { text-align: right; color: #667085; font-size: 8.5pt; line-height: 1.5; }
        .cover-meta strong { color: #101D2C; font-size: 9pt; }
        .document-kicker { margin: 0 0 5px; color: #8b7446; font-size: 8pt; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
        h1 { margin: 0; color: #101D2C; font-size: 22pt; line-height: 1.16; font-weight: 700; }
        .cover-subtitle { margin: 5px 0 8px; max-width: 470px; color: #667085; font-size: 10pt; }
        .gold-rule { height: 2px; margin: 0 0 9px; background: #B69A60; }
        .route-card {
            margin: 0 0 9px;
            padding: 9px 12px 9px;
            color: #ffffff;
            background: #101D2C;
            border-left: 4px solid #B69A60;
            page-break-inside: avoid;
        }
        .route-card__eyebrow { margin-bottom: 5px; color: #D8C49C; font-size: 8pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
        .route-flow { width: 100%; }
        .route-stop { display: inline-block; vertical-align: middle; margin: 0 3px 5px 0; page-break-inside: avoid; }
        .route-node { display: inline-block; max-width: 126px; padding: 2px 0; vertical-align: middle; white-space: normal; }
        .route-node__code { display: block; color: #ffffff; font-size: 16pt; line-height: 1.15; font-weight: 700; white-space: nowrap; }
        .route-node__city { display: block; margin-top: 2px; color: #D8C49C; font-size: 8pt; line-height: 1.25; }
        .route-arrow { display: inline-block; margin: 0 2px; color: #D8C49C; font-size: 13pt; font-weight: 700; vertical-align: middle; white-space: nowrap; }
        .route-leg-grid { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 6px 3px; }
        .route-leg-grid td { width: 50%; padding: 5px 7px; border-top: 1px solid #344354; vertical-align: middle; }
        .route-leg-label { margin-bottom: 3px; color: #B8C2CE; font-size: 7pt; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; }
        .route-leg-points { width: 100%; table-layout: fixed; }
        .route-leg-points td { width: 45%; padding: 0; border: 0; }
        .route-leg-points td.route-leg-arrow-cell { width: 10%; text-align: center; color: #D8C49C; font-size: 13pt; font-weight: 700; }
        .route-leg-code { display: block; color: #ffffff; font-size: 13pt; font-weight: 700; white-space: nowrap; }
        .route-leg-city { display: block; margin-top: 2px; color: #D8C49C; font-size: 7.5pt; line-height: 1.2; }
        .route-facts { width: 100%; margin-top: 5px; border-top: 1px solid #344354; }
        .route-facts td { width: 25%; padding: 5px 8px 0 0; vertical-align: top; }
        .fact-label { display: block; color: #B8C2CE; font-size: 7.5pt; text-transform: uppercase; letter-spacing: .06em; }
        .fact-value { display: block; margin-top: 2px; color: #ffffff; font-size: 9pt; font-weight: 700; }
        .section { margin: 9px 0 0; }
        .section-heading { margin: 0 0 5px; padding: 0 0 4px; color: #101D2C; border-bottom: 1px solid #B69A60; font-size: 13pt; line-height: 1.2; page-break-after: avoid; }
        .section-heading small { display: block; margin-top: 3px; color: #667085; font-size: 8.5pt; font-weight: 400; }
        .section-intro { margin: 0 0 5px; color: #667085; font-size: 9pt; }
        .commercial-grid { width: 100%; margin: 0 -3px; }
        .commercial-grid td { width: 25%; padding: 3px; vertical-align: top; }
        .info-card { padding: 7px 8px; border: 1px solid #E2DDD4; background: #ffffff; page-break-inside: avoid; }
        .info-card__label { display: block; color: #667085; font-size: 7.5pt; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; }
        .info-card__value { display: block; margin-top: 4px; color: #202936; font-size: 10pt; line-height: 1.32; font-weight: 700; overflow-wrap: break-word; }
        .info-card__hint { display: block; margin-top: 3px; color: #667085; font-size: 8.5pt; }
        .annex-banner { margin: 10px 0 6px; padding: 7px 10px; color: #ffffff; background: #192B3D; border-left: 4px solid #B69A60; page-break-inside: avoid; page-break-after: avoid; }
        .annex-banner strong { display: block; font-size: 13pt; letter-spacing: .03em; }
        .annex-banner span { display: block; margin-top: 2px; color: #D8C49C; font-size: 8.5pt; }
        .detail-grid { width: 100%; }
        .detail-grid tr { page-break-inside: avoid; }
        .detail-grid td { width: 33.333%; padding: 3px 7px 3px 0; vertical-align: top; border-bottom: 1px solid #E2DDD4; }
        .detail-label { display: block; color: #667085; font-size: 8pt; text-transform: uppercase; }
        .detail-value { display: block; margin-top: 2px; color: #202936; font-size: 9.5pt; font-weight: 700; overflow-wrap: break-word; }
        .itinerary-table, .economic-table, .bank-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .itinerary-table { font-size: 8.5pt; }
        .itinerary-table thead { display: table-header-group; page-break-inside: avoid; page-break-after: avoid; }
        .itinerary-table tr { page-break-inside: avoid; }
        .itinerary-table th { padding: 5px 6px; color: #ffffff; background: #192B3D; border-right: 1px solid #344354; text-align: left; font-size: 7.5pt; line-height: 1.25; }
        .itinerary-table th:last-child { border-right: 0; }
        .itinerary-table td { padding: 5px 6px; color: #202936; background: #ffffff; border-bottom: 1px solid #E2DDD4; vertical-align: top; overflow-wrap: break-word; }
        .itinerary-table tbody tr:nth-child(even) td { background: #F7F5F0; }
        .itinerary-table .leg-number { width: 7%; text-align: center; }
        .itinerary-table .airport-column { width: 20%; }
        .itinerary-table .date-column { width: 15%; }
        .itinerary-table .time-column { width: 12%; }
        .airport-code { display: block; color: #101D2C; font-size: 10pt; font-weight: 700; white-space: nowrap; }
        .airport-city { display: block; margin-top: 2px; color: #667085; font-size: 8pt; line-height: 1.25; }
        .no-legs { padding: 10px; color: #667085; background: #F7F5F0; }
        .economic-wrap { margin-top: 7px; padding: 8px; border: 1px solid #E2DDD4; background: #F7F5F0; }
        .economic-title { margin: 0 0 5px; color: #101D2C; font-size: 11pt; font-weight: 700; }
        .economic-table td { padding: 4px 2px; border-bottom: 1px solid #E2DDD4; vertical-align: top; }
        .economic-table tr:last-child td { border-bottom: 0; }
        .economic-label { color: #667085; font-size: 9pt; }
        .economic-value { color: #202936; text-align: right; font-size: 10pt; font-weight: 700; font-variant-numeric: tabular-nums; }
        .economic-total td { padding-top: 6px; color: #101D2C; border-top: 1px solid #B69A60; font-size: 11pt; font-weight: 700; }
        .economic-total .economic-value { color: #101D2C; font-size: 14pt; }
        .two-column { width: 100%; margin-top: 6px; border-collapse: separate; border-spacing: 6px 0; }
        .two-column td { width: 50%; padding: 0; vertical-align: top; }
        .scope-card { padding: 8px 9px; border: 1px solid #E2DDD4; background: #ffffff; }
        .scope-card--excluded { background: #F7F5F0; }
        .scope-card h3 { margin: 0 0 6px; color: #101D2C; font-size: 10pt; }
        .scope-card ul { margin: 0; padding-left: 16px; }
        .scope-card li { margin: 0 0 4px; color: #202936; font-size: 9pt; }
        .legal-intro { margin: 6px 0; color: #667085; font-size: 9pt; }
        .terms-intro { page-break-after: avoid; }
        .legal-section { margin: 0 0 6px; }
        .legal-title { margin: 0 0 3px; color: #101D2C; font-size: 10.5pt; font-weight: 700; page-break-after: avoid; }
        .legal-section p { margin: 0 0 4px; color: #202936; font-size: 9.5pt; line-height: 1.34; text-align: justify; orphans: 2; widows: 2; }
        .account-grid { width: 100%; border-collapse: separate; border-spacing: 7px; }
        .account-section { page-break-inside: avoid; }
        .account-grid td { width: 50%; padding: 0; vertical-align: top; }
        .account-card { padding: 6px 8px; border: 1px solid #E2DDD4; background: #F7F5F0; page-break-inside: avoid; }
        .account-card h3 { margin: 0 0 5px; color: #101D2C; font-size: 10pt; }
        .bank-table td { padding: 2px 0; border-bottom: 1px solid #E2DDD4; vertical-align: top; }
        .bank-table tr:last-child td { border-bottom: 0; }
        .bank-label { width: 34%; padding-right: 8px !important; color: #667085; font-size: 8pt; }
        .bank-value { color: #202936; font-size: 9pt; font-weight: 700; overflow-wrap: break-word; }
        .bank-value--numeric { white-space: nowrap; letter-spacing: .02em; font-size: 8pt; }
        .security-box { margin-top: 5px; padding: 5px 8px; border: 1px solid #E2DDD4; background: #ffffff; }
        .security-box strong { color: #101D2C; }
        .security-hash { margin-top: 3px; color: #667085; font-size: 7.5pt; word-wrap: break-word; }
        .signature-section { margin-top: 5px; page-break-inside: avoid; }
        .signature-grid { width: 100%; border-collapse: separate; border-spacing: 8px 0; }
        .signature-grid td { width: 50%; padding: 0; vertical-align: top; }
        .signature-card { padding: 6px 8px; border: 1px solid #E2DDD4; background: #ffffff; page-break-inside: avoid; }
        .signature-card h3 { margin: 0 0 4px; color: #101D2C; font-size: 10pt; }
        .signature-legal-name { color: #667085; font-size: 8.5pt; }
        .signature-space { position: relative; height: 44px; margin-top: 6px; border-bottom: 1px solid #667085; }
        .signature-image { max-width: 150px; max-height: 56px; }
        .signature-anchor { position: absolute; left: 4px; bottom: 4px; color: #ffffff; font-size: 1px; line-height: 1px; }
        .signature-caption { margin-top: 5px; color: #667085; font-size: 8pt; }
        .signature-date { margin-top: 6px; color: #202936; font-size: 8.5pt; }
        .confidentiality { margin-top: 3px; color: #667085; font-size: 7.5pt; text-align: center; page-break-inside: avoid; }
    </style>
</head>
@php
    $contractCode = $contract->contract_code ?: ('CTR-'.$reservation->id);
    $reservationCode = $reservation->reservation_code ?: ('SKY-'.$reservation->id);
    $reservationDisplay = (int) ($reservation->id ?? 0) > 0
        ? $reservationCode
        : 'MUESTRA · '.$reservationCode;
    $documentHash = strtoupper(hash('sha256', implode('|', [
        $contractCode,
        $reservationCode,
        (string) $route,
        (string) $finalPrice,
        (string) optional($contract->generated_at)->timestamp,
    ])));
    $validationCode = strtoupper(substr($documentHash, 0, 12));
    $issueDate = $contractDate ?: now()->format('d/m/Y');
    $reservationDateTime = $departureDate ?: 'Pendiente';
    $originLabel = $segments[0]['origin'] ?? 'Origen por definir';
    $destinationLabel = $segments[count($segments) - 1]['destination'] ?? 'Destino por definir';
    $operatorName = trim((string) $operator);
    $operatorDisplay = strcasecmp($operatorName, 'Sky Group Aviation') === 0
        ? 'SKY GROUP LLC'
        : ($operatorName !== '' ? $operatorName : 'Red Aviation');
    $clientDisplay = trim((string) $customerName) !== '' ? $customerName : 'Cliente por confirmar';
    $routeNode = static function (?string $label): array {
        $parts = preg_split('/\s+·\s+/', trim((string) $label), 2) ?: [];

        return [
            'code' => trim((string) ($parts[0] ?? '')),
            'city' => trim((string) ($parts[1] ?? '')),
        ];
    };
    $routeLabels = [];
    if ($segments !== []) {
        $routeLabels[] = $segments[0]['origin'] ?? '';
        foreach ($segments as $segment) {
            $routeLabels[] = $segment['destination'] ?? '';
        }
    }
    $routeNodes = array_map($routeNode, $routeLabels);
    $firstRouteCode = $routeNodes[0]['code'] ?? '';
    $lastRouteCode = $routeNodes[count($routeNodes) - 1]['code'] ?? '';
    $hasContractedReturn = count($segments) > 1 && $firstRouteCode !== '' && $firstRouteCode === $lastRouteCode;
    $flightType = count($segments) === 0
        ? 'Itinerario por confirmar'
        : (count($segments) === 1
            ? 'Vuelo de solo ida'
            : ($hasContractedReturn
                ? (count($segments) === 2 ? 'Vuelo de ida y vuelta' : 'Multidestino con regreso')
                : 'Multidestino abierto'));
    $lastSegment = $segments[count($segments) - 1] ?? [];
    $returnDate = $hasContractedReturn && filled($lastSegment['departure_date'] ?? null)
        ? $lastSegment['departure_date']
        : null;
    $hasArrivalData = collect($segments)->contains(fn ($segment) => filled($segment['arrival_date'] ?? null) || filled($segment['arrival_time'] ?? null));
    $currency = strtoupper((string) ($clientSnapshot['currency'] ?? $snapshot['currency'] ?? $reservation->currency ?? 'USD'));
    $clauses = [
        [
            'title' => '1. Definiciones',
            'body' => [
                'Para efectos del presente contrato, el "Prestador del Servicio" sera RED AVIATION COMPANY S.A. DE C.V. y el "Cliente" sera la persona fisica o moral que contrata la coordinacion del servicio aereo privado. El "Servicio" comprende la gestion comercial, operativa y documental de la reserva descrita en este instrumento.',
            ],
        ],
        [
            'title' => '2. Objeto del contrato',
            'body' => [
                'El Prestador coordina y gestiona un servicio de aviacion ejecutiva privada para la ruta '.$route.', con aeronave '.$aircraft.' y configuracion compatible con '.$passengers.'. La operacion final queda sujeta a disponibilidad, slots, permisos, meteorologia y criterios de seguridad operacional.',
            ],
        ],
        [
            'title' => '3. Servicios contratados',
            'body' => [
                'La reserva incluye la coordinacion comercial del vuelo, la asignacion de aeronave y tripulacion conforme al itinerario aprobado, la supervision operativa del servicio y el seguimiento documental necesario para su correcta ejecucion.',
                'Los servicios complementarios no previstos expresamente, asi como ajustes por tiempos de espera, cambios de ruta, permisos especiales, pernoctas, catering extraordinario o transportacion terrestre, se cotizaran por separado cuando resulten aplicables.',
            ],
        ],
        [
            'title' => '4. Costo total, deposito y saldo',
            'body' => [
                'El costo total estimado del servicio asciende a '.$finalPrice.'.',
            ],
        ],
        [
            'title' => '5. Condiciones de pago',
            'body' => [
                'El Cliente realizara los pagos mediante transferencia bancaria a las cuentas autorizadas por el Prestador del Servicio. La confirmacion definitiva del vuelo podra condicionarse a la acreditacion del deposito o del pago total, segun la cercania de la fecha de salida y la politica operativa aplicable.',
            ],
        ],
        [
            'title' => '6. Cambios, cancelaciones y reembolsos',
            'body' => [
                'Cualquier cambio o cancelacion solicitado por el Cliente estara sujeto a disponibilidad, penalidades aplicables, costos ya comprometidos frente a operadores, FBO, permisos, slots y proveedores complementarios. Los reembolsos, en caso de proceder, se limitaran a montos efectivamente recuperables por el Prestador del Servicio.',
            ],
        ],
        [
            'title' => '7. Responsabilidades del Cliente',
            'body' => [
                'El Cliente debera proporcionar con oportunidad los nombres, documentos, datos de pasajeros, requerimientos especiales, pesos estimados de equipaje y cualquier otra informacion necesaria para la planeacion operativa del vuelo. La omision o error en dichos datos podra generar retrasos, costos adicionales o imposibilidad de prestar el servicio.',
            ],
        ],
        [
            'title' => '8. Seguridad operacional y fuerza mayor',
            'body' => [
                'El Prestador del Servicio y el operador podran modificar, posponer o cancelar la operacion cuando existan condiciones meteorologicas adversas, restricciones de autoridad, contingencias de seguridad, fallas tecnicas imprevistas, cierres aeroportuarios o cualquier evento de fuerza mayor que comprometa la seguridad o viabilidad del vuelo.',
            ],
        ],
        [
            'title' => '9. Proteccion de datos y confidencialidad',
            'body' => [
                'La informacion compartida por el Cliente sera tratada con caracter confidencial y utilizada exclusivamente para fines comerciales, operativos, regulatorios y de cumplimiento vinculados al servicio contratado.',
            ],
        ],
        [
            'title' => '10. Validez de firma electronica',
            'body' => [
                'Las partes reconocen la validez juridica de las firmas autografas y/o electronicas incorporadas a este documento, asi como de los registros de generacion, folio unico y huella digital documental asociados al presente contrato.',
            ],
        ],
    ];
@endphp
<body>
    <header class="cover-head">
        <table width="100%">
            <tr>
                <td>
                    @if(is_file($logoPath))
                        <img class="contract-logo" src="{{ $logoPath }}" alt="Sky Group">
                        <span class="cover-brand">SKY GROUP LLC</span>
                    @else
                        <strong style="color:#101D2C;font-size:13pt;">SKY GROUP LLC</strong>
                    @endif
                </td>
                <td class="cover-meta">
                    <strong>DOCUMENTO CONTRACTUAL CONFIDENCIAL</strong><br>
                    Folio {{ $reservationDisplay }}<br>
                    Emisión {{ $issueDate }}
                </td>
            </tr>
        </table>
    </header>

    <div class="document-kicker">Aviación ejecutiva privada · Contrato de servicio</div>
    <h1>Contrato de prestación de servicios de aviación ejecutiva</h1>
    <p class="cover-subtitle">Acuerdo comercial y operativo entre {{ $operatorDisplay }} y {{ $clientDisplay }}.</p>
    <p class="legal-intro">El presente instrumento documenta la coordinacion del servicio contratado entre <strong>RED AVIATION COMPANY S.A. DE C.V.</strong> y <strong>{{ $clientDisplay }}</strong>, para la operacion programada con salida <strong>{{ $reservationDateTime }}</strong>.</p>
    <div class="gold-rule"></div>

    <section class="route-card">
        <div class="route-card__eyebrow">Itinerario contratado · {{ $flightType }}</div>
        @if(count($segments) > 4)
            <table class="route-leg-grid">
                @foreach(array_chunk($segments, 2) as $legPair)
                    <tr>
                        @foreach($legPair as $segment)
                            @php($legOrigin = $routeNode($segment['origin'] ?? ''))
                            @php($legDestination = $routeNode($segment['destination'] ?? ''))
                            <td>
                                <div class="route-leg-label">Tramo {{ $segment['order'] ?? $loop->parent->iteration }}</div>
                                <table class="route-leg-points"><tr>
                                    <td><span class="route-leg-code">{{ $legOrigin['code'] ?: 'Por confirmar' }}</span>@if($legOrigin['city'] !== '')<span class="route-leg-city">{{ $legOrigin['city'] }}</span>@endif</td>
                                    <td class="route-leg-arrow-cell">→</td>
                                    <td><span class="route-leg-code">{{ $legDestination['code'] ?: 'Por confirmar' }}</span>@if($legDestination['city'] !== '')<span class="route-leg-city">{{ $legDestination['city'] }}</span>@endif</td>
                                </tr></table>
                            </td>
                        @endforeach
                        @if(count($legPair) === 1)<td></td>@endif
                    </tr>
                @endforeach
            </table>
        @else
            <div class="route-flow">
                @forelse($routeNodes as $index => $node)
                    <span class="route-stop">
                        <span class="route-node">
                            <span class="route-node__code">{{ $node['code'] ?: 'Por confirmar' }}</span>
                            @if($node['city'] !== '')<span class="route-node__city">{{ $node['city'] }}</span>@endif
                        </span>
                        @if($index < count($routeNodes) - 1)<span class="route-arrow">→</span>@endif
                    </span>
                @empty
                    <span class="route-node"><span class="route-node__code">Ruta por confirmar</span></span>
                @endforelse
            </div>
        @endif
        <table class="route-facts">
            <tr>
                <td><span class="fact-label">Tramos contratados</span><span class="fact-value">{{ count($segments) }}</span></td>
                <td><span class="fact-label">Primera salida</span><span class="fact-value">{{ $reservationDateTime }}</span></td>
                <td><span class="fact-label">Último tramo</span><span class="fact-value">{{ $lastSegment['destination'] ?? 'Por confirmar' }}</span></td>
                <td><span class="fact-label">Fecha de regreso</span><span class="fact-value">{{ $returnDate ?: 'No aplica' }}</span></td>
            </tr>
        </table>
    </section>

    <table class="commercial-grid">
        <tr>
            <td><div class="info-card"><span class="info-card__label">Cliente</span><span class="info-card__value">{{ $clientDisplay }}</span><span class="info-card__hint">{{ $customerRepresentative }}</span></div></td>
            <td><div class="info-card"><span class="info-card__label">Operador</span><span class="info-card__value">{{ $operatorDisplay }}</span></div></td>
            <td><div class="info-card"><span class="info-card__label">Aeronave</span><span class="info-card__value">{{ $aircraft }}</span><span class="info-card__hint">{{ $aircraftCategory }}</span></div></td>
            <td><div class="info-card"><span class="info-card__label">Pasajeros</span><span class="info-card__value">{{ $passengers }}</span><span class="info-card__hint">{{ $serviceTier }}</span></div></td>
        </tr>
    </table>

    <div class="annex-banner">
        <strong>ANEXO A — DATOS COMERCIALES DE LA RESERVA</strong>
        <span>Folio {{ $reservationDisplay }} · Fecha de emisión {{ $issueDate }}</span>
    </div>

    <table class="detail-grid">
        <tr>
            <td><span class="detail-label">Prestador del servicio</span><span class="detail-value">RED AVIATION COMPANY S.A. DE C.V.</span></td>
            <td><span class="detail-label">Cliente</span><span class="detail-value">{{ $clientDisplay }}</span></td>
            <td><span class="detail-label">Representante del cliente</span><span class="detail-value">{{ $customerRepresentative }}</span></td>
        </tr>
        <tr>
            <td><span class="detail-label">Tipo de vuelo</span><span class="detail-value">{{ $flightType }}</span></td>
            <td><span class="detail-label">Aeronave contratada</span><span class="detail-value">{{ $aircraft }} · {{ $aircraftCategory }}</span></td>
            <td><span class="detail-label">Servicio y pasajeros</span><span class="detail-value">{{ $serviceTier }} · {{ $passengers }}</span></td>
        </tr>
        <tr>
            <td><span class="detail-label">Folio de reservación</span><span class="detail-value">{{ $reservationCode }}</span></td>
            <td><span class="detail-label">Moneda</span><span class="detail-value">{{ $currency }}</span></td>
            <td><span class="detail-label">Salida del servicio</span><span class="detail-value">{{ $reservationDateTime }}</span></td>
        </tr>
    </table>

    <p class="legal-intro">El presente contrato se celebra con fecha {{ $issueDate }} entre <strong>RED AVIATION COMPANY S.A. DE C.V.</strong>, en adelante el Prestador del Servicio, y <strong>{{ $clientDisplay }}</strong>, en adelante el Cliente, conforme a los terminos y condiciones comerciales y operativas aqui descritas. La informacion contenida en este documento forma parte integral del expediente contractual y de la reserva identificada con el folio <strong>{{ $reservationCode }}</strong>.</p>

    <section class="section" @if(count($segments) <= 8) style="page-break-inside: avoid;" @endif>
        <h2 class="section-heading">Itinerario contratado <small>Segmentos persistidos de la reservación</small></h2>
        <table class="itinerary-table">
            <thead>
                <tr>
                    <th class="leg-number">Tramo</th>
                    <th class="airport-column">Aeropuerto de origen</th>
                    <th class="airport-column">Aeropuerto de destino</th>
                    <th class="date-column">Fecha de salida</th>
                    <th class="time-column">Hora local de salida</th>
                    @if($hasArrivalData)
                        <th class="date-column">Fecha de llegada</th>
                        <th class="time-column">Hora local de llegada</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($segments as $segment)
                    @php($origin = $routeNode($segment['origin'] ?? ''))
                    @php($destination = $routeNode($segment['destination'] ?? ''))
                    <tr>
                        <td class="leg-number">{{ $segment['order'] ?? $loop->iteration }}</td>
                        <td><span class="airport-code">{{ $origin['code'] ?: 'Por confirmar' }}</span>@if($origin['city'] !== '')<span class="airport-city">{{ $origin['city'] }}</span>@endif</td>
                        <td><span class="airport-code">{{ $destination['code'] ?: 'Por confirmar' }}</span>@if($destination['city'] !== '')<span class="airport-city">{{ $destination['city'] }}</span>@endif</td>
                        <td>{{ filled($segment['departure_date'] ?? null) ? $segment['departure_date'] : '—' }}</td>
                        <td>{{ trim(($segment['departure_time'] ?? '').' '.($segment['departure_timezone'] ?? '')) ?: '—' }}</td>
                        @if($hasArrivalData)
                            <td>{{ filled($segment['arrival_date'] ?? null) ? $segment['arrival_date'] : '—' }}</td>
                            <td>{{ trim(($segment['arrival_time'] ?? '').' '.($segment['arrival_timezone'] ?? '')) ?: '—' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td class="no-legs" colspan="{{ $hasArrivalData ? 7 : 5 }}">No hay tramos de vuelo contratados persistidos para esta reservación.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="section">
        <h2 class="section-heading">Condiciones comerciales y desglose económico</h2>
        <div class="economic-wrap">
            <h3 class="economic-title">Compromiso económico de la reservación</h3>
            <table class="economic-table">
                @foreach($pricingRows as $row)
                    @php($isTotal = str_contains(strtolower((string) ($row['label'] ?? '')), 'total'))
                    <tr class="{{ $isTotal ? 'economic-total' : '' }}">
                        <td class="economic-label">{{ $row['label'] ?? 'Concepto' }}</td>
                        <td class="economic-value">{{ '$'.number_format((float) ($row['amount'] ?? 0), 2, '.', ',').' '.$currency }}</td>
                    </tr>
                @endforeach
                <tr><td class="economic-label">Depósito o anticipo requerido</td><td class="economic-value">{{ $depositText }}</td></tr>
                <tr><td class="economic-label">Saldo pendiente</td><td class="economic-value">{{ $balanceText }}</td></tr>
            </table>
        </div>
        <table class="two-column">
            <tr>
                <td><div class="scope-card"><h3>Servicios incluidos</h3><ul>@foreach($includesItems as $item)<li>{{ $item }}</li>@endforeach</ul></div></td>
                <td><div class="scope-card scope-card--excluded"><h3>Servicios no incluidos</h3><ul>@foreach($excludesItems as $item)<li>{{ $item }}</li>@endforeach</ul></div></td>
            </tr>
        </table>
    </section>

    <section class="section">
        <h2 class="section-heading">Términos y condiciones</h2>
        <p class="legal-intro terms-intro">Las siguientes cláusulas forman parte integral del contrato de la reservación {{ $reservationCode }}.</p>
        @foreach($clauses as $clause)
            <article class="legal-section">
                <h3 class="legal-title">{{ $clause['title'] }}</h3>
                @foreach($clause['body'] as $paragraph)<p>{{ $paragraph }}</p>@endforeach
            </article>
        @endforeach
        @if(!empty($conditions))
            <article class="legal-section">
                <h3 class="legal-title">11. Notas operativas complementarias</h3>
                @foreach($conditions as $condition)<p>{{ $condition }}</p>@endforeach
            </article>
        @endif
    </section>

    <section class="section account-section">
        <h2 class="section-heading">Cuentas recaudadoras autorizadas</h2>
        <p class="section-intro">Utilice únicamente los datos bancarios registrados para esta contratación.</p>
        <table class="account-grid">
            @foreach(array_chunk($bankAccounts, 2) as $accountPair)
                <tr>
                    @foreach($accountPair as $account)
                        <td>
                            <div class="account-card">
                                <h3>{{ $account['bank'] ?? 'Institución bancaria' }}</h3>
                                <table class="bank-table">
                                    @foreach([
                                        'Beneficiario' => $account['beneficiary'] ?? null,
                                        'Institución' => $account['bank'] ?? null,
                                        'Número de cuenta' => $account['account'] ?? null,
                                        'CLABE' => $account['clabe'] ?? null,
                                        'SWIFT' => $account['swift'] ?? null,
                                        'Moneda' => $account['currency'] ?? null,
                                        'Referencia' => $account['reference'] ?? null,
                                        'Instrucciones' => $account['instructions'] ?? null,
                                        'RFC' => $account['rfc'] ?? null,
                                    ] as $label => $value)
                                        @if(filled($value))
                                            <tr><td class="bank-label">{{ $label }}</td><td class="bank-value {{ in_array($label, ['Número de cuenta', 'CLABE', 'SWIFT'], true) ? 'bank-value--numeric' : '' }}">{{ $value }}</td></tr>
                                        @endif
                                    @endforeach
                                </table>
                            </div>
                        </td>
                    @endforeach
                    @if(count($accountPair) === 1)<td></td>@endif
                </tr>
            @endforeach
        </table>
    </section>

    <section class="section">
        <h2 class="section-heading">Seguridad documental · SKY GROUP LLC</h2>
        <div class="security-box">
            <div><strong>Número de contrato:</strong> {{ $contractCode }}</div>
            <div><strong>Código de validación:</strong> {{ $validationCode }}</div>
            <div class="security-hash"><strong>Huella SHA-256:</strong> {{ $documentHash }}</div>
        </div>
    </section>

    <section class="signature-section">
        <h2 class="section-heading">Aceptación y firmas</h2>
        <table class="signature-grid">
            <tr>
                <td>
                    <div class="signature-card">
                        <h3>Prestador del servicio</h3>
                        <div class="signature-legal-name">RED AVIATION COMPANY S.A. DE C.V.</div>
                        <div class="signature-space">
                            @if(is_file($providerSignaturePath))<img class="signature-image" src="{{ $providerSignaturePath }}" alt="Firma del prestador">@endif
                        </div>
                        <div class="signature-caption">Representante autorizado · Fecha: __________________</div>
                    </div>
                </td>
                <td>
                    <div class="signature-card">
                        <h3>Cliente</h3>
                        <div class="signature-legal-name">{{ $clientDisplay }} · {{ $customerRepresentative }}</div>
                        <div class="signature-space"><span class="signature-anchor">/sig_cliente/</span></div>
                        <div class="signature-caption">Firma electrónica del cliente · Fecha: __________________</div>
                    </div>
                </td>
            </tr>
        </table>
        <p class="confidentiality">Documento confidencial de SKY GROUP LLC · {{ $contractCode }} · sales@redskyg.com · https://redskyg.com/mx · +52 558 618 6576 · +52 722 112 6671 · +1 305 464 6394</p>
    </section>
</body>
</html>
