<?php

return [
    'notifications' => [
        'generic' => ['title' => 'Actualización del vuelo', 'message' => 'Hay una actualización de tu operación. Abre la aplicación para revisarla.'],
        'publication_published' => ['title' => 'Vuelo publicado', 'message' => 'Tu vuelo Empty Leg ya está disponible para consulta.'],
        'publication_paused' => ['title' => 'Vuelo pausado', 'message' => 'La publicación de tu vuelo está pausada.'],
        'publication_resumed' => ['title' => 'Vuelo reactivado', 'message' => 'La publicación de tu vuelo está activa nuevamente.'],
        'publication_cancelled' => ['title' => 'Vuelo cancelado', 'message' => 'La publicación fue cancelada. Revisa las reservaciones afectadas.'],
        'booking_held' => ['title' => 'Nuevo apartado', 'message' => 'Un cliente apartó lugares temporalmente en tu vuelo.'],
        'booking_expiry_reminder' => ['title' => 'Apartado próximo a vencer', 'message' => 'El plazo para completar este apartado está por terminar.'],
        'booking_expired' => ['title' => 'Apartado vencido', 'message' => 'El plazo del apartado terminó. Consulta la disponibilidad actual.'],
        'booking_cancelled' => ['title' => 'Reservación cancelada', 'message' => 'El apartado de este vuelo fue cancelado.'],
        'booking_passengers_updated' => ['title' => 'Datos de pasajeros actualizados', 'message' => 'Se actualizaron los datos de pasajeros de tu reservación Empty Leg.'],
        'payment_verified' => ['title' => 'Pago verificado', 'message' => 'Se verificó un pago de tu reservación Empty Leg.'],
        'booking_confirmed' => ['title' => 'Reservación confirmada', 'message' => 'Tu reservación está confirmada.'],
        'booking_balance_reminder' => ['title' => 'Recordatorio de saldo pendiente', 'message' => 'Hay un saldo pendiente en tu reservación. Consulta su fecha límite.'],
        'booking_balance_settled' => ['title' => 'Saldo liquidado', 'message' => 'Se verificó el pago del saldo de tu reservación Empty Leg.'],
        'refund_requested' => ['title' => 'Reembolso solicitado', 'message' => 'Se está procesando una solicitud de reembolso.'],
        'refund_completed' => ['title' => 'Reembolso completado', 'message' => 'Se verificó el reembolso de tu reservación.'],
        'refund_review_required' => ['title' => 'Reembolso pendiente de revisión', 'message' => 'Un reembolso requiere revisión antes de continuar.'],
        'financial_exception' => ['title' => 'Incidencia financiera', 'message' => 'Este movimiento requiere una revisión financiera.'],
        'reschedule_proposed' => ['title' => 'Cambio de horario propuesto', 'message' => 'Se propuso un cambio de horario para una reservación Empty Leg. Revisa la propuesta en la aplicación.'],
        'reschedule_accepted' => ['title' => 'Cambio de horario aceptado', 'message' => 'Se aceptó la propuesta. El cambio requiere la autorización operativa correspondiente.'],
        'reschedule_rejected' => ['title' => 'Cambio de horario rechazado', 'message' => 'La propuesta fue rechazada. El horario actual no cambió.'],
        'flight_reminder' => ['title' => 'Recordatorio de vuelo', 'message' => 'Se acerca la salida de tu vuelo confirmado. Revisa el itinerario.'],
        'flight_completed' => ['title' => 'Vuelo finalizado', 'message' => 'Un operador autorizado confirmó que el vuelo se realizó.'],
    ],
];
