<?php

declare(strict_types=1);

return [

    'label' => 'Öçirib qöyiş',

    'modal' => [

        'heading' => 'Autentifikatsiya ilovasini öçirib qöyiş',

        'description' => 'Autentifikatsiya ilovasidan foydalanişni töxtatmoqçimisiz? Uni öçirib qöysangiz, hisobingiz qöşimça himoyadan mahrum böladi.',

        'form' => [
            'password' => [
                'label' => 'Joriy parol',
                'validation_attribute' => 'joriy parol',
            ],

            'code' => [

                'label' => 'Autentifikatsiya ilovasidagi 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => 'Buning örniga tiklaş kodidan foydalaniş',
                    ],

                ],

                'messages' => [

                    'invalid' => 'Siz kiritgan kod notöğri.',

                    'rate_limited' => 'Urinişlar soni juda köp. Iltimos, keyinroq qayta urinib köring.',

                ],

            ],

            'recovery_code' => [

                'label' => 'Yoki tiklaş kodini kiriting',

                'validation_attribute' => 'tiklaş kodi',

                'messages' => [

                    'invalid' => 'Siz kiritgan tiklaş kodi notöğri.',

                    'rate_limited' => 'Urinişlar soni juda köp. Iltimos, keyinroq qayta urinib köring.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Autentifikatsiya ilovasini öçirib qöyiş',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Autentifikatsiya ilovasi öçirib qöyildi',
        ],

    ],

];
