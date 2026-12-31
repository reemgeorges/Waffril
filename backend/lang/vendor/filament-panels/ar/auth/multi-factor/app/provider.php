<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'management_schema' => [
        'actions' => [
            'below_content' => 'استخدم تطبيقًا آمنًا لتوليد رمز مؤقت للتحقق من تسجيل الدخول',
        ],
    ],
    'login_form' => [
        'code' => [
            'messages' => [
                'invalid' => 'الرمز الذي أدخلته غير صالح',
            ],
        ],
        'recovery_code' => [
            'messages' => [
                'invalid' => 'رمز الاسترداد الذي أدخلته غير صالح',
            ],
        ],
    ],
];
