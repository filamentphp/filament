<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => '无法更换邮箱',
            'body' => '邮箱更换未能完成，请重新尝试更换邮箱。',
        ],

        'unavailable' => [
            'title' => '此邮箱已被占用',
            'body' => '在您完成验证前，此邮箱已被其他账号使用。',
        ],

        'verified' => [
            'title' => '邮箱已更换',
            'body' => '您的邮箱已更换为 :email。',
        ],

    ],

];
