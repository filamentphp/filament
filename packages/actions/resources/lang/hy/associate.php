<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Կապակցել',

        'modal' => [

            'heading' => 'Կապակցել :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Գրառում',
                ],

            ],

            'actions' => [

                'associate' => [
                    'label' => 'Կապակցել',
                ],

                'associate_another' => [
                    'label' => 'Կապակցել և կապակցել ևս մեկը',
                ],

            ],

        ],

        'notifications' => [

            'associated' => [
                'title' => 'Կապակցվել է',
            ],

        ],

    ],

];
