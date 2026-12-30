<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'Autentifikatsiya ilovasi',

            'below_content' => 'Kirişni tasdiqlaş uçun vaqtinçalik kod yaratadigan xavfsiz ilovadan foydalaning.',

            'messages' => [
                'enabled' => 'Yoqilgan',
                'disabled' => 'Öçirilgan',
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
                    'label' => 'Buning örniga tiklaş kodidan foydalaniş',
                ],

            ],

            'messages' => [

                'invalid' => 'Siz kiritgan kod notöğri.',

            ],

        ],

        'recovery_code' => [

            'label' => 'Yoki tiklaş kodini kiriting',

            'validation_attribute' => 'tiklaş kodi',

            'messages' => [

                'invalid' => 'Siz kiritgan tiklaş kodi notöğri.',

            ],

        ],

    ],

];
