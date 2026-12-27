<?php

declare(strict_types=1);

return [

    'label' => 'Налаштувати',

    'modal' => [

        'heading' => 'Налаштування автентифікатора',

        'description' => <<<'BLADE'
            Для налаштування потрібен застосунок, наприклад Google Authenticator (<x-filament::link href="https://itunes.apple.com/us/app/google-authenticator/id388497605" target="_blank">iOS</x-filament::link>, <x-filament::link href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2" target="_blank">Android</x-filament::link>).
            BLADE,

        'content' => [

            'qr_code' => [

                'instruction' => 'Відскануйте цей QR-код за допомогою автентифікатора:',

                'alt' => 'QR-код для сканування в автентифікаторі',

            ],

            'text_code' => [

                'instruction' => 'Або введіть цей код вручну:',

                'messages' => [
                    'copied' => 'Скопійовано',
                ],

            ],

            'recovery_codes' => [

                'instruction' => 'Збережіть наведені нижче резервні коди в надійному місці. Їх буде показано лише один раз, але вони знадобляться, якщо ви втратите доступ до автентифікатора:',

            ],

        ],

        'form' => [

            'password' => [
                'label' => 'Поточний пароль',
                'validation_attribute' => 'поточний пароль',
            ],

            'code' => [

                'label' => 'Введіть 6-значний код з автентифікатора',

                'validation_attribute' => 'код',

                'below_content' => 'Вводьте 6-значний код з автентифікатора під час кожного входу або дій, що потребують додаткового захисту.',

                'messages' => [

                    'invalid' => 'Введений код недійсний.',

                    'rate_limited' => 'Забагато спроб. Спробуйте пізніше.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Увімкнути автентифікатор',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'Автентифікатор увімкнено',
        ],

    ],

];
