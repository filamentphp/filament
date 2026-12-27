<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Aller au contenu',
    ],

    'actions' => [

        'billing' => [
            'label' => "Gérer l'abonnement",
        ],

        'logout' => [
            'label' => 'Déconnexion',
        ],

        'open_database_notifications' => [
            'label' => 'Ouvrir les notifications',
            'label_with_unread_count' => '{1} Notifications, :count notification non lue|[2,*] Notifications, :count notifications non lues',
        ],

        'open_user_menu' => [
            'label' => 'Menu utilisateur',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Réduire la barre latérale',
            ],

            'expand' => [
                'label' => 'Agrandir la barre latérale',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Thème',

            'dark' => [
                'label' => 'Activer le mode sombre',
            ],

            'light' => [
                'label' => 'Désactiver le mode sombre',
            ],

            'system' => [
                'label' => 'Activer le thème système',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Navigation latérale',
    ],

    'topbar' => [
        'label' => 'Barre supérieure',
    ],

    'avatar' => [
        'alt' => 'Avatar de :name',
    ],

    'logo' => [
        'alt' => 'Logo de :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Recherche de tenant',
            'placeholder' => 'Rechercher',
        ],

    ],

];
