<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'modal' => [
        'description' => 'هل أنت متأكد أنك تريد التوقف عن استلام رموز التحقق عبر البريد الإلكتروني؟ تعطيل هذا الخيار سيؤدي إلى إزالة طبقة إضافية من الأمان لحسابك',
        'form' => [
            'code' => [
                'actions' => [
                    'resend' => [
                        'notifications' => [
                            'throttled' => [
                                'title' => 'محاولات إعادة إرسال كثيرة جداً. يرجى الانتظار قبل طلب رمز آخر',
                            ],
                        ],
                    ],
                ],
                'messages' => [
                    'invalid' => 'الرمز الذي أدخلته غير صالح',
                    'rate_limited' => 'محاولات كثيرة جداً. يرجى المحاولة مرة أخرى لاحقاً',
                ],
            ],
        ],
    ],
];
