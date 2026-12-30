<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Qayta tiklaş',

        'modal' => [

            'heading' => ':labelni qayta tiklaş',

            'actions' => [

                'restore' => [
                    'label' => 'Qayta tiklaş',
                ],

            ],

        ],

        'notifications' => [

            'restored' => [
                'title' => 'Qayta tiklandi',
            ],

        ],

    ],

    'multiple' => [

        'label' => 'Tanlangan elementlarni qayta tiklaş',

        'modal' => [

            'heading' => ':labelni qayta tiklaş',

            'actions' => [

                'restore' => [
                    'label' => 'Qayta tiklaş',
                ],

            ],

        ],

        'notifications' => [

            'restored' => [
                'title' => 'Qayta tiklandi',
            ],

            'restored_partial' => [
                'title' => ':total tadan :count tasi qayta tiklandi',
                'missing_authorization_failure_message' => ':count ta yozuvni qayta tiklaşga ruxsatingiz yöq.',
                'missing_processing_failure_message' => ':count ta yozuvni qayta tiklab bölmadi.',
            ],

            'restored_none' => [
                'title' => 'Qayta tiklab bölmadi',
                'missing_authorization_failure_message' => ':count ta yozuvni qayta tiklaşga ruxsatingiz yöq.',
                'missing_processing_failure_message' => ':count ta yozuvni qayta tiklab bölmadi.',
            ],

        ],

    ],

];
