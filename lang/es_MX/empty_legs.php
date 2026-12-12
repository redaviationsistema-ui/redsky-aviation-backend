<?php

return [
    'notifications' => [
        'generic' => ['title' => 'Actualización de Empty Legs', 'message' => 'Hay una actualización de tu operación Empty Legs. Abre la aplicación para revisarla.'],
        'publication_published' => ['title' => 'Empty Leg publicado', 'message' => 'Tu Empty Leg ya está publicado.'],
        'publication_paused' => ['title' => 'Empty Leg pausado', 'message' => 'La publicación de tu Empty Leg está pausada.'],
        'publication_resumed' => ['title' => 'Empty Leg reanudado', 'message' => 'La publicación de tu Empty Leg está activa nuevamente.'],
        'publication_cancelled' => ['title' => 'Empty Leg cancelado', 'message' => 'La publicación fue cancelada. Revisa las reservaciones afectadas.'],
        'booking_held' => ['title' => 'Apartado Empty Leg creado', 'message' => 'Se creó un apartado temporal. Abre la aplicación para revisar su estado.'],
        'booking_expiry_reminder' => ['title' => 'El apartado vencerá pronto', 'message' => 'Tu apartado temporal Empty Leg se acerca a su hora de vencimiento.'],
        'booking_expired' => ['title' => 'Apartado Empty Leg vencido', 'message' => 'Tu apartado temporal venció. Consulta la disponibilidad actual en la aplicación.'],
        'booking_cancelled' => ['title' => 'Apartado Empty Leg cancelado', 'message' => 'Tu apartado temporal Empty Leg fue cancelado.'],
        'booking_passengers_updated' => ['title' => 'Datos de pasajeros actualizados', 'message' => 'Se actualizaron los datos de pasajeros de tu reservación Empty Leg.'],
        'payment_verified' => ['title' => 'Pago verificado', 'message' => 'Se verificó un pago de tu reservación Empty Leg.'],
        'booking_confirmed' => ['title' => 'Reservación Empty Leg confirmada', 'message' => 'Tu reservación Empty Leg está confirmada.'],
        'booking_balance_reminder' => ['title' => 'Recordatorio de saldo', 'message' => 'Hay un saldo pendiente en tu reservación confirmada. Consulta la fecha límite en la aplicación.'],
        'booking_balance_settled' => ['title' => 'Saldo liquidado', 'message' => 'Se verificó el pago del saldo de tu reservación Empty Leg.'],
        'refund_requested' => ['title' => 'Devolución solicitada', 'message' => 'Se está procesando una solicitud de devolución de una reservación Empty Leg.'],
        'refund_completed' => ['title' => 'Devolución completada', 'message' => 'Se verificó una devolución de tu reservación Empty Leg.'],
        'refund_review_required' => ['title' => 'Devolución requiere revisión', 'message' => 'Una devolución Empty Leg requiere revisión financiera.'],
        'financial_exception' => ['title' => 'Revisión financiera requerida', 'message' => 'Una operación financiera Empty Leg requiere revisión administrativa.'],
        'reschedule_proposed' => ['title' => 'Cambio de horario propuesto', 'message' => 'Se propuso un cambio de horario para una reservación Empty Leg. Revisa la propuesta en la aplicación.'],
        'reschedule_accepted' => ['title' => 'Propuesta de horario aceptada', 'message' => 'Se aceptó una propuesta. La operación sigue sujeta a autorización final.'],
        'reschedule_rejected' => ['title' => 'Propuesta de horario rechazada', 'message' => 'Se rechazó la propuesta. Los datos actuales de la operación no cambiaron.'],
        'flight_reminder' => ['title' => 'Próximo vuelo Empty Leg', 'message' => 'Se acerca la salida de tu Empty Leg confirmado. Revisa el itinerario en la aplicación.'],
        'flight_completed' => ['title' => 'Operación Empty Leg completada', 'message' => 'Un operador autorizado marcó la operación Empty Leg como completada.'],
    ],
];
