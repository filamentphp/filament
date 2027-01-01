<?php

declare(strict_types=1);

return [
    'single' => [
        'label' => 'Edit',
        'modal' => [
            'actions' => [
                'save' => [
                    'label' => 'Save changes',
                ],
            ],
            'heading' => 'Edit :label',
        ],
        'notifications' => [
            'failed' => [
                'title' => 'The record could not be saved.',
            ],
            'saved' => [
                'title' => 'Saved',
            ],
        ],
        'unavailable' => 'This record is no longer available.',
    ],
];
