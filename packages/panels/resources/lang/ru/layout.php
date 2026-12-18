<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Перейти к содержимому',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Управление подпиской',
        ],

        'logout' => [
            'label' => 'Выйти',
        ],

        'open_database_notifications' => [
            'label' => 'Открыть уведомления',
            'label_with_unread_count' => '{1} Уведомления, :count непрочитанное уведомление|[2,*] Уведомления, непрочитанных: :count',
        ],

        'open_user_menu' => [
            'label' => 'Меню пользователя',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Свернуть боковую панель',
            ],

            'expand' => [
                'label' => 'Раскрыть боковую панель',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Тема',

            'dark' => [
                'label' => 'Включить темный режим',
            ],

            'light' => [
                'label' => 'Включить светлый режим',
            ],

            'system' => [
                'label' => 'Включить системный режим',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Навигация на боковой панели',
    ],

    'topbar' => [
        'label' => 'Верхняя панель',
    ],

    'avatar' => [
        'alt' => 'Аватар :name',
    ],

    'logo' => [
        'alt' => 'Логотип :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Поиск',
            'placeholder' => 'Поиск',
        ],

    ],

];
