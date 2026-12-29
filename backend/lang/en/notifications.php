<?php

/*
| WAFFRLI (2026-11-04) — texts of notifications sent to customers, drivers
| and admins (stored, live over Reverb, FCM push). Each notification stores
| BOTH languages; push and live messages use the RECIPIENT's language.
*/

return [
    'customer' => [
        'order_title' => 'Order :number',
        'driver_arrived_title' => 'Driver Arrived',
        'order' => [
            'accepted' => 'Your order :number was accepted.',
            'assigned' => 'A driver is heading to pick up your order :number.',
            'picked_up' => 'Your order :number is on its way.',
            'driver_arrived' => 'Your driver has arrived at your location. Please get ready to receive your order.',
            'delivered' => 'Your order :number was delivered. Enjoy!',
            'cancelled' => 'Your order :number was cancelled.',
            'cancellation_rejected' => 'Your request to cancel :number was declined.',
            'refunded' => 'A refund was recorded for your order :number.',
        ],
        'pickup' => [
            'accepted' => 'Your order :number is confirmed and :branch is preparing it. We will tell you when it is ready.',
            'ready_for_pickup' => 'Your order :number is ready at :branch. Open the order and give the restaurant your pickup code.',
            'pickup_time_changed' => 'The ready time of your order :number at :branch changed. Open the order to see it.',
            'pickup_reminder' => 'Your order :number is still waiting for you at :branch.',
            'collected' => 'You collected your order :number. Enjoy!',
        ],
        'plus_title' => 'WAFFRLI PLUS',
        'plus' => [
            'approved' => 'Your WAFFRLI PLUS request was approved.',
            'rejected' => 'Your WAFFRLI PLUS request was declined.',
        ],
    ],
    'driver' => [
        'offer_title' => 'New delivery offer',
        'offer_body' => 'Order :number: accept or decline within :seconds seconds.',
        'order_title' => 'WAFFRLI delivery',
        'order' => [
            'assigned' => 'New delivery assigned: :number',
            'unassigned' => 'Delivery :number was reassigned.',
            'cancelled' => 'Delivery :number was cancelled.',
        ],
        'restaurant_payment_title' => 'Restaurant payment',
        'restaurant_payment' => [
            'approved' => 'Your restaurant payment for :number was approved.',
            'rejected' => 'Your restaurant payment for :number was not approved. Open it to see the reason.',
            'covered' => 'The restaurant was already paid for order :number. Do not pay again.',
            'on_hold' => 'Order :number: do not pay the restaurant now. It may already have been paid. Open the order.',
            'released' => 'Order :number: you can pay the restaurant now.',
        ],
        'trip_title' => 'WAFFRLI trip',
        'trip' => [
            'return_requested' => 'Please return to the office :office after your deliveries.',
            'closed' => 'Your current trip was closed by the operations team.',
        ],
    ],
    'admin' => [
        'problem_reported' => 'Driver :driver reported a problem on :number: :problem',
    ],
];
