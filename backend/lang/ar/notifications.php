<?php

/*
| WAFFRLI (2026-11-04) — نصوص الإشعارات المرسلة إلى العملاء والسائقين
| والمشرفين. يُخزَّن كل إشعار باللغتين، وتُرسل إشعارات push والإشعارات
| الفورية بلغة المستلم.
*/

return [
    'customer' => [
        'order_title' => 'الطلب :number',
        'driver_arrived_title' => 'وصل السائق',
        'order' => [
            'accepted' => 'تم قبول طلبك :number.',
            'assigned' => 'السائق في طريقه لاستلام طلبك :number.',
            'picked_up' => 'طلبك :number في الطريق إليك.',
            'driver_arrived' => 'وصل السائق إلى موقعك، يرجى الاستعداد لاستلام طلبك.',
            'delivered' => 'تم توصيل طلبك :number. بالهناء والعافية!',
            'cancelled' => 'تم إلغاء طلبك :number.',
            'cancellation_rejected' => 'تعذّرت الموافقة على طلب إلغاء :number.',
            'refunded' => 'تم تسجيل مبلغ مسترد لطلبك :number.',
        ],
        'pickup' => [
            'accepted' => 'تم تأكيد طلبك :number وبدأ تحضيره في :branch. سنخبرك عندما يجهز.',
            'ready_for_pickup' => 'طلبك :number جاهز للاستلام من :branch. افتح الطلب وأعطِ المطعم رمز الاستلام.',
            'pickup_time_changed' => 'تغيّر وقت جاهزية طلبك :number في :branch. افتح الطلب لمعرفة الوقت الجديد.',
            'pickup_reminder' => 'طلبك :number ما زال بانتظارك في :branch.',
            'collected' => 'تم استلام طلبك :number. بالهناء والعافية!',
        ],
        'plus_title' => 'وفرلي بلس',
        'plus' => [
            'approved' => 'تمت الموافقة على طلبك في وفرلي بلس.',
            'rejected' => 'تعذّرت الموافقة على طلبك في وفرلي بلس.',
        ],
    ],
    'driver' => [
        'offer_title' => 'عرض توصيل جديد',
        'offer_body' => 'الطلب :number: اقبله أو ارفضه خلال :seconds ثانية.',
        'order_title' => 'توصيل وفرلي',
        'order' => [
            'assigned' => 'تم إسناد توصيل جديد إليك: :number',
            'unassigned' => 'تمت إعادة إسناد التوصيل :number.',
            'cancelled' => 'تم إلغاء التوصيل :number.',
        ],
        'restaurant_payment_title' => 'دفعة المطعم',
        'restaurant_payment' => [
            'approved' => 'تم قبول دفعتك للمطعم عن الطلب :number.',
            'rejected' => 'لم تُقبل دفعتك للمطعم عن الطلب :number. افتحها لمعرفة السبب.',
            'covered' => 'تم الدفع للمطعم مسبقاً عن الطلب :number. لا تدفع مرة ثانية.',
            'on_hold' => 'الطلب :number: لا تدفع للمطعم الآن، ربما دُفع له مسبقاً. افتح الطلب.',
            'released' => 'الطلب :number: يمكنك الآن الدفع للمطعم.',
        ],
        'trip_title' => 'رحلة وفرلي',
        'trip' => [
            'return_requested' => 'يرجى العودة إلى المكتب :office بعد إتمام التوصيلات.',
            'closed' => 'أغلق فريق العمليات رحلتك الحالية.',
        ],
    ],
    'admin' => [
        'problem_reported' => 'أبلغ السائق :driver عن مشكلة في :number: :problem',
    ],
];
