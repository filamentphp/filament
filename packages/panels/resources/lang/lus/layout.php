<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'A chhûng thu-ah kal rawh',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Manage subscription',
        ],

        'logout' => [
            'label' => 'Sign out',
        ],

        'open_database_notifications' => [
            'label' => 'Hriattîrna',
            'label_with_unread_count' => '{1} Hriattîrna, chhiar loh :count|[2,*] Hriattîrna, chhiar loh :count',
        ],

        'open_user_menu' => [
            'label' => 'User menu',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Sidebar kharna',
            ],

            'expand' => [
                'label' => 'Sidebar hawnna',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Theme',

            'dark' => [
                'label' => 'Theme dum hmanna',
            ],

            'light' => [
                'label' => 'Theme êng hmanna',
            ],

            'system' => [
                'label' => 'System theme hmanna',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'Sidebar navigation',
    ],

    'topbar' => [
        'label' => 'Topbar',
    ],

    'avatar' => [
        'alt' => 'Avatar of :name',
    ],

    'logo' => [
        'alt' => ':name logo',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Tenant zawnna',
            'placeholder' => 'Zawnna',
        ],

    ],

];
