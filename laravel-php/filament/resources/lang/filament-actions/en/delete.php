<?php

declare(strict_types=1);

return [
    'multiple' => [
        'label' => 'Delete selected',
        'modal' => [
            'actions' => [
                'delete' => [
                    'label' => 'Delete',
                ],
            ],
            'heading' => 'Delete selected :label',
        ],
        'notifications' => [
            'deleted' => [
                'title' => 'Deleted',
            ],
            'deleted_none' => [
                'missing_authorization_failure_message' => 'You don\'t have permission to delete :count.',
                'missing_processing_failure_message' => ':count could not be deleted.',
                'title' => 'Failed to delete.',
            ],
            'deleted_partial' => [
                'missing_authorization_failure_message' => 'You don\'t have permission to delete :count.',
                'missing_processing_failure_message' => ':count could not be deleted.',
                'title' => 'Deleted :count of :total.',
            ],
        ],
    ],
    'single' => [
        'failure' => 'The record could not be deleted.',
        'label' => 'Delete',
        'modal' => [
            'actions' => [
                'delete' => [
                    'label' => 'Delete',
                ],
            ],
            'heading' => 'Delete :label',
        ],
        'notifications' => [
            'deleted' => [
                'title' => 'Deleted',
            ],
        ],
    ],
];
