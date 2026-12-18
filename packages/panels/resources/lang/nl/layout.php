<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Naar inhoud gaan',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Abonnement beheren',
        ],

        'logout' => [
            'label' => 'Uitloggen',
        ],

        'open_database_notifications' => [
            'label' => 'Meldingen openen',
            'label_with_unread_count' => '{1} Meldingen, :count ongelezen melding|[2,*] Meldingen, :count ongelezen meldingen',
        ],

        'open_user_menu' => [
            'label' => 'Gebruikersmenu',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Zijbalk inklappen',
            ],

            'expand' => [
                'label' => 'Zijbalk uitklappen',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Thema',

            'dark' => [
                'label' => 'Donker thema inschakelen',
            ],

            'light' => [
                'label' => 'Licht thema inschakelen',
            ],

            'system' => [
                'label' => 'Systeemthema inschakelen',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Zijbalknavigatie',
    ],

    'topbar' => [
        'label' => 'Bovenbalk',
    ],

    'avatar' => [
        'alt' => 'Avatar van :name',
    ],

    'logo' => [
        'alt' => ':name logo',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Tenant zoeken',
            'placeholder' => 'Zoeken',
        ],

    ],

];
