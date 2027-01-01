<?php

declare(strict_types=1);

return [

    'label' => "O'chirib qo'yish",

    'modal' => [

        'heading' => "Elektron pochta orqali tasdiqlash kodlarini o'chirib qo'yish",

        'description' => "Tasdiqlash kodlarini elektron pochta orqali olishni to'xtatmoqchimisiz? Uni o'chirib qo'ysangiz, hisobingiz qo'shimcha himoyadan mahrum bo'ladi.",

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
                'label' => "Elektron pochta orqali tasdiqlash kodlarini o'chirib qo'yish",
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => "Elektron pochta orqali tasdiqlash kodlari o'chirib qo'yildi",
        ],

    ],

];
