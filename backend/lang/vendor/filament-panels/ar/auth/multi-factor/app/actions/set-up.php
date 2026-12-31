<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'modal' => [
        'description' => 'ستحتاج إلى تطبيق مثل Google Authenticator (<x-filament::link href="https://itunes.apple.com/us/app/google-authenticator/id388497605" target="_blank">iOS</x-filament::link>، <x-filament::link href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2" target="_blank">Android</x-filament::link>) لإكمال هذه العملية',
        'form' => [
            'code' => [
                'below_content' => 'ستحتاج إلى إدخال الرمز المكون من 6 أرقام من تطبيق المصادقة في كل مرة تقوم فيها بتسجيل الدخول أو تنفيذ إجراءات حساسة',
                'messages' => [
                    'invalid' => 'الرمز المُدخل غير صحيح',
                    'rate_limited' => 'محاولات كثيرة جداً. يرجى المحاولة مرة أخرى لاحقاً',
                ],
            ],
        ],
    ],
];
