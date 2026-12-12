<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'ជួរឈរ',

        'actions' => [
            'apply' => [
                'label' => 'អនុវត្ត',
            ],
            'reorder' => [
                'label' => 'តម្រៀបជួរឈរឡើងវិញ',
            ],
            'reset' => [
                'label' => 'កំណត់ឡើងវិញ',
            ],
        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'សកម្មភាព|សកម្មភាព',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'បាទ',
                'false' => 'ទេ',
            ],

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'បង្ហាញ :count តិច',
                'expand_list' => 'បង្ហាញ :count ច្រើនទៀត',
            ],

            'more_list_items' => 'និង :count ច្រើនទៀត',

        ],

        'select' => [
            'loading_message' => 'កំពុងដំណើរការ...',
            'no_options_message' => 'គ្មានជម្រើស.',
            'no_search_results_message' => 'រកមិនឃើញទិន្នន័យ.',
            'placeholder' => 'ជ្រើសរើស',
            'searching_message' => 'កំពុងស្វែងរក...',
            'search_prompt' => 'វាយបញ្ចូលដើម្បីស្វែងរក...',
        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'ជ្រើសរើស/ដកការជ្រើសរើសធាតុទាំងអស់សម្រាប់សកម្មភាពជាដុំ។',
        ],

        'bulk_select_record' => [
            'label' => 'ជ្រើសរើស/ដកការជ្រើសរើសធាតុ :key សម្រាប់សកម្មភាពជាដុំ។',
        ],

        'bulk_select_group' => [
            'label' => 'ជ្រើសរើស/ដកការជ្រើសរើសក្រុម :title សម្រាប់សកម្មភាពជាដុំ។',
        ],

        'search' => [
            'label' => 'ស្វែងរក',
            'placeholder' => 'ស្វែងរក',
            'indicator' => 'ស្វែងរក',
        ],

    ],

    'summary' => [

        'heading' => 'សង្ខេប',

        'subheadings' => [
            'all' => 'ទាំងអស់ :label',
            'group' => ':group សង្ខេប',
            'page' => 'ទំព័រនេះ',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'មធ្យម',
            ],

            'count' => [
                'label' => 'រាប់',
            ],

            'sum' => [
                'label' => 'បូក',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'បញ្ចប់​ការ​រៀបចំ​កំណត់ត្រា​ឡើងវិញ',
        ],

        'enable_reordering' => [
            'label' => 'តម្រៀបកំណត់ត្រាឡើងវិញ',
        ],

        'reorder_record' => [
            'label' => 'តម្រៀបធាតុ :key ឡើងវិញ',
        ],

        'filter' => [
            'label' => 'តម្រង',
        ],

        'group' => [
            'label' => 'ក្រុម',
        ],

        'open_bulk_actions' => [
            'label' => 'សកម្មភាពជាដុំ',
        ],

        'column_manager' => [
            'label' => 'បិទ/បើកជួរឈរ',
        ],

        'toggle_record_content' => [
            'label' => 'ពង្រីក/បង្រួមធាតុ :key',
        ],

    ],

    'empty' => [

        'heading' => 'គ្មាន​​ :model',

        'description' => 'បង្កើត​ :model មួយដើម្បីចាប់ផ្តើម។',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'អនុវត្តតម្រង',
            ],

            'remove' => [
                'label' => 'យកតម្រងចេញ',
            ],

            'remove_all' => [
                'label' => 'លុបចោលតម្រងទាំងអស់',
                'tooltip' => 'លុបចោលតម្រងទាំងអស់',
            ],

            'reset' => [
                'label' => 'កំណត់ឡើងវិញ',
            ],

        ],

        'heading' => 'តម្រង',

        'indicator' => 'តម្រងសកម្ម',

        'multi_select' => [
            'placeholder' => 'ទាំងអស់',
        ],

        'select' => [
            'placeholder' => 'ទាំងអស់',
            'relationship' => [
                'empty_option_label' => 'គ្មាន',
            ],
        ],

        'trashed' => [

            'label' => 'កំណត់ត្រាដែលបានលុប',

            'only_trashed' => 'មានតែកំណត់ត្រាដែលបានលុបប៉ុណ្ណោះ។',

            'with_trashed' => 'ជាមួយនឹងកំណត់ត្រាដែលបានលុប',

            'without_trashed' => 'ដោយគ្មានកំណត់ត្រាដែលបានលុប',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'ដាក់ជាក្រុមដោយ',
            ],

            'direction' => [

                'label' => 'ទិសដៅក្រុម',

                'options' => [
                    'asc' => 'ឡើង',
                    'desc' => 'ចុះ',
                ],

            ],

        ],

    ],

    'loading' => 'កំពុងផ្ទុក...',

    'reorder_indicator' => 'អូស និងទម្លាក់កំណត់ត្រាតាមលំដាប់លំដោយ.',

    'result_count' => '{0} គ្មានលទ្ធផល|{1} លទ្ធផល :count|[2,*] លទ្ធផល :count',

    'selection_indicator' => [

        'selected_count' => 'បានជ្រើសរើស 1 កំណត់ត្រា|បានជ្រើសរើស :count កំណត់ត្រា',

        'actions' => [

            'select_all' => [
                'label' => 'ជ្រើសរើសទាំងអស់៖ :count',
            ],

            'deselect_all' => [
                'label' => 'ដកការជ្រើសរើសទាំងអស់',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'តម្រៀបតាម',
            ],

            'direction' => [

                'label' => 'តម្រៀបទិសដៅ',

                'options' => [
                    'asc' => 'ឡើង',
                    'desc' => 'ចុះ',
                ],

            ],

        ],

    ],

    'default_model_label' => 'ទិន្នន័យ',

];
