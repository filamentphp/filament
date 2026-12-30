<?php

declare(strict_types=1);

return [

    'label' => 'Hisob qaydnomasi',

    'form' => [

        'email' => [
            'label' => 'Elektron poçta manzili',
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
            'validation_attribute' => 'parol tasdiği',
        ],

        'current_password' => [
            'label' => 'Joriy parol',
            'below_content' => 'Xavfsizlik uçun davom etişdan oldin parolingizni tasdiqlang.',
            'validation_attribute' => 'joriy parol',
        ],

        'actions' => [

            'save' => [
                'label' => 'Özgarişlarni saqlaş',
            ],

        ],

    ],

    'multi_factor_authentication' => [
        'label' => 'Ikki bosqiçli autentifikatsiya (2FA)',
    ],

    'notifications' => [

        'email_change_verification_sent' => [
            'title' => 'Elektron poçta manzilini özgartiriş sörovi yuborildi',
            'body' => 'Elektron poçta manzilingizni özgartiriş sörovi :email manziliga yuborildi. Özgarişni tasdiqlaş uçun poçtangizni tekşiring.',
        ],

        'saved' => [
            'title' => 'Saqlandi',
        ],

        'throttled' => [
            'title' => 'Urinişlar soni juda köp. Iltimos, :seconds soniyadan keyin qayta urinib köring.',
            'body' => 'Iltimos, :seconds soniyadan keyin qayta urinib köring.',
        ],

    ],

    'actions' => [

        'cancel' => [
            'label' => 'Qaytiş',
        ],

    ],

];
