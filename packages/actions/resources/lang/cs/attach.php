<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Přidat',

        'modal' => [

            'heading' => 'Přidat :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Záznam',
                ],

            ],

            'actions' => [

                'attach' => [
                    'label' => 'Přidat',
                ],

                'attach_another' => [
                    'label' => 'Přidat a přidat další',
                ],

            ],

        ],

        'notifications' => [

            'attached' => [
                'title' => 'Přidáno',
            ],

        ],

    ],

];
