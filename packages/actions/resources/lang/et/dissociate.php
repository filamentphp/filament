<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Lahuta',

        'modal' => [

            'heading' => 'Lahuta :label',

            'actions' => [

                'dissociate' => [
                    'label' => 'Lahuta',
                ],

            ],

        ],

        'notifications' => [

            'dissociated' => [
                'title' => 'Lahutatud',
            ],

        ],

    ],

    'multiple' => [

        'label' => 'Lahuta valitud',

        'modal' => [

            'heading' => 'Lahuta valitud :label',

            'actions' => [

                'dissociate' => [
                    'label' => 'Lahuta',
                ],

            ],

        ],

        'notifications' => [

            'dissociated' => [
                'title' => 'Lahutatud',
            ],

        ],

    ],

];
