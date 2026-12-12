<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Կցել',

        'modal' => [

            'heading' => 'Կցել :label',

            'fields' => [

                'record_id' => [
                    'label' => 'Գրառում',
                ],

            ],

            'actions' => [

                'attach' => [
                    'label' => 'Կցել',
                ],

                'attach_another' => [
                    'label' => 'Կցել և կցել ևս մեկը',
                ],

            ],

        ],

        'notifications' => [

            'attached' => [
                'title' => 'Կցվել է',
            ],

        ],

    ],

];
