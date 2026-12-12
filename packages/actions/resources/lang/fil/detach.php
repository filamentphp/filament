<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Tanggalin ang pagkakalakip',
        'modal' => [
            'heading' => 'Tanggalin ang pagkakalakip ng :label',
            'actions' => [
                'detach' => [
                    'label' => 'Tanggalin ang pagkakalakip',
                ],
            ],
        ],
        'notifications' => [
            'detached' => [
                'title' => 'Natanggal na ang pagkakalakip',
            ],
        ],
    ],
    'multiple' => [
        'label' => 'Tanggalin ang pagkakalakip ng mga napili',
        'modal' => [
            'heading' => 'Tanggalin ang pagkakalakip ng mga napiling :label',
            'actions' => [
                'detach' => [
                    'label' => 'Tanggalin ang pagkakalakip',
                ],
            ],
        ],
        'notifications' => [
            'detached' => [
                'title' => 'Natanggal na ang pagkakalakip',
            ],
        ],
    ],
];
