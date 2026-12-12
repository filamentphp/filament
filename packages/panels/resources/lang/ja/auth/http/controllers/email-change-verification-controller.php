<?php

declare(strict_types=1);

return [

    'notifications' => [

        'unavailable' => [
            'title' => 'そのメールアドレスは既に使用できません。',
            'body' => '確認リンクが有効な間に、別のアカウントによってそのメールアドレスが使用されました。',
        ],

        'verified' => [
            'title' => 'メールアドレスを変更しました',
            'body' => 'メールアドレスは正常に :email に変更されました。',
        ],

    ],

];
