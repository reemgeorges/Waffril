<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'messages' => [
        'notification_sent' => 'لقد أرسلنا بريدًا إلكترونيًا إلى :email يحتوي على تعليمات حول كيفية التحقق من عنوان بريدك الإلكتروني',
    ],
    'notifications' => [
        'notification_resent' => [
            'title' => 'لقد قمنا بإعادة إرسال البريد الإلكتروني',
        ],
        'notification_resend_throttled' => [
            'body' => 'يرجى المحاولة مرة أخرى بعد :seconds ثانية',
        ],
    ],
];
