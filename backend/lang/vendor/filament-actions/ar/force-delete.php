<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'multiple' => [
        'notifications' => [
            'deleted_partial' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لحذف سجل واحد نهائياً|{2} ليس لديك صلاحية لحذف سجلين نهائياً|[3,10] ليس لديك صلاحية لحذف :count سجلات نهائياً|[11,*] ليس لديك صلاحية لحذف :count سجلاً نهائياً',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد نهائياً|{2} تعذر حذف سجلين نهائياً|[3,10] تعذر حذف :count سجلات نهائياً|[11,*] تعذر حذف :count سجلاً نهائياً',
            ],
            'deleted_none' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لحذف سجل واحد نهائياً|{2} ليس لديك صلاحية لحذف سجلين نهائياً|[3,10] ليس لديك صلاحية لحذف :count سجلات نهائياً|[11,*] ليس لديك صلاحية لحذف :count سجلاً نهائياً',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد نهائياً|{2} تعذر حذف سجلين نهائياً|[3,10] تعذر حذف :count سجلات نهائياً|[11,*] تعذر حذف :count سجلاً نهائياً',
            ],
        ],
    ],
];
