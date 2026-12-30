<?php

declare(strict_types=1);

return [

    'title' => 'Röyxatdan ötiş',

    'heading' => 'Hisob qaydnomasini röyxatdan ötkazing',

    'actions' => [

        'login' => [
            'before' => 'yoki',
            'label' => 'öz hisob qaydnomangiz orqali kiring',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Elektron poçta manzili',
        ],

        'name' => [
            'label' => 'Ism',
        ],

        'password' => [
            'label' => 'Parol',
            'validation_attribute' => 'parol',
        ],

        'password_confirmation' => [
            'label' => 'Parolni tasdiqlaş',
        ],

        'actions' => [

            'register' => [
                'label' => 'Röyxatdan ötiş',
            ],

        ],

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Röyxatdan ötişga urinişlar juda köp',
            'body' => 'Iltimos, :seconds soniyadan keyin qayta urinib köring.',
        ],

    ],

];
