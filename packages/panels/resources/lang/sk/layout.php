<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Preskočiť na obsah',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Spravovať predplatné',
        ],

        'logout' => [
            'label' => 'Odhlásiť sa',
        ],

        'open_database_notifications' => [
            'label' => 'Zobraziť notifikácie',
            'label_with_unread_count' => '{1} Notifikácie, :count neprečítaná notifikácia|[2,4] Notifikácie, :count neprečítané notifikácie|[0,*] Notifikácie, :count neprečítaných notifikácií',
        ],

        'open_user_menu' => [
            'label' => 'Používateľské menu',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Schovať bočný panel',
            ],

            'expand' => [
                'label' => 'Otvoriť bočný panel',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Téma',

            'dark' => [
                'label' => 'Zapnúť tmavý režim',
            ],

            'light' => [
                'label' => 'Zapnúť svetlý režim',
            ],

            'system' => [
                'label' => 'Zapnúť systémový režim',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'Bočná navigácia',
    ],

    'topbar' => [
        'label' => 'Horný panel',
    ],

    'avatar' => [
        'alt' => 'Profilový obrázok pre :name',
    ],

    'logo' => [
        'alt' => ':name logo',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Vyhľadávanie nájomcu',
            'placeholder' => 'Hľadať',
        ],

    ],

];
