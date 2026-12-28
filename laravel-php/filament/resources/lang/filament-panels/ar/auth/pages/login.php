<?php

return [
    'actions' => [
        'register' => [
            'before' => 'أو',
            'label' => 'إنشاء حساب',
        ],
        'request_password_reset' => [
            'label' => 'نسيت كلمة المرور؟',
        ],
    ],
    'form' => [
        'actions' => [
            'authenticate' => [
                'label' => 'تسجيل الدخول',
            ],
        ],
        'email' => [
            'label' => 'البريد الإلكتروني',
        ],
        'password' => [
            'label' => 'كلمة المرور',
        ],
        'remember' => [
            'label' => 'تذكرني',
        ],
    ],
    'heading' => 'الدخول إلى حسابك',
    'messages' => [
        'failed' => 'بيانات الاعتماد هذه غير متطابقة مع البيانات المسجلة لدينا.',
    ],
    'title' => 'تسجيل الدخول',
];
