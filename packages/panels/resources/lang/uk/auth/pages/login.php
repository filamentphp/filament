<?php

declare(strict_types=1);

return [

    'title' => 'Вхід',

    'heading' => 'Увійдіть',

    'actions' => [

        'register' => [
            'before' => 'або',
            'label' => 'зареєструйтеся',
        ],

        'request_password_reset' => [
            'label' => 'Забули пароль?',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Електронна пошта',
        ],

        'password' => [
            'label' => 'Пароль',
        ],

        'remember' => [
            'label' => 'Запам’ятати мене',
        ],

        'actions' => [

            'authenticate' => [
                'label' => 'Увійти',
            ],

        ],

    ],

    'multi_factor' => [

        'heading' => 'Підтвердіть свою особу',

        'subheading' => 'Щоб продовжити вхід, потрібно підтвердити свою особу.',

        'form' => [

            'provider' => [
                'label' => 'Як ви бажаєте підтвердити вхід?',
            ],

            'actions' => [

                'authenticate' => [
                    'label' => 'Підтвердити вхід',
                ],

            ],

        ],

    ],

    'messages' => [

        'failed' => 'Неправильні дані для входу.',

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Забагато спроб входу в систему',
            'body' => 'Будь ласка, спробуйте ще раз через :seconds секунд.',
        ],

    ],

];
