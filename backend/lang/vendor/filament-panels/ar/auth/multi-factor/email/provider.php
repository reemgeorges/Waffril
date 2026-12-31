<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'management_schema' => [
        'actions' => [
            'below_content' => 'استلم رمزًا مؤقتًا على بريدك الإلكتروني للتحقق من هويتك أثناء تسجيل الدخول',
        ],
    ],
    'login_form' => [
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
            ],
        ],
    ],
];
