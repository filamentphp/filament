<?php

declare(strict_types=1);

return [
    'multiple' => [
        'label' => 'Restore selected',
        'modal' => [
            'actions' => [
                'restore' => [
                    'label' => 'Restore',
                ],
            ],
            'heading' => 'Restore selected :label',
        ],
        'notifications' => [
            'restored' => [
                'title' => 'Restored',
            ],
            'restored_none' => [
                'missing_authorization_failure_message' => 'You don\'t have permission to restore :count.',
                'missing_processing_failure_message' => ':count could not be restored.',
                'title' => 'Failed to restore.',
            ],
            'restored_partial' => [
                'missing_authorization_failure_message' => 'You don\'t have permission to restore :count.',
                'missing_processing_failure_message' => ':count could not be restored.',
                'title' => 'Restored :count of :total.',
            ],
        ],
    ],
    'single' => [
        'failure' => 'The record could not be restored.',
        'label' => 'Restore',
        'modal' => [
            'actions' => [
                'restore' => [
                    'label' => 'Restore',
                ],
            ],
            'heading' => 'Restore :label',
        ],
        'notifications' => [
            'restored' => [
                'title' => 'Restored',
            ],
        ],
    ],
];
