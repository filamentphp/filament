<?php

declare(strict_types=1);

return [

    'title' => 'Parolni qayta örnatiş',

    'heading' => 'Parolni unutdingizmi?',

    'actions' => [

        'login' => [
            'label' => 'Kiriş sahifasiga qaytiş',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Elektron poçta manzili',
        ],

        'actions' => [

            'request' => [
                'label' => 'Xabar yuboriş',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'Agar hisobingiz mavjud bölmasa, sizga xat kelmaydi.',
        ],

        'throttled' => [
            'title' => 'Urinişlar soni juda köp',
            'body' => 'Iltimos, :seconds soniyadan keyin qayta urinib köring.',
        ],

    ],

];
