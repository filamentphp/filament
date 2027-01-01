<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'ربط',
        'modal' => [
            'actions' => [
                'associate' => [
                    'label' => 'ربط',
                ],
                'associate_another' => [
                    'label' => 'ربط وبدء ربط المزيد',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'سجل',
                ],
            ],
            'heading' => 'ربط :label',
        ],
        'notifications' => [
            'associated' => [
                'title' => 'تم الربط',
            ],
            'failed' => [
                'title' => 'تعذر تحديث العلاقة.',
            ],
        ],
    ],
];
