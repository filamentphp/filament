<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Перейти до вмісту',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Керувати підпискою',
        ],

        'logout' => [
            'label' => 'Вийти',
        ],

        'open_database_notifications' => [
            'label' => 'Сповіщення',
            'label_with_unread_count' => 'Сповіщення, :count непрочитане|Сповіщення, :count непрочитані|Сповіщення, :count непрочитаних',
        ],

        'open_user_menu' => [
            'label' => 'Меню користувача',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Згорнути бічну панель',
            ],

            'expand' => [
                'label' => 'Розгорнути бічну панель',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Тема',

            'dark' => [
                'label' => 'Увімкнути темну тему',
            ],

            'light' => [
                'label' => 'Увімкнути світлу тему',
            ],

            'system' => [
                'label' => 'Використовувати системну тему',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Бічна навігація',
    ],

    'topbar' => [
        'label' => 'Верхня панель',
    ],

    'avatar' => [
        'alt' => 'Аватар :name',
    ],

    'logo' => [
        'alt' => 'Логотип :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Пошук орендарів',
            'placeholder' => 'Пошук',
        ],

    ],

];
