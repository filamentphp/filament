<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => '無法變更電子郵件地址',
            'body' => '電子郵件地址變更未能完成，請再次嘗試變更您的電子郵件地址。',
        ],

        'unavailable' => [
            'title' => '此電子郵件地址已無法使用。',
            'body' => '在您的驗證連結生效期間，這個地址已被其他帳號使用。',
        ],

        'verified' => [
            'title' => '電子郵件地址已變更',
            'body' => '您的電子郵件地址已成功變更為 :email。',
        ],

    ],

];
