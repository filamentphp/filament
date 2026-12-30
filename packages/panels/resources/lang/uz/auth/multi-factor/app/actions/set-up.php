<?php

declare(strict_types=1);

return [

    'label' => 'Sozlaş',

    'modal' => [

        'heading' => 'Autentifikatsiya ilovasini sozlaş',

        'description' => <<<'BLADE'
            Bu jarayonni yakunlaş uçun sizga Google Authenticator (<x-filament::link href="https://itunes.apple.com/us/app/google-authenticator/id388497605" target="_blank">iOS</x-filament::link>, <x-filament::link href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2" target="_blank">Android</x-filament::link>) kabi ilova kerak böladi.
            BLADE,

        'content' => [

            'qr_code' => [

                'instruction' => 'Uşbu QR kodni autentifikatsiya ilovangiz bilan skanerlang:',

                'alt' => 'Autentifikatsiya ilovasi bilan skanerlaş uçun QR kod',

            ],

            'text_code' => [

                'instruction' => 'Yoki uşbu kodni qölda kiriting:',

                'messages' => [
                    'copied' => 'Nusxalandi',
                ],

            ],

            'recovery_codes' => [

                'instruction' => 'Iltimos, quyidagi tiklaş kodlarini xavfsiz joyda saqlang. Ular faqat bir marta körsatiladi, lekin autentifikatsiya ilovasiga kira olmay qolsangiz, sizga kerak böladi:',

            ],

        ],

        'form' => [

            'password' => [
                'label' => 'Joriy parol',
                'validation_attribute' => 'joriy parol',
            ],

            'code' => [

                'label' => 'Autentifikatsiya ilovasidagi 6 xonali kodni kiriting',

                'validation_attribute' => 'kod',

                'below_content' => 'Har safar tizimga kirganingizda yoki muhim amallarni bajarganingizda autentifikatsiya ilovangizdagi 6 xonali kodni kiritişingiz kerak böladi.',

                'messages' => [

                    'invalid' => 'Siz kiritgan kod notöğri.',

                    'rate_limited' => 'Urinişlar soni juda köp. Iltimos, keyinroq qayta urinib köring.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Autentifikatsiya ilovasini yoqiş',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'Autentifikatsiya ilovasi yoqildi',
        ],

    ],

];
