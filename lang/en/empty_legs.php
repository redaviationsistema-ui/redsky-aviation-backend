<?php

return [
    'notifications' => [
        'generic' => ['title' => 'Empty Legs update', 'message' => 'There is an update about your Empty Legs operation. Open the app to review it.'],
        'publication_published' => ['title' => 'Empty Leg published', 'message' => 'Your Empty Leg is now published.'],
        'publication_paused' => ['title' => 'Empty Leg paused', 'message' => 'Your Empty Leg publication was paused.'],
        'publication_resumed' => ['title' => 'Empty Leg resumed', 'message' => 'Your Empty Leg publication is active again.'],
        'publication_cancelled' => ['title' => 'Empty Leg cancelled', 'message' => 'The Empty Leg publication was cancelled. Review the affected bookings.'],
        'booking_held' => ['title' => 'Empty Leg hold created', 'message' => 'A client created a temporary hold. Open the app to review its status.'],
        'booking_expiry_reminder' => ['title' => 'Hold ending soon', 'message' => 'Your temporary Empty Leg hold is approaching its expiry time.'],
        'booking_expired' => ['title' => 'Empty Leg hold expired', 'message' => 'Your temporary hold expired. Check the app for current availability.'],
        'booking_cancelled' => ['title' => 'Empty Leg hold cancelled', 'message' => 'Your temporary Empty Leg hold was cancelled.'],
        'booking_passengers_updated' => ['title' => 'Passenger details updated', 'message' => 'Passenger details for your Empty Leg booking were updated.'],
        'payment_verified' => ['title' => 'Payment verified', 'message' => 'A payment for your Empty Leg booking was verified.'],
        'booking_confirmed' => ['title' => 'Empty Leg booking confirmed', 'message' => 'Your Empty Leg booking is confirmed.'],
        'booking_balance_reminder' => ['title' => 'Balance due reminder', 'message' => 'A balance is due for your confirmed Empty Leg booking. Review the due date in the app.'],
        'booking_balance_settled' => ['title' => 'Balance settled', 'message' => 'The balance for your Empty Leg booking has been verified as paid.'],
        'refund_requested' => ['title' => 'Refund requested', 'message' => 'A refund request for an Empty Leg booking is being processed.'],
        'refund_completed' => ['title' => 'Refund completed', 'message' => 'A refund for your Empty Leg booking has been verified.'],
        'refund_review_required' => ['title' => 'Refund needs review', 'message' => 'A refund for an Empty Leg booking needs financial review.'],
        'financial_exception' => ['title' => 'Financial review required', 'message' => 'An Empty Leg financial operation needs administrative review.'],
        'reschedule_proposed' => ['title' => 'Schedule change proposed', 'message' => 'A schedule change was proposed for an Empty Leg booking. Review the proposal in the app.'],
        'reschedule_accepted' => ['title' => 'Schedule proposal accepted', 'message' => 'A schedule proposal was accepted. The operation remains subject to final authorization.'],
        'reschedule_rejected' => ['title' => 'Schedule proposal declined', 'message' => 'A schedule proposal was declined. The current operation details remain unchanged.'],
        'flight_reminder' => ['title' => 'Upcoming Empty Leg', 'message' => 'Your confirmed Empty Leg departure is approaching. Review the itinerary in the app.'],
        'flight_completed' => ['title' => 'Empty Leg operation completed', 'message' => 'The Empty Leg operation was marked complete by an authorized operator.'],
    ],
];
