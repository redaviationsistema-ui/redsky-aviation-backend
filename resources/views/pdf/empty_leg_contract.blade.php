<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ data_get($snapshot, 'document.contract_code', 'Contrato Empty Legs') }}</title>
    <style>
        @page { margin: 22px 26px 38px; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: DejaVu Sans, sans-serif; color: #20242f; font-size: 9px; line-height: 1.42; }
        .page { border: 1px solid #e5dfd4; background: #fffdf8; padding: 15px 17px 20px; }
        .header { width: 100%; border-bottom: 2px solid #b3914c; padding-bottom: 10px; margin-bottom: 12px; }
        .brand { color: #1d2430; font-size: 16px; font-weight: 700; }
        .brand-sub { color: #8f816a; font-size: 7px; letter-spacing: .08em; text-transform: uppercase; }
        .contract-meta { text-align: right; color: #6d6860; font-size: 7px; }
        h1 { color: #1d2430; font-size: 18px; line-height: 1.2; margin: 5px 0; }
        h2 { color: #1d2430; font-size: 9px; text-transform: uppercase; letter-spacing: .07em; margin: 14px 0 6px; border-bottom: 1px solid #e5dfd4; padding-bottom: 4px; }
        .gold { color: #8b6a2f; }
        .route { background: #1d2430; color: #fffdf8; padding: 11px 12px; margin: 10px 0; }
        .route-title { font-size: 13px; font-weight: 700; }
        .small { font-size: 7px; color: #766f64; }
        .route .small { color: #e5dfd4; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; text-transform: uppercase; letter-spacing: .05em; font-size: 6px; color: #8f816a; background: #f7f3eb; }
        th, td { border: 1px solid #e5dfd4; padding: 5px 6px; vertical-align: top; }
        .grid td { width: 50%; }
        .label { color: #8f816a; font-size: 6px; font-weight: 700; text-transform: uppercase; }
        .value { color: #20242f; font-size: 9px; font-weight: 700; margin-top: 2px; }
        .legal p { white-space: pre-wrap; text-align: justify; margin: 4px 0 8px; font-size: 8px; }
        .signatures { margin-top: 28px; }
        .signatures td { width: 50%; height: 90px; vertical-align: bottom; }
        .signature-rule { border-top: 1px solid #6d6860; padding-top: 5px; margin-top: 38px; }
        .signature-anchor { color: #ffffff; font-size: 1px; }
        .footer { position: fixed; bottom: -24px; left: 0; right: 0; border-top: 1px solid #e5dfd4; padding-top: 5px; color: #7d786f; font-size: 6px; text-align: center; }
        .watermark { position: fixed; top: 43%; left: 6%; width: 88%; text-align: center; color: #a33; opacity: .13; font-size: 35px; font-weight: 700; transform: rotate(-24deg); }
        .notice { border: 1px solid #b3914c; padding: 8px; margin: 9px 0; background: #f7f3eb; color: #5a4a2b; font-weight: 700; text-align: center; }
        .numeric { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    @if($demo)<div class="watermark">DOCUMENTO DE DEMOSTRACIÓN · SIN VALIDEZ COMERCIAL</div>@endif
    <div class="page">
        <table class="header"><tr>
            <td><div class="brand">{{ data_get($snapshot, 'company.legal_name', 'Identidad corporativa pendiente') }}</div><div class="brand-sub">Empty Legs</div></td>
            <td class="contract-meta">Folio: {{ data_get($snapshot, 'document.contract_code', 'Pendiente') }}<br>Reserva: {{ data_get($snapshot, 'booking.folio', 'Pendiente') }}<br>Plantilla: {{ data_get($snapshot, 'document.template_version', 'Pendiente') }} · Documento v{{ $documentVersion }}<br>Generado: {{ data_get($snapshot, 'document.generated_at', 'Pendiente') }}</td>
        </tr></table>
        @if($demo)<div class="notice">DOCUMENTO DE DEMOSTRACIÓN · RESERVA SINTÉTICA · SIN VALIDEZ COMERCIAL</div>@endif
        <h1>Servicio de vuelo Empty Legs por asiento</h1>
        <div class="small">Este documento refleja los datos del snapshot autorizado de la reservación.</div>

        <div class="route">
            <div class="route-title">{{ data_get($snapshot, 'route.origin.city', 'Origen pendiente') }} (IATA {{ data_get($snapshot, 'route.origin.iata', '—') }} · ICAO {{ data_get($snapshot, 'route.origin.icao', '—') }}) → {{ data_get($snapshot, 'route.destination.city', 'Destino pendiente') }} (IATA {{ data_get($snapshot, 'route.destination.iata', '—') }} · ICAO {{ data_get($snapshot, 'route.destination.icao', '—') }})</div>
            <div class="small">Salida: {{ data_get($snapshot, 'route.departure.local', 'Pendiente') }} · {{ data_get($snapshot, 'route.departure.timezone', 'Zona horaria pendiente') }} | Llegada: {{ data_get($snapshot, 'route.arrival.local', 'Pendiente') }} · {{ data_get($snapshot, 'route.arrival.timezone', 'Zona horaria pendiente') }}</div>
        </div>
        <div class="small">Duración registrada: {{ data_get($snapshot, 'route.duration_minutes', 'Pendiente') }} min</div>

        <h2>Partes y reservación</h2>
        <table class="grid"><tr>
            <td><div class="label">Prestador del servicio</div><div class="value">{{ data_get($snapshot, 'company.legal_name', 'Identidad pendiente') }}</div><div>{{ data_get($snapshot, 'company.identification', 'Identificación pendiente') }}</div><div>{{ data_get($snapshot, 'company.contact', 'Contacto pendiente') }}</div></td>
            <td><div class="label">Cliente / firmante</div><div class="value">{{ data_get($snapshot, 'client.name', 'Cliente pendiente') }}</div><div>{{ data_get($snapshot, 'client.email', 'Correo pendiente') }}</div><div>{{ data_get($snapshot, 'client.phone', 'Teléfono pendiente') }}</div></td>
        </tr></table>

        <h2>Servicio y pasajeros</h2>
        <table><thead><tr><th>Tipo de servicio</th><th>Vuelo</th><th>Aeronave</th><th>Lugares</th></tr></thead><tbody><tr>
            <td>Empty Legs por asiento</td><td>{{ data_get($snapshot, 'booking.folio', 'Pendiente') }}</td>
            <td>{{ data_get($snapshot, 'aircraft.model', 'Aeronave pendiente') }} · {{ data_get($snapshot, 'aircraft.registration', 'Matrícula no registrada') }} · {{ data_get($snapshot, 'provider.name', 'Operador pendiente') }}</td>
            <td>{{ data_get($snapshot, 'booking.quantity', 0) }}</td>
        </tr></tbody></table>
        <table style="margin-top:6px"><thead><tr><th>#</th><th>Pasajero registrado</th></tr></thead><tbody>
            @forelse(data_get($snapshot, 'passengers', []) as $passenger)
                <tr><td>{{ $passenger['position'] ?? $loop->iteration }}</td><td>{{ $passenger['name'] ?? 'Pendiente' }}</td></tr>
            @empty <tr><td colspan="2">No hay pasajeros en el snapshot.</td></tr> @endforelse
        </tbody></table>

        <h2>Resumen económico confirmado</h2>
        <table><thead><tr><th>Concepto</th><th class="numeric">Importe</th><th>Estado</th></tr></thead><tbody>
            <tr><td>Precio por asiento</td><td class="numeric">{{ data_get($snapshot, 'economics.unit_price_display', '—') }}</td><td>Snapshot de reserva</td></tr>
            <tr><td>Lugares contratados</td><td class="numeric">{{ data_get($snapshot, 'booking.quantity', 0) }}</td><td>Snapshot de reserva</td></tr>
            <tr><td><strong>Total contractual</strong></td><td class="numeric gold"><strong>{{ data_get($snapshot, 'economics.total_display', '—') }}</strong></td><td>{{ data_get($snapshot, 'economics.financial_status', 'Pendiente') }}</td></tr>
            <tr><td>Anticipo requerido</td><td class="numeric">{{ data_get($snapshot, 'economics.deposit_display', '—') }}</td><td>Definido por Laravel</td></tr>
            <tr><td>Anticipo configurado</td><td class="numeric">{{ data_get($snapshot, 'economics.deposit_percent', '—') }}%</td><td>Snapshot de reservación</td></tr>
            <tr><td>Pagos confirmados</td><td class="numeric">{{ data_get($snapshot, 'economics.paid_display', '—') }}</td><td>Eventos de pago confirmados</td></tr>
            <tr><td>Porcentaje pagado</td><td class="numeric">{{ data_get($snapshot, 'economics.paid_percent', '—') }}%</td><td>Estado financiero persistido</td></tr>
            <tr><td>Saldo pendiente</td><td class="numeric">{{ data_get($snapshot, 'economics.balance_display', '—') }}</td><td>{{ data_get($snapshot, 'economics.balance_status', 'Pendiente') }}</td></tr>
            <tr><td>Porcentaje pendiente</td><td class="numeric">{{ data_get($snapshot, 'economics.remaining_percent', '—') }}%</td><td>Estado financiero persistido</td></tr>
            <tr><td>Vence liquidación</td><td>{{ data_get($snapshot, 'economics.balance_due_at', 'No configurada') }}</td><td>{{ data_get($snapshot, 'economics.financial_status', 'Estado no disponible') }}</td></tr>
        </tbody></table>

        <h2>Condiciones aplicables · versión {{ data_get($snapshot, 'document.template_version', 'Pendiente') }}</h2>
        <div class="legal">
            @forelse(data_get($snapshot, 'legal_sections', []) as $section)
                <div><strong>{{ $section['title'] ?? 'Sección' }}</strong><p>{{ $section['body'] ?? '' }}</p></div>
            @empty <div class="notice">No se han incorporado condiciones aprobadas. No es contrato válido para firma.</div> @endforelse
        </div>

        <h2>Cancelación y devolución</h2>
        @if(data_get($snapshot, 'cancellation.policy_status') === 'active')
            <p>Política aprobada {{ data_get($snapshot, 'cancellation.refund_policy_version') }} · devolución autorizable: {{ data_get($snapshot, 'cancellation.refund_percent') }}% · supuesto: {{ data_get($snapshot, 'cancellation.refund_policy_trigger') }}. Toda devolución requiere la autorización financiera aplicable.</p>
        @else
            <p>No hay una política de devolución activa aprobada registrada para este supuesto.</p>
        @endif

        <h2>Firmas · orden {{ implode(' → ', (array) data_get($snapshot, 'signature.required_roles', [])) }}</h2>
        <table class="signatures"><tr>
            <td><div class="signature-rule">Cliente / firmante autorizado<br>{{ data_get($snapshot, 'client.name', 'Pendiente') }}<br><span class="signature-anchor">{{ data_get($snapshot, 'document.signature_anchor', '/sig_empty_leg_client/') }}</span></div></td>
            <td><div class="signature-rule">Representante autorizado del prestador<br>{{ data_get($snapshot, 'company.signer_name', 'Representante pendiente de designar') }}</div></td>
        </tr></table>
    </div>
    <div class="footer">{{ data_get($snapshot, 'company.contact', '') }} · Folio {{ data_get($snapshot, 'document.contract_code', '') }} · Entorno {{ strtoupper(data_get($snapshot, 'document.environment', 'no configurado')) }} · Documento generado desde snapshot contractual</div>
</body>
</html>
