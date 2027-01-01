<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Attach',
        'modal' => [
            'actions' => [
                'attach' => [
                    'label' => 'Attach',
                ],
                'attach_another' => [
                    'label' => 'Attach & attach another',
                ],
            ],
            'fields' => [
                'record_id' => [
                    'label' => 'Record',
                ],
            ],
            'heading' => 'Attach :label',
        ],
        'notifications' => [
            'attached' => [
                'title' => 'Attached',
            ],
            'failed' => [
                'title' => 'The relationship could not be updated.',
            ],
        ],
    ],
];
