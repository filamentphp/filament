<?php

declare(strict_types=1);

return [

    'label' => "O'chirib qo'yish",

    'modal' => [

        'heading' => "Autentifikatsiya ilovasini o'chirib qo'yish",

        'description' => "Autentifikatsiya ilovasidan foydalanishni to'xtatmoqchimisiz? Uni o'chirib qo'ysangiz, hisobingiz qo'shimcha himoyadan mahrum bo'ladi.",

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
                        'label' => "Buning o'rniga tiklash kodidan foydalanish",
                    ],

                ],

                'messages' => [

                    'invalid' => "Siz kiritgan kod noto'g'ri.",

                    'rate_limited' => "Urinishlar soni juda ko'p. Iltimos, keyinroq qayta urinib ko'ring.",

                ],

            ],

            'recovery_code' => [

                'label' => 'Yoki tiklash kodini kiriting',

                'validation_attribute' => 'tiklash kodi',

                'messages' => [

                    'invalid' => "Siz kiritgan tiklash kodi noto'g'ri.",

                    'rate_limited' => "Urinishlar soni juda ko'p. Iltimos, keyinroq qayta urinib ko'ring.",

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => "Autentifikatsiya ilovasini o'chirib qo'yish",
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => "Autentifikatsiya ilovasi o'chirib qo'yildi",
        ],

    ],

];
