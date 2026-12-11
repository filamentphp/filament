<?php

declare(strict_types=1);

return [

    'notifications' => [

        'blocked' => [
            'title' => '已阻止更改電郵地址',
            'body' => '你已阻止將電郵地址更改為 :email。如你未曾提出這項要求，請立即聯絡我們。',
        ],

        'failed' => [
            'title' => '未能阻止更改電郵地址',
            'body' => '新電郵地址 :email 已通過驗證，因此無法阻止這項更改。如你未曾提出這項要求，請立即聯絡我們。',
        ],

    ],

];
