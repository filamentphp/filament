<?php

declare(strict_types=1);

return [
    'actions' => [
        'check' => [
            'checking' => 'Checking…',
            'label' => 'Check status',
        ],
    ],
    'notifications' => [
        'accepted' => [
            'body' => 'The action finishes in the background.',
            'title' => 'Accepted',
        ],
        'unavailable' => [
            'body' => 'Try again later.',
            'title' => 'Unable to check the status',
        ],
    ],
    'outcomes' => [
        'accepted' => [
            'body' => 'Check again later.',
            'title' => 'Still processing',
        ],
        'failure' => [
            'body' => 'The action did not complete.',
            'title' => 'Failed',
        ],
        'partialSuccess' => [
            'body' => 'Check the result before continuing.',
            'title' => 'Completed in part',
        ],
        'success' => [
            'body' => 'Reload the page to see the changes.',
            'title' => 'Completed',
        ],
        'unknown' => [
            'body' => 'Check the result before continuing.',
            'title' => 'Outcome unknown',
        ],
    ],
];
