<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Ilakip',
        'modal' => [
            'heading' => 'Ilakip ang :label',
            'fields' => [
                'record_id' => [
                    'label' => 'Rekord',
                ],
            ],
            'actions' => [
                'attach' => [
                    'label' => 'Ilakip',
                ],
                'attach_another' => [
                    'label' => 'Ilakip at maglakip pa',
                ],
            ],
        ],
        'notifications' => [
            'attached' => [
                'title' => 'Nailakip na',
            ],
        ],
    ],
];
