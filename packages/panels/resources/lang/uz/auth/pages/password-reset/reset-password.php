<?php

declare(strict_types=1);

return [

    'title' => 'Parolni qayta örnatiş',

    'heading' => 'Parolni qayta örnatiş',

    'form' => [

        'email' => [
            'label' => 'Elektron poçta manzili',
        ],

        'password' => [
            'label' => 'Parol',
            'validation_attribute' => 'parol',
        ],

        'password_confirmation' => [
            'label' => 'Parolni tasdiqlaş',
        ],

        'actions' => [

            'reset' => [
                'label' => 'Parolni qayta örnatiş',
            ],

        ],

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Urinişlar juda köp',
            'body' => 'Iltimos, :seconds soniyadan söng qayta urinib köring.',
        ],

    ],

];
