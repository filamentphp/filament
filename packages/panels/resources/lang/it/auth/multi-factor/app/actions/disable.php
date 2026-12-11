<?php

declare(strict_types=1);

return [

    'label' => 'Disabilita',

    'modal' => [

        'heading' => 'Disabilita l\'app di autenticazione',

        'description' => 'Sei sicuro di voler smettere di utilizzare l\'app di autenticazione? Disabilitare questa opzione rimuoverà un ulteriore livello di sicurezza dal tuo account.',

        'form' => [
            'password' => [
                'label' => 'Password attuale',
                'validation_attribute' => 'password attuale',
            ],

            'code' => [

                'label' => 'Inserisci il codice di 6 cifre dall\'app di autenticazione',

                'validation_attribute' => 'code',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Utilizza un codice di recupero',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Il codice inserito non è valido.',

                    'rate_limited' => 'Hai effettuato troppi tentativi. Riprova più tardi.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Oppure, inserisci un codice di recupero',

                'validation_attribute' => 'recovery code',

                'messages' => [

                    'invalid' => 'Il codice di recupero inserito non è valido.',

                    'rate_limited' => 'Hai effettuato troppi tentativi. Riprova più tardi.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Disabilita l\'app di autenticazione',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'L\'app di autenticazione è stata disabilitata',
        ],

    ],

];
