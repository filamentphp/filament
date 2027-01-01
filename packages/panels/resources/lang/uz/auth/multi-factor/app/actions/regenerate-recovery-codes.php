<?php

declare(strict_types=1);

return [

    'label' => 'Tiklash kodlarini qayta yaratish',

    'modal' => [

        'heading' => 'Autentifikatsiya ilovasining tiklash kodlarini qayta yaratish',

        'description' => "Agar tiklash kodlaringizni yo'qotsangiz, ularni shu yerda qayta yaratishingiz mumkin. Eski tiklash kodlaringiz darhol bekor qilinadi.",

        'form' => [

            'code' => [

                'label' => 'Autentifikatsiya ilovasidagi 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'messages' => [

                    'invalid' => "Siz kiritgan kod noto'g'ri.",

                    'rate_limited' => "Urinishlar soni juda ko'p. Iltimos, keyinroq qayta urinib ko'ring.",

                ],

            ],

            'password' => [

                'label' => 'Joriy parolingizni kiriting',

                'validation_attribute' => 'parol',

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Tiklash kodlarini qayta yaratish',
            ],

        ],

    ],

    'notifications' => [

        'regenerated' => [
            'title' => 'Autentifikatsiya ilovasi uchun yangi tiklash kodlari yaratildi',
        ],

    ],

    'show_new_recovery_codes' => [

        'modal' => [

            'heading' => 'Yangi tiklash kodlari',

            'description' => "Iltimos, quyidagi tiklash kodlarini xavfsiz joyda saqlang. Ular faqat bir marta ko'rsatiladi, lekin autentifikatsiya ilovasiga kira olmay qolsangiz, sizga kerak bo'ladi:",

            'actions' => [

                'submit' => [
                    'label' => 'Yopish',
                ],

            ],

        ],

    ],

];
