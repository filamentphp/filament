<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Alisin ang pagkakaugnay',
        'modal' => [
            'heading' => 'Alisin ang pagkakaugnay ng :label',
            'actions' => [
                'dissociate' => [
                    'label' => 'Alisin ang pagkakaugnay',
                ],
            ],
        ],
        'notifications' => [
            'dissociated' => [
                'title' => 'Naalis na ang pagkakaugnay',
            ],
        ],
    ],
    'multiple' => [
        'label' => 'Alisin ang pagkakaugnay ng mga napili',
        'modal' => [
            'heading' => 'Alisin ang pagkakaugnay ng mga napiling :label',
            'actions' => [
                'dissociate' => [
                    'label' => 'Alisin ang pagkakaugnay',
                ],
            ],
        ],
        'notifications' => [
            'dissociated' => [
                'title' => 'Naalis na ang pagkakaugnay',
            ],
        ],
    ],
];
