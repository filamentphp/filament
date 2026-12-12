<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'រំលងទៅកាន់មាតិកា',
    ],

    'actions' => [

        'billing' => [
            'label' => 'គ្រប់គ្រងការជាវ',
        ],

        'logout' => [
            'label' => 'ចាកចេញពីកម្មវិធីប្រព័ន្ធ',
        ],

        'open_database_notifications' => [
            'label' => 'ការជូនដំណឹង',
            'label_with_unread_count' => '{1} ការជូនដំណឹង, :count មិនទាន់អាន|[2,*] ការជូនដំណឹង, :count មិនទាន់អាន',
        ],

        'open_user_menu' => [
            'label' => 'ម៉ឺនុយអ្នកប្រើ',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'បង្រួមរបារចំហៀង',
            ],

            'expand' => [
                'label' => 'ពង្រីករបារចំហៀង',
            ],

        ],

        'theme_switcher' => [

            'label' => 'រចនាបទ',

            'dark' => [
                'label' => 'បើកដំណើរការរចនាបទងងឹត',
            ],

            'light' => [
                'label' => 'បើករចនាបទពន្លឺ',
            ],

            'system' => [
                'label' => 'បើករចនាបទប្រព័ន្ធ',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'ការរុករករបារចំហៀង',
    ],

    'topbar' => [
        'label' => 'របារខាងលើ',
    ],

    'avatar' => [
        'alt' => 'រូបតំណាងរបស់ :name',
    ],

    'logo' => [
        'alt' => 'និមិត្តសញ្ញា :name',
    ],

    'tenant_menu' => [
        'search_field' => [
            'label' => 'ស្វែងរក',
            'placeholder' => 'ស្វែងរក',
        ],
    ],

];
