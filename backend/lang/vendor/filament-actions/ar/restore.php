<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'multiple' => [
        'notifications' => [
            'restored_partial' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لاستعادة سجل واحد|{2} ليس لديك صلاحية لاستعادة سجلين|[3,10] ليس لديك صلاحية لاستعادة :count سجلات|[11,*] ليس لديك صلاحية لاستعادة :count سجلاً',
                'missing_processing_failure_message' => '{1} تعذر استعادة سجل واحد|{2} تعذر استعادة سجلين|[3,10] تعذر استعادة :count سجلات|[11,*] تعذر استعادة :count سجلاً',
            ],
            'restored_none' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لاستعادة سجل واحد|{2} ليس لديك صلاحية لاستعادة سجلين|[3,10] ليس لديك صلاحية لاستعادة :count سجلات|[11,*] ليس لديك صلاحية لاستعادة :count سجلاً',
                'missing_processing_failure_message' => '{1} تعذر استعادة سجل واحد|{2} تعذر استعادة سجلين|[3,10] تعذر استعادة :count سجلات|[11,*] تعذر استعادة :count سجلاً',
            ],
        ],
    ],
];
