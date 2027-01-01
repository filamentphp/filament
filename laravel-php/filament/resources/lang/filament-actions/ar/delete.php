<?php

declare(strict_types=1);

return [
    'multiple' => [
        'label' => 'حذف المحدد',
        'modal' => [
            'actions' => [
                'delete' => [
                    'label' => 'حذف',
                ],
            ],
            'heading' => 'حذف المحدد :label',
        ],
        'notifications' => [
            'deleted' => [
                'title' => 'تم الحذف',
            ],
            'deleted_none' => [
                'missing_authorization_failure_message' => '{1} ليس لديك إذن لحذف سجل واحد.|{2} ليس لديك إذن لحذف سجلين.|[3,10] ليس لديك إذن لحذف :count سجلات.|[11,*] ليس لديك إذن لحذف :count سجلاً.',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد.|{2} تعذر حذف سجلين.|[3,10] تعذر حذف :count سجلات.|[11,*] تعذر حذف :count سجلاً.',
                'title' => 'لم يتم حذف أي شيء.',
            ],
            'deleted_partial' => [
                'missing_authorization_failure_message' => '{1} ليس لديك إذن لحذف سجل واحد.|{2} ليس لديك إذن لحذف سجلين.|[3,10] ليس لديك إذن لحذف :count سجلات.|[11,*] ليس لديك إذن لحذف :count سجلاً.',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد.|{2} تعذر حذف سجلين.|[3,10] تعذر حذف :count سجلات.|[11,*] تعذر حذف :count سجلاً.',
                'title' => '{1} تم حذف سجل واحد من :total.|{2} تم حذف سجلين من :total.|[3,10] تم حذف :count سجلات من :total.|[11,*] تم حذف :count سجلاً من :total.',
            ],
        ],
    ],
    'single' => [
        'failure' => 'تعذر حذف السجل.',
        'label' => 'حذف',
        'modal' => [
            'actions' => [
                'delete' => [
                    'label' => 'حذف',
                ],
            ],
            'heading' => 'حذف :label',
        ],
        'notifications' => [
            'deleted' => [
                'title' => 'تم الحذف',
            ],
        ],
    ],
];
