<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => "Asosiy mazmunga o'tish",
    ],

    'actions' => [

        'billing' => [
            'label' => 'Obuna boshqaruvi',
        ],

        'logout' => [
            'label' => 'Chiqish',
        ],

        'open_database_notifications' => [
            'label' => 'Bildirishnomalarni ochish',
            'label_with_unread_count' => "{1} Bildirishnomalar, :count ta o'qilmagan bildirishnoma|[2,*] Bildirishnomalar, :count ta o'qilmagan bildirishnoma",
        ],

        'open_user_menu' => [
            'label' => 'Foydalanuvchi menyusi',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => "Yon panelni yig'ish",
            ],

            'expand' => [
                'label' => 'Yon panelni yoyish',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Mavzu',

            'dark' => [
                'label' => "To'q rejimni ishlatish",
            ],

            'light' => [
                'label' => 'Yorqin rejimni ishlatish',
            ],

            'system' => [
                'label' => 'Tizim rejimidan foydalanish',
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
            'label' => 'Tashkilotlarni qidirish',
            'placeholder' => 'Qidirish',
        ],

    ],

];
