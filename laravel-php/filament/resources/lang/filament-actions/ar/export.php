<?php

declare(strict_types=1);

return [
    'label' => 'تصدير',
    'bulk_label' => 'تصدير المحدد',
    'modal' => [
        'heading' => 'تصدير :label',
        'form' => [
            'format' => ['label' => 'الصيغة'],
            'columns' => [
                'label' => 'الأعمدة',
                'actions' => [
                    'select_all' => ['label' => 'تحديد الكل'],
                    'deselect_all' => ['label' => 'إلغاء تحديد الكل'],
                ],
                'form' => [
                    'is_enabled' => ['label' => 'تضمين :column'],
                    'label' => ['label' => 'عنوان عمود :column'],
                ],
            ],
        ],
        'actions' => ['export' => ['label' => 'تصدير']],
    ],
    'validation' => [
        'format' => 'اختر صيغة متاحة.',
        'columns' => 'حدد عمودًا واحدًا على الأقل.',
    ],
    'notifications' => [
        'completed' => [
            'title' => 'اكتمل التصدير',
            'body' => 'عدد الصفوف المصدّرة: :count.',
        ],
        'failed' => ['title' => 'تعذّر بدء التصدير.'],
    ],
];
