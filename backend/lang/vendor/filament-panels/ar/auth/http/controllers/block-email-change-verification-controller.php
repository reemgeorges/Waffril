<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'notifications' => [
        'blocked' => [
            'body' => 'لقد نجحت في منع محاولة تغيير عنوان البريد الإلكتروني إلى :email. إذا لم تقم بالطلب الأصلي، يرجى التواصل معنا فوراً',
        ],
        'failed' => [
            'body' => 'للأسف، لم تتمكن من منع تغيير عنوان البريد الإلكتروني إلى :email، حيث تم التحقق منه بالفعل قبل أن تقوم بمنعه. إذا لم تقم بالطلب الأصلي، يرجى التواصل معنا فوراً',
        ],
    ],
];
