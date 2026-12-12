<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'ข้ามไปยังเนื้อหา',
    ],

    'actions' => [

        'billing' => [
            'label' => 'จัดการการสมัครสมาชิก',
        ],

        'logout' => [
            'label' => 'ออกจากระบบ',
        ],

        'open_database_notifications' => [
            'label' => 'เปิดการแจ้งเตือน',
            'label_with_unread_count' => 'การแจ้งเตือน ยังไม่ได้อ่าน :count รายการ',
        ],

        'open_user_menu' => [
            'label' => 'เมนูผู้ใช้',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'ยุบแถบด้านข้าง',
            ],

            'expand' => [
                'label' => 'ขยายแถบด้านข้าง',
            ],

        ],

        'theme_switcher' => [

            'label' => 'ธีม',

            'dark' => [
                'label' => 'เปลี่ยนเป็นธีมกลางคืน',
            ],

            'light' => [
                'label' => 'เปลี่ยนเป็นธีมกลางวัน',
            ],

            'system' => [
                'label' => 'เปลี่ยนเป็นธีมตามระบบ',
            ],

        ],

    ],
    'navigation' => [
        'label' => 'เมนูนำทางด้านข้าง',
    ],

    'topbar' => [
        'label' => 'แถบด้านบน',
    ],

    'avatar' => [
        'alt' => 'รูปผู้ใช้ :name',
    ],

    'logo' => [
        'alt' => 'โลโก้ :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'ค้นหาทีม',
            'placeholder' => 'ค้นหา',
        ],

    ],

];
