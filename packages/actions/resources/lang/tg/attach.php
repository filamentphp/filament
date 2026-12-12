<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Замима кардан',

        'modal' => [

            'heading' => 'Замима кардани :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Сабт',
                ],

            ],

            'actions' => [

                'attach' => [
                    'label' => 'Замима кардан',
                ],

                'attach_another' => [
                    'label' => 'Замима кардан ва боз якто замима кардан',
                ],

            ],

        ],

        'notifications' => [

            'attached' => [
                'title' => 'Замима карда шуд',
            ],

        ],

    ],

];
