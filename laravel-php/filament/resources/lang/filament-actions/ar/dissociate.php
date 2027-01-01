<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'فك الارتباط',
        'modal' => [
            'actions' => [
                'dissociate' => [
                    'label' => 'فك الارتباط',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'سجل',
                ],
            ],
            'heading' => 'فك ربط :label',
        ],
        'notifications' => [
            'dissociated' => [
                'title' => 'تم فك الارتباط',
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
