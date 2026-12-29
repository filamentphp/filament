<?php

declare(strict_types=1);

return [

    'title' => 'Obnovte svoje heslo',

    'heading' => 'Zabudli ste svoje heslo?',

    'actions' => [

        'login' => [
            'label' => 'späť na prihlásenie',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'E-mailová adresa',
        ],

        'actions' => [

            'request' => [
                'label' => 'Odoslať odkaz na obnovenie hesla',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'Ak Váš účet neexistuje, e-mail nedostanete.',
        ],

        'throttled' => [
            'title' => 'Príliš veľa požiadaviek',
            'body' => 'Skúste to prosím znova o :seconds s.',
        ],

    ],

];
