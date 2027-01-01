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
            'accepted' => 'Your order was accepted.',
            'assigned' => 'A driver is heading to pick up your order.',
            'picked_up' => 'Your order is on its way.',
            'driver_arrived' => 'Your driver has arrived at your location. Please get ready to receive your order.',
            'delivered' => 'Your order was delivered. Enjoy!',
            'cancelled' => 'Your order was cancelled.',
            'cancellation_rejected' => 'Your request to cancel the order was declined.',
            'refunded' => 'A refund was recorded for your order.',
        ],
        'pickup' => [
            'accepted' => 'Your order is confirmed and :branch is preparing it. We will tell you when it is ready.',
            'ready_for_pickup' => 'Your order is ready at :branch. Open the order and give the restaurant your pickup code.',
            'pickup_time_changed' => 'The ready time of your order at :branch changed. Open the order to see it.',
            'pickup_reminder' => 'Your order is still waiting for you at :branch.',
            'collected' => 'You collected your order. Enjoy!',
        ],
        'plus_title' => 'WAFFRLI PLUS',
        'plus' => [
            'approved' => 'Your WAFFRLI PLUS request was approved.',
            'rejected' => 'Your WAFFRLI PLUS request was declined.',
        ],
    ],
    'driver' => [
        'offer_title' => 'New delivery offer',
        'offer_body' => 'An order from :store. Accept or decline within :seconds seconds.',
        'order_title' => 'WAFFRLI delivery',
        'order' => [
            'assigned' => 'A new delivery from :store was assigned to you.',
            'unassigned' => 'Your delivery from :store was given to another driver.',
            'cancelled' => 'Your delivery from :store was cancelled.',
        ],
        'restaurant_payment_title' => 'Restaurant payment',
        'restaurant_payment' => [
            'approved' => 'Your payment to :store was approved.',
            'rejected' => 'Your payment to :store was not approved. Open it to see the reason.',
            'covered' => ':store was already paid. Do not pay again.',
            'on_hold' => 'Do not pay :store now. It may already have been paid. Open the order.',
            'released' => 'You can pay :store now.',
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
