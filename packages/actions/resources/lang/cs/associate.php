<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Připojit',

        'modal' => [

            'heading' => 'Připojit :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Záznam',
                ],

            ],

            'actions' => [

                'associate' => [
                    'label' => 'Připojit',
                ],

                'associate_another' => [
                    'label' => 'Připojit a připojit další',
                ],

            ],

        ],

        'notifications' => [

            'associated' => [
                'title' => 'Připojeno',
            ],

        ],

    ],

];
