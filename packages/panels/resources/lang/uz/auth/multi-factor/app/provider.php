<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'Autentifikatsiya ilovasi',

            'below_content' => 'Kirishni tasdiqlash uchun vaqtinchalik kod yaratadigan xavfsiz ilovadan foydalaning.',

            'messages' => [
                'enabled' => 'Yoqilgan',
                'disabled' => "O'chirilgan",
            ],

        ],

    ],

    'login_form' => [

        'label' => 'Autentifikatsiya ilovangizdagi koddan foydalaning',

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

            ],

        ],

        'recovery_code' => [

            'label' => 'Yoki tiklash kodini kiriting',

            'validation_attribute' => 'tiklash kodi',

            'messages' => [

                'invalid' => "Siz kiritgan tiklash kodi noto'g'ri.",

            ],

        ],

    ],

];
