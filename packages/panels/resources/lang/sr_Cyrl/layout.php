<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Пређи на садржај',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Управљај претплатом',
        ],

        'logout' => [
            'label' => 'Одјави се',
        ],

        'open_database_notifications' => [
            'label' => 'Отвори обавештења',
            'label_with_unread_count' => 'Обавештења, непрочитаних: :count',
        ],

        'open_user_menu' => [
            'label' => 'Кориснички мени',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Скупи бочну траку',
            ],

            'expand' => [
                'label' => 'Прошири бочну траку',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Тема',

            'dark' => [
                'label' => 'Омогући тамну тему',
            ],

            'light' => [
                'label' => 'Омогући светлу тему',
            ],

            'system' => [
                'label' => 'Омогући тему система',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Бочна навигација',
    ],

    'topbar' => [
        'label' => 'Горња трака',
    ],

    'avatar' => [
        'alt' => 'Аватар за :name',
    ],

    'logo' => [
        'alt' => ':name логотип',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Претрага закупаца',
            'placeholder' => 'Search',
        ],

    ],

];
