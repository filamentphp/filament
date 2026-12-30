<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Asosiy mazmunga ötiş',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Obuna boşqaruvi',
        ],

        'logout' => [
            'label' => 'Çiqiş',
        ],

        'open_database_notifications' => [
            'label' => 'Bildirişnomalarni oçiş',
            'label_with_unread_count' => '{1} Bildirişnomalar, :count ta öqilmagan bildirişnoma|[2,*] Bildirişnomalar, :count ta öqilmagan bildirişnoma',
        ],

        'open_user_menu' => [
            'label' => 'Foydalanuvçi menyusi',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Yon panelni yiğiş',
            ],

            'expand' => [
                'label' => 'Yon panelni yoyiş',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Mavzu',

            'dark' => [
                'label' => 'Töq rejimni işlatiş',
            ],

            'light' => [
                'label' => 'Yorqin rejimni işlatiş',
            ],

            'system' => [
                'label' => 'Tizim rejimidan foydalaniş',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'Yon panel navigatsiyasi',
    ],

    'topbar' => [
        'label' => 'Yuqori panel',
    ],

    'avatar' => [
        'alt' => ':name avatari',
    ],

    'logo' => [
        'alt' => ':name logotipi',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Taşkilotlarni qidiriş',
            'placeholder' => 'Qidiriş',
        ],

    ],

];
