<?php

declare(strict_types=1);

return [

    'label' => 'Tiklaş kodlarini qayta yaratiş',

    'modal' => [

        'heading' => 'Autentifikatsiya ilovasining tiklaş kodlarini qayta yaratiş',

        'description' => 'Agar tiklaş kodlaringizni yöqotsangiz, ularni şu yerda qayta yaratişingiz mumkin. Eski tiklaş kodlaringiz darhol bekor qilinadi.',

        'form' => [

            'code' => [

                'label' => 'Autentifikatsiya ilovasidagi 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'messages' => [

                    'invalid' => 'Siz kiritgan kod notöğri.',

                    'rate_limited' => 'Urinişlar soni juda köp. Iltimos, keyinroq qayta urinib köring.',

                ],

            ],

            'password' => [

                'label' => 'Joriy parolingizni kiriting',

                'validation_attribute' => 'parol',

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Tiklaş kodlarini qayta yaratiş',
            ],

        ],

    ],

    'notifications' => [

        'regenerated' => [
            'title' => 'Autentifikatsiya ilovasi uçun yangi tiklaş kodlari yaratildi',
        ],

    ],

    'show_new_recovery_codes' => [

        'modal' => [

            'heading' => 'Yangi tiklaş kodlari',

            'description' => 'Iltimos, quyidagi tiklaş kodlarini xavfsiz joyda saqlang. Ular faqat bir marta körsatiladi, lekin autentifikatsiya ilovasiga kira olmay qolsangiz, sizga kerak böladi:',

            'actions' => [

                'submit' => [
                    'label' => 'Yopiş',
                ],

            ],

        ],

    ],

];
