<?php

declare(strict_types=1);

return [

    'label' => '關閉',

    'modal' => [

        'heading' => '停用驗證器應用程式',

        'description' => '您確定要停止使用驗證器應用程式嗎？停用此功能將會降低安全性。',

        'form' => [
            'password' => [
                'label' => '目前密碼',
                'validation_attribute' => '目前密碼',
            ],

            'code' => [

                'label' => '輸入來自驗證器應用程式的 6 位數驗證碼',

                'validation_attribute' => '驗證碼',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => '改用復原碼',
                    ],

                ],

                'messages' => [

                    'invalid' => '您輸入的驗證碼無效。',

                    'rate_limited' => '嘗試次數過多，請稍後再試。',

                ],

            ],

            'recovery_code' => [

                'label' => '或，輸入復原碼',

                'validation_attribute' => '復原碼',

                'messages' => [

                    'invalid' => '您輸入的復原碼無效。',

                    'rate_limited' => '嘗試次數過多，請稍後再試。',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => '停用驗證器應用程式',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => '驗證器應用程式已停用',
        ],

    ],

];
