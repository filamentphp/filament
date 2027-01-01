<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'فصل',
        'modal' => [
            'actions' => [
                'detach' => [
                    'label' => 'فصل',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'سجل',
                ],
            ],
            'heading' => 'فصل :label',
        ],
        'notifications' => [
            'detached' => [
                'title' => 'تم الفصل',
            ],
            'failed' => [
                'title' => 'تعذر تحديث العلاقة.',
            ],
            'not_related' => [
                'title' => 'لم يعد هذا السجل مرتبطًا.',
            ],
        ],
    ],
];
