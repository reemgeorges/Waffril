<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'multiple' => [
        'notifications' => [
            'deleted_partial' => [
                'missing_authorization_failure_message' => '{1} ليس لديك إذن لحذف سجل واحد|{2} ليس لديك إذن لحذف سجلين|[3,10] ليس لديك إذن لحذف :count سجلات|[11,*] ليس لديك إذن لحذف :count سجلاً',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد|{2} تعذر حذف سجلين|[3,10] تعذر حذف :count سجلات|[11,*] تعذر حذف :count سجلاً',
            ],
            'deleted_none' => [
                'missing_authorization_failure_message' => '{1} ليس لديك إذن لحذف سجل واحد|{2} ليس لديك إذن لحذف سجلين|[3,10] ليس لديك إذن لحذف :count سجلات|[11,*] ليس لديك إذن لحذف :count سجلاً',
                'missing_processing_failure_message' => '{1} لم يتم حذف سجل واحد|{2} لم يتم حذف سجلين|[3,10] لم يتم حذف :count سجلات|[11,*] لم يتم حذف :count سجلاً',
            ],
        ],
    ],
];
