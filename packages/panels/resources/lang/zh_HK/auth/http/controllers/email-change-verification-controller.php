<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => '未能更改電郵地址',
            'body' => '你的電郵地址尚未更改，請再試一次。',
        ],

        'unavailable' => [
            'title' => '此電郵地址已無法使用。',
            'body' => '在你使用驗證連結前，此電郵地址已被其他帳戶使用。',
        ],

        'verified' => [
            'title' => '電郵地址已變更',
            'body' => '你的電郵地址已成功變更為 :email。',
        ],

    ],

];
