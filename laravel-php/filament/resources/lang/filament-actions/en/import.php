<?php

declare(strict_types=1);

return [
    'label' => 'Import',
    'modal' => [
        'heading' => 'Import :label',
        'form' => [
            'file' => ['label' => 'CSV file', 'placeholder' => 'Upload a CSV file'],
            'columns' => ['label' => 'Match columns', 'placeholder' => 'Select a column'],
        ],
        'actions' => [
            'download_example' => ['label' => 'Download example CSV'],
            'import' => ['label' => 'Import'],
        ],
    ],
    'validation' => [
        'file' => 'Upload a UTF-8 CSV file with unique column headings and at least one data row.',
        'columns' => 'Match at least one column from the uploaded file.',
        'mapping' => 'Select a column from the uploaded file.',
    ],
    'notifications' => [
        'started' => ['title' => 'Import started'],
        'completed' => [
            'title' => 'Import completed',
            'body' => 'Rows imported: :count.',
            'failed' => 'Failed: :count.',
            'skipped' => 'Skipped: :count.',
            'actions' => ['download_failed_rows_csv' => ['label' => 'Download failed rows (CSV)']],
        ],
    ],
    'example_csv' => ['file_name' => 'example.csv'],
    'failure_csv' => [
        'file_name' => 'failed-rows.csv',
        'error_header' => 'error',
        'system_error' => 'The row could not be saved.',
        'denied' => 'You do not have permission to import this row.',
        'invalid_value' => 'The :attribute value is invalid.',
        'relationship' => 'No matching record was found for :attribute.',
        'column_mapping_required_for_new_record' => 'Match the :attribute column to create a new record.',
    ],
];
