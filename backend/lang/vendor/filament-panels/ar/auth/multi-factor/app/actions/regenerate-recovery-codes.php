<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'modal' => [
        'description' => 'إذا فقدت رموز الاسترداد الخاصة بك، يمكنك إعادة إنشائها هنا. سيتم إبطال رموز الاسترداد القديمة فور إنشاء الجديدة',
        'form' => [
            'code' => [
                'messages' => [
                    'invalid' => 'الرمز المُدخل غير صحيح',
                    'rate_limited' => 'محاولات كثيرة جداً. يرجى المحاولة مرة أخرى لاحقاً',
                ],
            ],
        ],
    ],
];
