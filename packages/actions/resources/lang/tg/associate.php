<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Пайваст кардан',

        'modal' => [

            'heading' => 'Пайваст кардани :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Сабт',
                ],

            ],

            'actions' => [

                'associate' => [
                    'label' => 'Пайваст кардан',
                ],

                'associate_another' => [
                    'label' => 'Пайваст кардан ва пайваст кардани дигар',
                ],

            ],

        ],

        'notifications' => [

            'associated' => [
                'title' => 'Пайваст карда шуд',
            ],

        ],

    ],

];
