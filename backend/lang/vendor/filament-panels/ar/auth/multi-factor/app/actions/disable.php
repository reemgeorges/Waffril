<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'modal' => [
        'description' => 'هل أنت متأكد من أنك تريد التوقف عن استخدام تطبيق المصادقة؟ سيؤدي تعطيل هذا الخيار إلى إزالة طبقة حماية إضافية من حسابك',
        'form' => [
            'code' => [
                'messages' => [
                    'invalid' => 'الرمز المُدخل غير صحيح',
                    'rate_limited' => 'محاولات كثيرة جداً. يرجى المحاولة مرة أخرى لاحقاً',
                ],
            ],
            'recovery_code' => [
                'messages' => [
                    'invalid' => 'رمز الاسترداد المُدخل غير صحيح',
                    'rate_limited' => 'محاولات كثيرة جداً. يرجى المحاولة مرة أخرى لاحقاً',
                ],
            ],
        ],
    ],
];
