<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Pereiti prie turinio',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Tvarkyti prenumeratą',
        ],

        'logout' => [
            'label' => 'Atsijungti',
        ],

        'open_database_notifications' => [
            'label' => 'Atidaryti pranešimus',
            'label_with_unread_count' => 'Pranešimai, :count neperskaitytas pranešimas|Pranešimai, :count neperskaityti pranešimai|Pranešimai, :count neperskaitytų pranešimų',
        ],

        'open_user_menu' => [
            'label' => 'Naudotojo meniu',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Sutraukti šoninę juostą',
            ],

            'expand' => [
                'label' => 'Išskleisti šoninę juostą',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Tema',

            'dark' => [
                'label' => 'Perjungti tamsos režimą',
            ],

            'light' => [
                'label' => 'Perjungti šviesos režimą',
            ],

            'system' => [
                'label' => 'Perjungti sistemos režimą',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'Šoninės juostos navigacija',
    ],

    'topbar' => [
        'label' => 'Viršutinė juosta',
    ],

    'avatar' => [
        'alt' => ':name avataras',
    ],

    'logo' => [
        'alt' => ':name logotipas',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Nuomininko paieška',
            'placeholder' => 'Paieška',
        ],

    ],

];
