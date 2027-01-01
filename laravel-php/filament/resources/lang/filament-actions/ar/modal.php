<?php

declare(strict_types=1);

return [
    'actions' => [
        'cancel' => [
            'label' => 'إلغاء',
        ],
        'confirm' => [
            'label' => 'تأكيد',
        ],
        'submit' => [
            'label' => 'إرسال',
        ],
    ],
    'confirmation' => 'هل أنت متأكد من القيام بهذه العملية؟',
    'discard' => [
        'actions' => [
            'cancel' => [
                'label' => 'متابعة التعديل',
            ],
            'confirm' => [
                'label' => 'تجاهل التغييرات',
            ],
        ],
        'confirmation' => 'هل تريد تجاهل التغييرات غير المحفوظة؟',
        'description' => 'ستفقد التغييرات التي أجريتها في هذه النافذة.',
        'heading' => 'هل تريد تجاهل التغييرات؟',
    ],
    'errors' => [
        'fill_not_editable' => 'يجب أن يظل الحقل `:path` المراد تعبئته في النافذة قابلًا للتعديل.',
        'fill_unavailable' => 'الحقل `:path` المراد تعبئته في النافذة غير متاح.',
        'no_operation' => 'لا توجد عملية فتح لهذه النافذة.',
        'no_surfaces' => 'لا توجد نوافذ مسجّلة لهذا المكوّن.',
        'not_registered' => 'النافذة `:name` غير مسجّلة.',
        'owner_changed' => 'تغيّر المكوّن المالك للنافذة.',
    ],
];
