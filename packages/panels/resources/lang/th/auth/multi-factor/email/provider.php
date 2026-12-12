<?php

declare(strict_types=1);

return [

    'management_schema' => [

        'actions' => [

            'label' => 'รหัสยืนยันทางอีเมล',

            'below_content' => 'รับรหัสชั่วคราวทางอีเมลเพื่อยืนยันตัวตนขณะเข้าสู่ระบบ',

            'messages' => [
                'enabled' => 'เปิดใช้งาน',
                'disabled' => 'ปิดการใช้งาน',
            ],

        ],

    ],

    'login_form' => [

        'label' => 'ส่งรหัสไปที่อีเมลของคุณ',

        'code' => [

            'label' => 'กรอกรหัส 6 หลักที่เราส่งให้ทางอีเมล',

            'validation_attribute' => 'รหัสยืนยัน',

            'actions' => [

                'resend' => [

                    'label' => 'ส่งรหัสใหม่ทางอีเมล',

                    'notifications' => [

                        'resent' => [
                            'title' => 'เราได้ส่งรหัสใหม่ไปที่อีเมลของคุณแล้ว',
                        ],

                        'throttled' => [
                            'title' => 'ขอส่งรหัสใหม่บ่อยเกินไป กรุณารอสักครู่ก่อนขอรหัสอีกครั้ง',
                        ],

                    ],

                ],

            ],

            'messages' => [

                'invalid' => 'รหัสที่คุณกรอกไม่ถูกต้อง',

            ],

        ],

    ],

];
