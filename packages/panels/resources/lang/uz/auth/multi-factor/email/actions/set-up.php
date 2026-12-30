<?php

declare(strict_types=1);

return [

    'label' => 'Sozlaş',

    'modal' => [

        'heading' => 'Elektron poçta orqali tasdiqlaş kodlarini sozlaş',

        'description' => 'Har safar tizimga kirganingizda yoki muhim amallarni bajarganingizda elektron poçtangizga yuboriladigan 6 xonali kodni kiritişingiz kerak böladi. Sozlaşni yakunlaş uçun poçtangizga kelgan 6 xonali kodni tekşiring.',

        'form' => [

            'code' => [

                'label' => 'Elektron poçtangizga yuborgan 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'actions' => [

                    'resend' => [

                        'label' => 'Elektron poçtaga yangi kod yuboriş',

                        'notifications' => [

                            'resent' => [
                                'title' => 'Elektron poçtangizga yangi kod yubordik',
                            ],

                            'throttled' => [
                                'title' => 'Qayta yuborişlar soni juda köp. Yana kod söraşdan oldin biroz kuting.',
                            ],

                        ],

                    ],

                ],

                'messages' => [

                    'invalid' => 'Siz kiritgan kod notöğri.',

                    'rate_limited' => 'Urinişlar soni juda köp. Iltimos, keyinroq qayta urinib köring.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Elektron poçta orqali tasdiqlaş kodlarini yoqiş',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'Elektron poçta orqali tasdiqlaş kodlari yoqildi',
        ],

    ],

];
