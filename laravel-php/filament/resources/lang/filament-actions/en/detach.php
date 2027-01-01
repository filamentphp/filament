<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Detach',
        'modal' => [
            'actions' => [
                'detach' => [
                    'label' => 'Detach',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'Record',
                ],
            ],
            'heading' => 'Detach :label',
        ],
        'notifications' => [
            'detached' => [
                'title' => 'Detached',
            ],
            'failed' => [
                'title' => 'The relationship could not be updated.',
            ],
            'not_related' => [
                'title' => 'This record is no longer related.',
            ],
        ],
    ],
];
