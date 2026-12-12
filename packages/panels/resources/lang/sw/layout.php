<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Ruka hadi maudhui',
    ],

    'actions' => [
        'billing' => [
            'label' => 'Simamia usajili',
        ],

        'logout' => [
            'label' => 'Toka',
        ],

        'open_database_notifications' => [
            'label' => 'Fungua arifa',
            'label_with_unread_count' => '{1} Taarifa, :count haijasomwa|[2,*] Taarifa, :count hazijasomwa',
        ],

        'open_user_menu' => [
            'label' => 'Menyu ya Mtumiaji',
        ],

        'sidebar' => [
            'collapse' => [
                'label' => 'Kunja upau wa kando',
            ],

            'expand' => [
                'label' => 'Panua upau wa kando',
            ],
        ],

        'theme_switcher' => [
            'label' => 'Mandhari',

            'dark' => [
                'label' => 'Geuza hali ya giza',
            ],

            'light' => [
                'label' => 'Geuza hali ya mwanga',
            ],

            'system' => [
                'label' => 'Washa mandhari ya mfumo',
            ],
        ],
    ],

    'navigation' => [
        'label' => 'Urambazaji wa upau wa kando',
    ],

    'topbar' => [
        'label' => 'Upau wa juu',
    ],

    'avatar' => [
        'alt' => 'Taswira ya :name',
    ],

    'logo' => [
        'alt' => 'Nembo ya :name',
    ],

    'tenant_menu' => [
        'search_field' => [
            'label' => 'Utafutaji wa mpangaji',
            'placeholder' => 'Tafuta',
        ],
    ],

];
