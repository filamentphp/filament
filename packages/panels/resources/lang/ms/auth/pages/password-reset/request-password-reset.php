<?php

declare(strict_types=1);

return [

    'title' => 'Menetapkan semula kata laluan anda',

    'heading' => 'Lupa kata laluan?',

    'actions' => [

        'login' => [
            'label' => 'kembali untuk log masuk',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Alamat emel',
        ],

        'actions' => [

            'request' => [
                'label' => 'Hantar emel',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'Jika akaun anda tidak wujud, anda tidak akan menerima emel.',
        ],

        'throttled' => [
            'title' => 'Terlalu banyak permintaan',
            'body' => 'Sila cuba lagi dalam :seconds saat.',
        ],

    ],

];
