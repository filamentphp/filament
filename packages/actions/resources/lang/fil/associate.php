<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Iugnay',
        'modal' => [
            'heading' => 'Iugnay ang :label',
            'fields' => [
                'record_id' => [
                    'label' => 'Rekord',
                ],
            ],
            'actions' => [
                'associate' => [
                    'label' => 'Iugnay',
                ],
                'associate_another' => [
                    'label' => 'Iugnay at mag-ugnay pa',
                ],
            ],
        ],
        'notifications' => [
            'associated' => [
                'title' => 'Naiugnay na',
            ],
        ],
    ],
];
