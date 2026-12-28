<?php

declare(strict_types=1);

return [

    'title' => 'Obnovte svoje heslo',

    'heading' => 'Obnovte svoje heslo',

    'form' => [

        'email' => [
            'label' => 'E-mailová adresa',
        ],

        'password' => [
            'label' => 'Heslo',
            'validation_attribute' => 'heslo',
        ],

        'password_confirmation' => [
            'label' => 'Potvrdenie hesla',
        ],

        'actions' => [

            'reset' => [
                'label' => 'Obnoviť heslo',
            ],

        ],

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Príliš veľa pokusov',
            'body' => 'Skúste to prosím znova o :seconds s.',
        ],

    ],

];
