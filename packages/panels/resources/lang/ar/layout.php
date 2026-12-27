<?php

declare(strict_types=1);

return [

    'direction' => 'rtl',

    'actions' => [
        'billing' => [
            'label' => 'إدارة الاشتراكات',
        ],

        'logout' => [
            'label' => 'تسجيل الخروج',
        ],

        'open_database_notifications' => [
            'label' => 'عرض التنبيهات',

            'label_with_unread_count' => '{1} الإشعارات، إشعار واحد غير مقروء|{2} الإشعارات، إشعاران غير مقروءين|[3,10] الإشعارات، :count إشعارات غير مقروءة|[11,*] الإشعارات، :count إشعاراً غير مقروء',
        ],

        'open_user_menu' => [
            'label' => 'قائمة المستخدم',
        ],

        'sidebar' => [
            'collapse' => [
                'label' => 'طيّ القائمة الجانبية',
            ],

            'expand' => [
                'label' => 'توسيع القائمة الجانبية',
            ],
        ],

        'theme_switcher' => [
            'dark' => [
                'label' => 'تفعيل الوضع الليلي',
            ],

            'light' => [
                'label' => 'تفعيل الوضع النهاري',
            ],

            'system' => [
                'label' => 'تفعيل سمة النظام',
            ],

            'label' => 'المظهر',
        ],
    ],

    'avatar' => [
        'alt' => 'صورة شخصية لـ :name',
    ],

    'logo' => [
        'alt' => 'شعار :name',
    ],

    'tenant_menu' => [
        'search_field' => [
            'label' => 'البحث عن جهة',

            'placeholder' => 'بحث',
        ],
    ],

    'skip_to_content' => [
        'label' => 'الانتقال إلى المحتوى',
    ],

    'navigation' => [
        'label' => 'القائمة الجانبية',
    ],

    'topbar' => [
        'label' => 'الشريط العلوي',
    ],

];
