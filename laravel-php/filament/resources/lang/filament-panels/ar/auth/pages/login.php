<?php

declare(strict_types=1);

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
    'multi_factor' => [
        'form' => [
            'actions' => [
                'authenticate' => [
                    'label' => 'تأكيد تسجيل الدخول',
                ],
            ],
            'provider' => [
                'label' => 'كيف تود التحقق؟',
            ],
        ],
        'heading' => 'تحقق من هويتك',
        'subheading' => 'لمتابعة تسجيل الدخول، تحتاج إلى التحقق من هويتك.',
        'title' => 'تحقق من هويتك',
    ],
    'title' => 'تسجيل الدخول',
];
