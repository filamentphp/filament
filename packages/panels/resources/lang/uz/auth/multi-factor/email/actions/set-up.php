<?php

declare(strict_types=1);

return [

    'label' => 'Sozlash',

    'modal' => [

        'heading' => 'Elektron pochta orqali tasdiqlash kodlarini sozlash',

        'description' => "Har safar tizimga kirganingizda yoki muhim amallarni bajarganingizda elektron pochtangizga yuboriladigan 6 xonali kodni kiritishingiz kerak bo'ladi. Sozlashni yakunlash uchun pochtangizga kelgan 6 xonali kodni tekshiring.",

        'form' => [

            'code' => [

                'label' => 'Elektron pochtangizga yuborgan 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'actions' => [

                    'resend' => [

                        'label' => 'Elektron pochtaga yangi kod yuborish',

                        'notifications' => [

                            'resent' => [
                                'title' => 'Elektron pochtangizga yangi kod yubordik',
                            ],

                            'throttled' => [
                                'title' => "Qayta yuborishlar soni juda ko'p. Yana kod so'rashdan oldin biroz kuting.",
                            ],

                        ],

                    ],

                ],

                'messages' => [

                    'invalid' => "Siz kiritgan kod noto'g'ri.",

                    'rate_limited' => "Urinishlar soni juda ko'p. Iltimos, keyinroq qayta urinib ko'ring.",

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Elektron pochta orqali tasdiqlash kodlarini yoqish',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'Elektron pochta orqali tasdiqlash kodlari yoqildi',
        ],

    ],

];
