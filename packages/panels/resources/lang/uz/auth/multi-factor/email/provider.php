<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'Elektron poçta orqali tasdiqlaş kodlari',

            'below_content' => 'Kiriş vaqtida şaxsingizni tasdiqlaş uçun elektron poçtangizga vaqtinçalik kod oling.',

            'messages' => [
                'enabled' => 'Yoqilgan',
                'disabled' => 'Öçirilgan',
            ],

        ],

    ],

    'login_form' => [

        'label' => 'Elektron poçtangizga kod yuboriş',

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

            ],

        ],

    ],

];
