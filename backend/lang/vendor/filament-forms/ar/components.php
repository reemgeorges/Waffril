<?php

// Filament's own Arabic texts without the closing full stop. Only the changed keys; Laravel takes the rest from the package.

return [
    'builder' => [
        'block_picker' => [
            'no_search_results_message' => 'لا توجد عناصر تطابق بحثك',
        ],
    ],
    'checkbox_list' => [
        'required_description' => 'اختر خياراً واحداً على الأقل',
    ],
    'file_upload' => [
        'editor' => [
            'svg' => [
                'messages' => [
                    'disabled' => 'تم تعطيل تحرير ملفات SVG لأنه قد يؤدي إلى فقدان الجودة عند تغيير الحجم',
                ],
            ],
        ],
    ],
    'markdown_editor' => [
        'file_attachments_accepted_file_types_message' => 'يجب أن تكون الملفات المرفوعة من نوع: :values',
        'file_attachments_max_size_message' => 'يجب ألا يتجاوز حجم الملفات المرفوعة :max كيلوبايت',
    ],
    'rich_editor' => [
        'custom_blocks' => [
            'no_search_results_message' => 'لا توجد عناصر تطابق بحثك',
        ],
        'file_attachments_accepted_file_types_message' => 'يجب أن تكون الملفات المرفوعة من نوع: :values',
        'file_attachments_max_size_message' => 'يجب ألا يتجاوز حجم الملفات المرفوعة :max كيلوبايت',
        'no_merge_tag_search_results_message' => 'لا توجد نتائج لوسوم الدمج',
        'mentions' => [
            'no_options_message' => 'لا توجد خيارات متاحة',
            'no_search_results_message' => 'لا توجد نتائج تتطابق مع بحثك',
        ],
    ],
    'select' => [
        'max_items_message' => '{1} يمكنك اختيار عنصر واحد فقط|{2} يمكنك اختيار عنصرين فقط|[3,10] يمكنك اختيار :count عناصر فقط|[11,*] يمكنك اختيار :count عنصراً فقط',
        'no_options_message' => 'لا توجد خيارات متاحة',
        'no_search_results_message' => 'لا توجد خيارات تطابق بحثك',
    ],
    'toggle_buttons' => [
        'required_description' => 'اختر خياراً واحداً على الأقل',
    ],
];
