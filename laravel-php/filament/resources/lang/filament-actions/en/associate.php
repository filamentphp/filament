<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Associate',
        'modal' => [
            'actions' => [
                'associate' => [
                    'label' => 'Associate',
                ],
                'associate_another' => [
                    'label' => 'Associate & associate another',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'Record',
                ],
            ],
            'heading' => 'Associate :label',
        ],
        'notifications' => [
            'associated' => [
                'title' => 'Associated',
            ],
            'failed' => [
                'title' => 'The relationship could not be updated.',
            ],
        ],
    ],
];
