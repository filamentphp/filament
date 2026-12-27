<?php

declare(strict_types=1);

return [

    'label' => 'Wyłącz',

    'modal' => [

        'heading' => 'Wyłącz aplikację uwierzytelniającą',

        'description' => 'Czy na pewno chcesz przestać używać aplikacji uwierzytelniającej? Wyłączenie jej usunie dodatkowe zabezpieczenie z Twojego konta.',

        'form' => [
            'password' => [
                'label' => 'Aktualne hasło',
                'validation_attribute' => 'aktualne hasło',
            ],

            'code' => [

                'label' => 'Wprowadź 6-cyfrowy kod z aplikacji uwierzytelniającej',

                'validation_attribute' => 'kod',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Użyj kodu odzyskiwania',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Wprowadzony kod jest nieprawidłowy.',

                    'rate_limited' => 'Zbyt wiele prób. Spróbuj ponownie później.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Lub wprowadź kod odzyskiwania',

                'validation_attribute' => 'kod odzyskiwania',

                'messages' => [

                    'invalid' => 'Wprowadzony kod odzyskiwania jest nieprawidłowy.',

                    'rate_limited' => 'Zbyt wiele prób. Spróbuj ponownie później.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Wyłącz aplikację uwierzytelniającą',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Aplikacja uwierzytelniająca została wyłączona',
        ],

    ],

];
