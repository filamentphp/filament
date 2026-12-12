<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'حذف نهائي',

        'modal' => [

            'heading' => 'حذف نهائي لـ :label',

            'actions' => [

                'delete' => [
                    'label' => 'حذف',
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => 'تم الحذف',
            ],

        ],

    ],

    'multiple' => [

        'label' => 'حذف المحدد نهائياً',

        'modal' => [

            'heading' => 'حذف نهائي لـ :label',

            'actions' => [

                'delete' => [
                    'label' => 'حذف',
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => 'تم الحذف',
            ],

            'deleted_partial' => [
                'title' => '{1} تم حذف سجل واحد نهائياً من أصل :total|{2} تم حذف سجلين نهائياً من أصل :total|[3,10] تم حذف :count سجلات نهائياً من أصل :total|[11,*] تم حذف :count سجلاً نهائياً من أصل :total',
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لحذف سجل واحد نهائياً.|{2} ليس لديك صلاحية لحذف سجلين نهائياً.|[3,10] ليس لديك صلاحية لحذف :count سجلات نهائياً.|[11,*] ليس لديك صلاحية لحذف :count سجلاً نهائياً.',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد نهائياً.|{2} تعذر حذف سجلين نهائياً.|[3,10] تعذر حذف :count سجلات نهائياً.|[11,*] تعذر حذف :count سجلاً نهائياً.',
            ],

            'deleted_none' => [
                'title' => 'فشل في الحذف نهائياً',
                'missing_authorization_failure_message' => '{1} ليس لديك صلاحية لحذف سجل واحد نهائياً.|{2} ليس لديك صلاحية لحذف سجلين نهائياً.|[3,10] ليس لديك صلاحية لحذف :count سجلات نهائياً.|[11,*] ليس لديك صلاحية لحذف :count سجلاً نهائياً.',
                'missing_processing_failure_message' => '{1} تعذر حذف سجل واحد نهائياً.|{2} تعذر حذف سجلين نهائياً.|[3,10] تعذر حذف :count سجلات نهائياً.|[11,*] تعذر حذف :count سجلاً نهائياً.',
            ],

        ],

    ],

];
