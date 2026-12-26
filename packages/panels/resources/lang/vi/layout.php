<?php

declare(strict_types=1);

return [

    'direction' => 'ltr',

    'skip_to_content' => [
        'label' => 'Chuyển đến nội dung',
    ],

    'actions' => [

        'billing' => [
            'label' => 'Quản lý gói đăng ký',
        ],

        'logout' => [
            'label' => 'Đăng xuất',
        ],

        'open_database_notifications' => [
            'label' => 'Mở thông báo',
            'label_with_unread_count' => 'Mở thông báo, :count thông báo chưa đọc',
        ],

        'open_user_menu' => [
            'label' => 'Menu người dùng',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'Thu gọn thanh bên',
            ],

            'expand' => [
                'label' => 'Mở rộng thanh bên',
            ],

        ],

        'theme_switcher' => [

            'label' => 'Giao diện',

            'dark' => [
                'label' => 'Bật giao diện tối',
            ],

            'light' => [
                'label' => 'Bật giao diện sáng',
            ],

            'system' => [
                'label' => 'Bật giao diện theo hệ thống',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'Điều hướng thanh bên',
    ],

    'topbar' => [
        'label' => 'Thanh trên cùng',
    ],

    'avatar' => [
        'alt' => 'Ảnh đại diện của :name',
    ],

    'logo' => [
        'alt' => 'Logo :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'Tìm kiếm tổ chức',
            'placeholder' => 'Tìm kiếm',
        ],

    ],

];
