<?php

namespace App\Enumeraciones;

enum EmptyLegDomainEventType: string
{
    case PublicationPublished = 'empty_legs.publication.published';
    case PublicationPaused = 'empty_legs.publication.paused';
    case PublicationResumed = 'empty_legs.publication.resumed';
    case PublicationCancelled = 'empty_legs.publication.cancelled';
    case BookingHeld = 'empty_legs.booking.held';
    case HoldReminder = 'empty_legs.booking.expiry_reminder';
    case BookingExpired = 'empty_legs.booking.expired';
    case BookingCancelled = 'empty_legs.booking.cancelled';
    case PassengersUpdated = 'empty_legs.booking.passengers_updated';
    case PaymentVerified = 'empty_legs.payment.verified';
    case BookingConfirmed = 'empty_legs.booking.confirmed';
    case BalanceReminder = 'empty_legs.booking.balance_reminder';
    case BalanceSettled = 'empty_legs.booking.balance_settled';
    case RefundRequested = 'empty_legs.refund.requested';
    case RefundCompleted = 'empty_legs.refund.completed';
    case RefundReviewRequired = 'empty_legs.refund.review_required';
    case FinancialException = 'empty_legs.financial.exception';
    case RescheduleProposed = 'empty_legs.reschedule.proposed';
    case RescheduleAccepted = 'empty_legs.reschedule.accepted';
    case RescheduleRejected = 'empty_legs.reschedule.rejected';
    case FlightReminder = 'empty_legs.flight.reminder';
    case FlightCompleted = 'empty_legs.flight.completed';
}
