<?php

declare(strict_types=1);

return [

    'direction' => 'rtl',

    'skip_to_content' => [
        'label' => 'דילוג לתוכן',
    ],

    'actions' => [

        'billing' => [
            'label' => 'נהל מנוי',
        ],

        'logout' => [
            'label' => 'התנתק',
        ],

        'open_database_notifications' => [
            'label' => 'פתח התראות',
            'label_with_unread_count' => '{1} התראות, התראה אחת שלא נקראה|[2,*] התראות, :count התראות שלא נקראו',
        ],

        'open_user_menu' => [
            'label' => 'תפריט משתמש',
        ],

        'sidebar' => [

            'collapse' => [
                'label' => 'כווץ תפריט צד',
            ],

            'expand' => [
                'label' => 'הרחב תפריט צד',
            ],

        ],

        'theme_switcher' => [

            'label' => 'ערכת נושא',

            'dark' => [
                'label' => 'הפעל מצב כהה',
            ],

            'light' => [
                'label' => 'הפעל מצב בהיר',
            ],

            'system' => [
                'label' => 'הפעל ערכת נושא של המערכת',
            ],

        ],

    ],

    'navigation' => [
        'label' => 'ניווט בסרגל הצד',
    ],

    'topbar' => [
        'label' => 'סרגל עליון',
    ],

    'avatar' => [
        'alt' => 'תמונת הפרופיל של :name',
    ],

    'logo' => [
        'alt' => 'הלוגו של :name',
    ],

    'tenant_menu' => [

        'search_field' => [
            'label' => 'חיפוש דיירים',
            'placeholder' => 'חיפוש',
        ],

    ],

];
