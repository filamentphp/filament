<?php

declare(strict_types=1);

return [
    'multiple' => [
        'label' => 'استعادة المحدد',
        'modal' => [
            'actions' => [
                'restore' => [
                    'label' => 'استعادة',
                ],
            ],
            'heading' => 'استعادة :label المحددة',
        ],
        'notifications' => [
            'restored' => [
                'title' => 'تمت الاستعادة',
            ],
            'restored_none' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لاستعادة سجل واحد.|{2} ليس لديك صلاحية لاستعادة سجلين.|[3,10] ليس لديك صلاحية لاستعادة :count سجلات.|[11,*] ليس لديك صلاحية لاستعادة :count سجلاً.',
                'missing_processing_failure_message' => '{1} تعذر استعادة سجل واحد.|{2} تعذر استعادة سجلين.|[3,10] تعذر استعادة :count سجلات.|[11,*] تعذر استعادة :count سجلاً.',
                'title' => 'فشل في الاستعادة.',
            ],
            'restored_partial' => [
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لاستعادة سجل واحد.|{2} ليس لديك صلاحية لاستعادة سجلين.|[3,10] ليس لديك صلاحية لاستعادة :count سجلات.|[11,*] ليس لديك صلاحية لاستعادة :count سجلاً.',
                'missing_processing_failure_message' => '{1} تعذر استعادة سجل واحد.|{2} تعذر استعادة سجلين.|[3,10] تعذر استعادة :count سجلات.|[11,*] تعذر استعادة :count سجلاً.',
                'title' => '{1} تمت استعادة سجل واحد من أصل :total.|{2} تمت استعادة سجلين من أصل :total.|[3,10] تمت استعادة :count سجلات من أصل :total.|[11,*] تمت استعادة :count سجلاً من أصل :total.',
            ],
        ],
    ],
    'single' => [
        'failure' => 'تعذرت استعادة السجل.',
        'label' => 'استعادة',
        'modal' => [
            'actions' => [
                'restore' => [
                    'label' => 'استعادة',
                ],
            ],
            'heading' => 'استعادة :label',
        ],
        'notifications' => [
            'restored' => [
                'title' => 'تمت الاستعادة',
            ],
        ],
    ],
];
