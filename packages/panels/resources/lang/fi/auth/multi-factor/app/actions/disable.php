<?php

declare(strict_types=1);

return [

    'label' => 'Pois päältä',

    'modal' => [

        'heading' => 'Ota todennussovellus pois käytöstä',

        'description' => 'Oletko varma että haluat lopettaa todennussovelluksen käytön? Sen ottaminen pois päältä heikentää tilisi turvallisuutta.',

        'form' => [
            'password' => [
                'label' => 'Nykyinen salasana',
                'validation_attribute' => 'nykyinen salasana',
            ],

            'code' => [

                'label' => 'Syötä todennussovelluksen antama koodi',

                'validation_attribute' => 'koodi',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Käytä palautuskoodia',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Annettu koodi on väärin.',

                    'rate_limited' => 'Liian monta yritystä. Yritä myöhemmin uudelleen.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Tai, anna palautuskoodi',

                'validation_attribute' => 'palautuskoodi',

                'messages' => [

                    'invalid' => 'Annettu palautuskoodi on väärin.',

                    'rate_limited' => 'Liian monta yritystä. Yritä myöhemmin uudelleen.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Ota todennussovellus pois käytöstä',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Todennussovellus on otettu pois käytöstä',
        ],

    ],

];
