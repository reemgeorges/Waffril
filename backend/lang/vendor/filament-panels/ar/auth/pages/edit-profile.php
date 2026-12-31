<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'form' => [
        'current_password' => [
            'below_content' => 'لأسباب أمنية، يرجى تأكيد كلمة المرور للمتابعة',
        ],
    ],
    'notifications' => [
        'email_change_verification_sent' => [
            'body' => 'تم إرسال طلب لتغيير عنوان بريدك الإلكتروني إلى :email. يرجى التحقق من بريدك الإلكتروني لتأكيد التغيير',
        ],
        'throttled' => [
            'title' => 'طلبات كثيرة جداً. يرجى المحاولة مرة أخرى بعد :seconds ثانية',
            'body' => 'يرجى المحاولة مرة أخرى بعد :seconds ثانية',
        ],
    ],
];
