<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Անցնել բովանդակությանը',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Կառավարել բաժանորդագրությունը',
        ],

        'logout' => [
            'label' => 'Դուրս գալ',
        ],

        'open_database_notifications' => [
            'label' => 'Բացել ծանուցումները',
            'label_with_unread_count' => '{1} Ծանուցումներ, :count չկարդացված ծանուցում|[2,*] Ծանուցումներ, :count չկարդացված ծանուցում',
        ],

        'open_user_menu' => [
            'label' => 'Օգտագործողի ընտրացանկ',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Ծալել կողային վահանակը',
            ],

            'expand' => [
                'label' => 'Ընդարձակել կողային վահանակը',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Թեմա',

            'dark' => [
                'label' => 'Միացնել մուգ թեման',
            ],

            'light' => [
                'label' => 'Միացնել բաց թեման',
            ],

            'system' => [
                'label' => 'Միացնել համակարգի թեման',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Կողային նավիգացիա',
    ],

    'topbar' => [
        'label' => 'Վերին վահանակ',
    ],

    'avatar' => [
        'alt' => ':name-ի անձնանշանը',
    ],

    'logo' => [
        'alt' => ':name լոգոտիպ',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Կազմակերպության որոնում',
            'placeholder' => 'Որոնում',
        ],

    ],

];
