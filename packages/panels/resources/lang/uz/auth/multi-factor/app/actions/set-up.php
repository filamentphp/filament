<?php

declare(strict_types=1);

return [

    'label' => 'Sozlash',

    'modal' => [

        'heading' => 'Autentifikatsiya ilovasini sozlash',

        'description' => <<<'BLADE'
            Bu jarayonni yakunlash uchun sizga Google Authenticator (<x-filament::link href="https://itunes.apple.com/us/app/google-authenticator/id388497605" target="_blank">iOS</x-filament::link>, <x-filament::link href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2" target="_blank">Android</x-filament::link>) kabi ilova kerak bo'ladi.
            BLADE,

        'content' => [

            'qr_code' => [

                'instruction' => 'Ushbu QR kodni autentifikatsiya ilovangiz bilan skanerlang:',

                'alt' => 'Autentifikatsiya ilovasi bilan skanerlash uchun QR kod',

            ],

            'text_code' => [

                'instruction' => "Yoki ushbu kodni qo'lda kiriting:",

                'messages' => [
                    'copied' => 'Nusxalandi',
                ],

            ],

            'recovery_codes' => [

                'instruction' => "Iltimos, quyidagi tiklash kodlarini xavfsiz joyda saqlang. Ular faqat bir marta ko'rsatiladi, lekin autentifikatsiya ilovasiga kira olmay qolsangiz, sizga kerak bo'ladi:",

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

                'below_content' => "Har safar tizimga kirganingizda yoki muhim amallarni bajarganingizda autentifikatsiya ilovangizdagi 6 xonali kodni kiritishingiz kerak bo'ladi.",

                'messages' => [

                    'invalid' => "Siz kiritgan kod noto'g'ri.",

                    'rate_limited' => "Urinishlar soni juda ko'p. Iltimos, keyinroq qayta urinib ko'ring.",

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Autentifikatsiya ilovasini yoqish',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'Autentifikatsiya ilovasi yoqildi',
        ],

    ],

];
