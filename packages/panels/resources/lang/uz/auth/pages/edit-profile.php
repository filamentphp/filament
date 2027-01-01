<?php

declare(strict_types=1);

return [

    'label' => 'Hisob qaydnomasi',

    'form' => [

        'email' => [
            'label' => 'Elektron pochta manzili',
        ],

        'name' => [
            'label' => 'Ism',
        ],

        'password' => [
            'label' => 'Yangi parol',
            'validation_attribute' => 'parol',
        ],

        'password_confirmation' => [
            'label' => 'Yangi parolni tasdiqlang',
            'validation_attribute' => "parol tasdig'i",
        ],

        'current_password' => [
            'label' => 'Joriy parol',
            'below_content' => 'Xavfsizlik uchun davom etishdan oldin parolingizni tasdiqlang.',
            'validation_attribute' => 'joriy parol',
        ],

        'actions' => [

            'save' => [
                'label' => "O'zgarishlarni saqlash",
            ],

        ],

    ],

    'multi_factor_authentication' => [
        'label' => 'Ikki bosqichli autentifikatsiya (2FA)',
    ],

    'notifications' => [

        'email_change_verification_sent' => [
            'title' => "Elektron pochta manzilini o'zgartirish so'rovi yuborildi",
            'body' => "Elektron pochta manzilingizni o'zgartirish so'rovi :email manziliga yuborildi. O'zgarishni tasdiqlash uchun pochtangizni tekshiring.",
        ],

        'saved' => [
            'title' => 'Saqlandi',
        ],

        'throttled' => [
            'title' => "Urinishlar soni juda ko'p. Iltimos, :seconds soniyadan keyin qayta urinib ko'ring.",
            'body' => "Iltimos, :seconds soniyadan keyin qayta urinib ko'ring.",
        ],

    ],

    'actions' => [

        'cancel' => [
            'label' => 'Qaytish',
        ],

    ],

];
