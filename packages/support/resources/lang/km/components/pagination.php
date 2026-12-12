<?php

declare(strict_types=1);

return [

    'label' => 'ការរុករកទំព័រ',

    'overview' => '{1} បង្ហាញលទ្ធផល ១ |[2,*] បង្ហាញពី :first ដល់ :last នៃ :total លទ្ធផល',

    'fields' => [

        'records_per_page' => [

            'label' => 'ក្នុងមួយទំព័រ',

            'options' => [
                'all' => 'ទាំងអស់',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'ទីមួយ',
        ],

        'go_to_page' => [
            'label' => 'ទៅកាន់​ទំព័រ :page',
        ],

        'last' => [
            'label' => 'ចុងក្រោយ',
        ],

        'next' => [
            'label' => 'បន្ទាប់',
        ],

        'previous' => [
            'label' => 'មុន',
        ],

    ],

];
