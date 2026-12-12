<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Прескокни до содржината',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Управувај со претплата',
        ],

        'logout' => [
            'label' => 'Одјави се',
        ],

        'open_database_notifications' => [
            'label' => 'Известувања',
            'label_with_unread_count' => '{1} Известувања, :count непрочитано известување|[2,*] Известувања, :count непрочитани известувања',
        ],

        'open_user_menu' => [
            'label' => 'Корисничко мени',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Собери странична лента',
            ],

            'expand' => [
                'label' => 'Прошири странична лента',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Тема',

            'dark' => [
                'label' => 'Овозможи темна тема',
            ],

            'light' => [
                'label' => 'Овозможи светла тема',
            ],

            'system' => [
                'label' => 'Овозможи системска тема',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Навигација во страничната лента',
    ],

    'topbar' => [
        'label' => 'Горна лента',
    ],

    'avatar' => [
        'alt' => 'Аватар на :name',
    ],

    'logo' => [
        'alt' => ':name лого',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Пребарување на закупник',
            'placeholder' => 'Пребарај',
        ],

    ],

];
