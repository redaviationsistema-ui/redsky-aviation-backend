<?php

namespace App\Enumeraciones;

enum EstadoSolicitudVuelo: string
{
    case Pending = 'pending';
    case Matched = 'matched';
    case Cotizaciond = 'quoted';
    case Reserved = 'reserved';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Draft = 'draft';
    case Borrador = 'borrador';
    case PackageSelected = 'package_selected';
    case PaqueteElegido = 'paquete elegido';
    case ProviderPending = 'provider_pending';
    case ProveedorPorConfirmar = 'proveedor por confirmar';
    case ProviderAccepted = 'provider_accepted';
    case ProveedorAceptado = 'proveedor aceptado';
    case ContractPending = 'contract_pending';
    case ContratoPendiente = 'contrato pendiente';
    case ContractSigned = 'contract_signed';
    case ContratoFirmado = 'contrato firmado';
    case PaymentPending = 'payment_pending';
    case PagoPendiente = 'pago pendiente';
    case PaymentConfirmed = 'payment_confirmed';
    case PagoConfirmado = 'pago confirmado';
    case FlightConfirmed = 'flight_confirmed';
    case VueloConfirmado = 'vuelo confirmado';
    case TrackingLive = 'tracking_live';
    case TrackingEnVivo = 'tracking en vivo';
    case Completed = 'completed';
    case Finalizada = 'finalizada';
    case Rejected = 'rejected';
    case Rechazada = 'rechazada';
    case PaymentReviewRequired = 'payment_review_required';
}
