<?php

declare(strict_types=1);

return [

    'title' => 'Registrácia',

    'heading' => 'Registrujte sa',

    'actions' => [

        'login' => [
            'before' => 'alebo',
            'label' => 'sa prihláste do svojho účtu',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'E-mailová adresa',
        ],

        'name' => [
            'label' => 'Meno',
        ],

        'password' => [
            'label' => 'Heslo',
            'validation_attribute' => 'heslo',
        ],

        'password_confirmation' => [
            'label' => 'Potvrdenie hesla',
        ],

        'actions' => [

            'register' => [
                'label' => 'Zaregistrovať sa',
            ],

        ],

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Príliš veľa pokusov o registráciu',
            'body' => 'Skúste to prosím znova o :seconds s.',
        ],

    ],

];
