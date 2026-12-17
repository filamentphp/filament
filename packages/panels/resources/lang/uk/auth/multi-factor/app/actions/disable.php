<?php

declare(strict_types=1);

return [

    'label' => 'Вимкнути',

    'modal' => [

        'heading' => 'Вимкнення автентифікатора',

        'description' => 'Вимкнути автентифікатор? Це знизить рівень захисту облікового запису.',

        'form' => [
            'password' => [
                'label' => 'Поточний пароль',
                'validation_attribute' => 'поточний пароль',
            ],

            'code' => [

                'label' => 'Введіть 6-значний код з автентифікатора',

                'validation_attribute' => 'код',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Натомість використати резервний код',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Введений код недійсний.',

                    'rate_limited' => 'Забагато спроб. Спробуйте пізніше.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Або введіть резервний код',

                'validation_attribute' => 'резервний код',

                'messages' => [

                    'invalid' => 'Введений резервний код недійсний.',

                    'rate_limited' => 'Забагато спроб. Спробуйте пізніше.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Вимкнути автентифікатор',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Автентифікатор вимкнено',
        ],

    ],

];
