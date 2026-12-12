<?php

declare(strict_types=1);

return [

    'title' => 'รีเซ็ตรหัสผ่าน',

    'heading' => 'ลืมรหัสผ่านไหม',

    'actions' => [

        'login' => [
            'label' => 'กลับไปยังหน้าเข้าสู่ระบบ',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'ที่อยู่อีเมล',
        ],

        'actions' => [

            'request' => [
                'label' => 'ส่งอีเมล',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'หากไม่มีบัญชีนี้ในระบบ คุณจะไม่ได้รับอีเมล',
        ],

        'throttled' => [
            'title' => 'จำนวนการขอได้ถึงขีดจำกัดแล้ว',
            'body' => 'กรุณาลองใหม่อีก :seconds วินาที',
        ],

    ],

];
