<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Dissociate',
        'modal' => [
            'actions' => [
                'dissociate' => [
                    'label' => 'Dissociate',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'Record',
                ],
            ],
            'heading' => 'Dissociate :label',
        ],
        'notifications' => [
            'dissociated' => [
                'title' => 'Dissociated',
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
