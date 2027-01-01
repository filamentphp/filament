<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'إرفاق',
        'modal' => [
            'actions' => [
                'attach' => [
                    'label' => 'إرفاق',
                ],
                'attach_another' => [
                    'label' => 'إرفاق وبدء إرفاق المزيد',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'سجل',
                ],
            ],
            'heading' => 'إرفاق :label',
        ],
        'notifications' => [
            'attached' => [
                'title' => 'تم الإرفاق',
            ],
            'failed' => [
                'title' => 'تعذر تحديث العلاقة.',
            ],
        ],
    ],
];
