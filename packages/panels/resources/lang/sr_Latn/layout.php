<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Pređi na sadržaj',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Upravljaj pretplatom',
        ],

        'logout' => [
            'label' => 'Odjavi se',
        ],

        'open_database_notifications' => [
            'label' => 'Otvori obaveštenja',
            'label_with_unread_count' => 'Obaveštenja, nepročitanih: :count',
        ],

        'open_user_menu' => [
            'label' => 'Korisnički meni',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Skupi bočnu traku',
            ],

            'expand' => [
                'label' => 'Proširi bočnu traku',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Tema',

            'dark' => [
                'label' => 'Omogući tamnu temu',
            ],

            'light' => [
                'label' => 'Omogući svetlu temu',
            ],

            'system' => [
                'label' => 'Omogući temu sistema',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Bočna navigacija',
    ],

    'topbar' => [
        'label' => 'Gornja traka',
    ],

    'avatar' => [
        'alt' => 'Avatar za :name',
    ],

    'logo' => [
        'alt' => ':name logotip',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Pretraga zakupaca',
            'placeholder' => 'Search',
        ],

    ],

];
