<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Majburiy öçiriş',

        'modal' => [

            'heading' => ':labelni majburiy öçiriş',

            'actions' => [

                'delete' => [
                    'label' => 'Öçiriş',
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => 'Öçirildi',
            ],

        ],

    ],

    'multiple' => [

        'label' => 'Tanlanganlarni majburiy öçiriş',

        'modal' => [

            'heading' => ':labelni majburiy öçiriş',

            'actions' => [

                'delete' => [
                    'label' => 'Öçiriş',
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => 'Öçirildi',
            ],

            'deleted_partial' => [
                'title' => ':total tadan :count tasi öçirildi',
                'missing_authorization_failure_message' => ':count ta yozuvni öçirişga ruxsatingiz yöq.',
                'missing_processing_failure_message' => ':count ta yozuvni öçirib bölmadi.',
            ],

            'deleted_none' => [
                'title' => 'Öçirib bölmadi',
                'missing_authorization_failure_message' => ':count ta yozuvni öçirişga ruxsatingiz yöq.',
                'missing_processing_failure_message' => ':count ta yozuvni öçirib bölmadi.',
            ],

        ],

    ],

];
