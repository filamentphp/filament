<?php

declare(strict_types=1);

return [

    'label' => 'Öçirib qöyiş',

    'modal' => [

        'heading' => 'Elektron poçta orqali tasdiqlaş kodlarini öçirib qöyiş',

        'description' => 'Tasdiqlaş kodlarini elektron poçta orqali olişni töxtatmoqçimisiz? Uni öçirib qöysangiz, hisobingiz qöşimça himoyadan mahrum böladi.',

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
                'label' => 'Elektron poçta orqali tasdiqlaş kodlarini öçirib qöyiş',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Elektron poçta orqali tasdiqlaş kodlari öçirib qöyildi',
        ],

    ],

];
