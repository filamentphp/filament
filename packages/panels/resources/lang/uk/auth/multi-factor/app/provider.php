<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'Автентифікатор',

            'below_content' => 'Використовуйте захищений застосунок для створення тимчасового коду підтвердження входу.',

            'messages' => [
                'enabled' => 'Увімкнено',
                'disabled' => 'Вимкнено',
            ],

        ],

    ],

    'login_form' => [

        'label' => 'Використайте код з вашого автентифікатора',

        'code' => [

            'label' => 'Введіть 6-значний код з автентифікатора',

            'validation_attribute' => 'код',

            'actions' => [

                'use_recovery_code' => [
                    'label' => 'Використати резервний код',
                ],

            ],

            'messages' => [

                'invalid' => 'Введений код недійсний.',

            ],

        ],

        'recovery_code' => [

            'label' => 'Або введіть резервний код',

            'validation_attribute' => 'резервний код',

            'messages' => [

                'invalid' => 'Введений резервний код недійсний.',

            ],

        ],

    ],

];
