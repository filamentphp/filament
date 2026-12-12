<?php

declare(strict_types=1);

return [

    'label' => '無効化',

    'modal' => [

        'heading' => '認証アプリを無効化',

        'description' => '本当に認証アプリの使用を停止しますか？この操作を行うと、アカウントのセキュリティが低下します。',

        'form' => [
            'password' => [
                'label' => '現在のパスワード',
                'validation_attribute' => '現在のパスワード',
            ],

            'code' => [

                'label' => '認証アプリに表示されている6桁のコードを入力してください',

                'validation_attribute' => 'コード',

                'actions' => [

                    'use_recovery_code' => [
                        'label' => '代わりにリカバリーコードを使用する',
                    ],

                ],

                'messages' => [

                    'invalid' => '入力されたコードが正しくありません。',

                    'rate_limited' => '試行回数が多すぎます。しばらくしてから再度お試しください。',

                ],

            ],

            'recovery_code' => [

                'label' => 'または、リカバリーコードを入力',

                'validation_attribute' => 'リカバリーコード',

                'messages' => [

                    'invalid' => '入力されたリカバリーコードが正しくありません。',

                    'rate_limited' => '試行回数が多すぎます。しばらくしてから再度お試しください。',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => '認証アプリを無効化',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => '認証アプリを無効化しました',
        ],

    ],

];
