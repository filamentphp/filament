<?php

declare(strict_types=1);

return [

    'title' => "Parolni qayta o'rnatish",

    'heading' => 'Parolni unutdingizmi?',

    'actions' => [

        'login' => [
            'label' => 'Kirish sahifasiga qaytish',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Elektron pochta manzili',
        ],

        'actions' => [

            'request' => [
                'label' => 'Xabar yuborish',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => "Agar hisobingiz mavjud bo'lmasa, sizga xat kelmaydi.",
        ],

        'throttled' => [
            'title' => "Urinishlar soni juda ko'p",
            'body' => "Iltimos, :seconds soniyadan keyin qayta urinib ko'ring.",
        ],

    ],

];
