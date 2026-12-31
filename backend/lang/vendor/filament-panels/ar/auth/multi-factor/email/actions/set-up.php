<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'modal' => [
        'description' => 'ستحتاج إلى إدخال الرمز المكون من 6 أرقام الذي نرسله إلى بريدك الإلكتروني في كل مرة تسجل فيها الدخول أو تنفذ إجراءات حساسة. تحقق من بريدك الإلكتروني للحصول على الرمز لإكمال الإعداد',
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
