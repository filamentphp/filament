<?php

declare(strict_types=1);

return [
    'actions' => [
        'go_to_page' => [
            'label' => 'Go to page :page',
        ],
        'next' => [
            'label' => 'Next',
        ],
        'previous' => [
            'label' => 'Previous',
        ],
    ],
    'fields' => [
        'records_per_page' => [
            'label' => 'Per page',
        ],
    ],
    'label' => 'Pagination',
    'overview' => 'Showing :first to :last of :total result|Showing :first to :last of :total results',
    'page_count' => 'Page :page of :pageCount',
    'total' => ':total result|:total results',
];
