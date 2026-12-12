<?php

declare(strict_types=1);

return [

    'label' => 'Stäng av',

    'modal' => [

        'heading' => 'Inaktivera autentiseringsapp',

        'description' => 'Är du säker på att du vill sluta använda autentiseringsappen? Att inaktivera detta tar bort ett extra säkerhetsskikt från ditt konto.',

        'form' => [
            'password' => [
                'label' => 'Nuvarande lösenord',
                'validation_attribute' => 'nuvarande lösenord',
            ],

            'code' => [

                'label' => 'Ange den 6-siffriga koden från autentiseringsappen',

                'validation_attribute' => 'kod',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Använd en återställningskod istället',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Koden du angav är ogiltig.',

                    'rate_limited' => 'För många försök inom begränsad tidsintervall. Vänligen försök igen senare.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Eller, ange en återställningskod',

                'validation_attribute' => 'återställningskod',

                'messages' => [

                    'invalid' => 'Återställningskoden du angav är ogiltig.',

                    'rate_limited' => 'För många försök inom begränsad tidsintervall. Vänligen försök igen senare.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Inaktivera autentiseringsapp',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Autentiseringsapp har inaktiverats',
        ],

    ],

];
