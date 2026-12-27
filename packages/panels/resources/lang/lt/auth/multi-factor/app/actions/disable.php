<?php

declare(strict_types=1);

return [

    'label' => 'Išjungti',

    'modal' => [

        'heading' => 'Išjungti autentifikavimo programą',

        'description' => 'Ar tikrai norite sustabdyti autentifikavimo programos naudojimą? Išjungus šią funkciją, jūsų paskyrai bus pašalintas papildomas saugos lygis.',

        'form' => [
            'password' => [
                'label' => 'Dabartinis slaptažodis',
                'validation_attribute' => 'dabartinis slaptažodis',
            ],

            'code' => [

                'label' => 'Įveskite 6 skaitmenų kodą iš autentifikavimo programos',

                'validation_attribute' => 'kodas',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Naudoti atsarginį kodą',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Įvestas kodas yra neteisingas.',

                    'rate_limited' => 'Per daug bandymų. Pabandykite vėliau.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Arba įveskite atsarginį kodą',

                'validation_attribute' => 'atsarginis kodas',

                'messages' => [

                    'invalid' => 'Įvestas atsarginis kodas yra neteisingas.',

                    'rate_limited' => 'Per daug bandymų. Pabandykite vėliau.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Išjungti autentifikavimo programą',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Autentifikavimo programa išjungta',
        ],

    ],

];
