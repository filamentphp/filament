<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Przejdź do treści',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Zarządzaj subskrypcją',
        ],

        'logout' => [
            'label' => 'Wyloguj się',
        ],

        'open_database_notifications' => [
            'label' => 'Otwórz powiadomienia',
            'label_with_unread_count' => 'Powiadomienie, :count nieprzeczytane|Powiadomienia, :count nieprzeczytane|Powiadomienia, :count nieprzeczytanych',
        ],

        'open_user_menu' => [
            'label' => 'Menu użytkownika',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Zwiń pasek boczny',
            ],

            'expand' => [
                'label' => 'Rozwiń pasek boczny',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Motyw',

            'dark' => [
                'label' => 'Tryb ciemny',
            ],

            'light' => [
                'label' => 'Tryb jasny',
            ],

            'system' => [
                'label' => 'Tryb systemowy',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'Nawigacja w pasku bocznym',
    ],

    'topbar' => [
        'label' => 'Górny pasek',
    ],

    'avatar' => [
        'alt' => 'Awatar :name',
    ],

    'logo' => [
        'alt' => 'Logo :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Wyszukiwanie najemcy',
            'placeholder' => 'Szukaj',
        ],

    ],

];
