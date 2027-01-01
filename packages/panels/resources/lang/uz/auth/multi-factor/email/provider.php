<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'Elektron pochta orqali tasdiqlash kodlari',

            'below_content' => 'Kirish vaqtida shaxsingizni tasdiqlash uchun elektron pochtangizga vaqtinchalik kod oling.',

            'messages' => [
                'enabled' => 'Yoqilgan',
                'disabled' => "O'chirilgan",
            ],

        ],

    ],

    'login_form' => [

        'label' => 'Elektron pochtangizga kod yuborish',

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

            ],

        ],

    ],

];
