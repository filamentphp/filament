<?php

declare(strict_types=1);

return [
    'label' => 'Export',
    'bulk_label' => 'Export selected',
    'modal' => [
        'heading' => 'Export :label',
        'form' => [
            'format' => ['label' => 'Format'],
            'columns' => [
                'label' => 'Columns',
                'actions' => [
                    'select_all' => ['label' => 'Select all'],
                    'deselect_all' => ['label' => 'Deselect all'],
                ],
                'form' => [
                    'is_enabled' => ['label' => 'Include :column'],
                    'label' => ['label' => ':column heading'],
                ],
            ],
        ],
        'actions' => ['export' => ['label' => 'Export']],
    ],
    'validation' => [
        'format' => 'Choose an available format.',
        'columns' => 'Select at least one column.',
    ],
    'notifications' => [
        'completed' => [
            'title' => 'Export completed',
            'body' => 'Rows exported: :count.',
        ],
        'failed' => ['title' => 'The export could not be started.'],
    ],
];
