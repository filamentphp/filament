<?php

declare(strict_types=1);

return [

    'title' => 'אפס את הסיסמה שלך',

    'heading' => 'שכחת את הסיסמה שלך?',

    'actions' => [

        'login' => [
            'label' => 'חזרה להתחברות',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'כתובת דוא"ל',
        ],

        'actions' => [

            'request' => [
                'label' => 'שלח דוא"ל',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'הודעת דוא"ל תישלח רק במידה והחשבון קיים.',
        ],

        'throttled' => [
            'title' => 'יותר מדי בקשות',
            'body' => 'אנא נסה שוב בעוד :seconds שניות.',
        ],

    ],

];
