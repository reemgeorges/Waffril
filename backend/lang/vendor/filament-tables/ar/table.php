<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'columns' => [
        'select' => [
            'no_options_message' => 'لا توجد خيارات متاحة',
            'no_search_results_message' => 'لا توجد خيارات مطابقة لبحثك',
        ],
    ],
    'fields' => [
        'bulk_select_page' => [
            'label' => 'تحديد/إلغاء تحديد كافة العناصر للإجراءات الجماعية',
        ],
        'bulk_select_record' => [
            'label' => 'تحديد/إلغاء تحديد العنصر :key للإجراءات الجماعية',
        ],
        'bulk_select_group' => [
            'label' => 'تحديد/إلغاء تحديد المجموعة :title للإجراءات الجماعية',
        ],
    ],
    'empty' => [
        'description' => 'قم بإضافة :model للبدء',
    ],
    'reorder_indicator' => 'قم بسحب وإسقاط السجلات بالترتيب',
];
