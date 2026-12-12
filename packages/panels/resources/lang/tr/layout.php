<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'İçeriğe atla',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Aboneliği yönet',
        ],

        'logout' => [
            'label' => 'Oturumu kapat',
        ],

        'open_database_notifications' => [
            'label' => 'Bildirimleri aç',
            'label_with_unread_count' => '{1} Bildirimler, :count okunmamış bildirim|[2,*] Bildirimler, :count okunmamış bildirim',
        ],

        'open_user_menu' => [
            'label' => 'Kullanıcı menüsü',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Kenar çubuğunu daralt',
            ],

            'expand' => [
                'label' => 'Kenar çubuğunu genişlet',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Tema',

            'dark' => [
                'label' => 'Koyu tema',
            ],

            'light' => [
                'label' => 'Açık tema',
            ],

            'system' => [
                'label' => 'Sistem varsayılanı',
            ],

        ],

    ],

    'avatar' => [
        'alt' => ':name avatarı',
    ],

    'logo' => [
        'alt' => ':name logo',
    ],

    'navigation' => [
        'label' => 'Yan menü',
    ],

    'topbar' => [
        'label' => 'Üst çubuk',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Kiracı araması',
            'placeholder' => 'Ara',
        ],

    ],

];
