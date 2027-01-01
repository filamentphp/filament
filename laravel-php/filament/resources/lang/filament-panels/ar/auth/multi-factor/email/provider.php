<?php

declare(strict_types=1);

return [
    'login_form' => [
        'code' => [
            'actions' => [
                'resend' => [
                    'label' => 'إرسال رمز جديد عبر البريد الإلكتروني',
                    'notifications' => [
                        'resent' => [
                            'title' => 'أرسلنا رمزًا جديدًا إلى بريدك الإلكتروني',
                        ],
                    ],
                ],
            ],
            'label' => 'رمز التحقق عبر البريد الإلكتروني',
            'notifications' => [
                'sent' => [
                    'title' => 'تم إرسال الرمز',
                ],
            ],
        ],
        'label' => 'إرسال رمز إلى بريدك الإلكتروني',
    ],
    'management_schema' => [
        'actions' => [
            'below_content' => 'تلقَّ رمزًا مؤقتًا عبر بريدك الإلكتروني للتحقق من هويتك عند تسجيل الدخول.',
            'label' => 'رموز التحقق عبر البريد الإلكتروني',
            'messages' => [
                'disabled' => 'معطّلة',
                'enabled' => 'مفعّلة',
            ],
        ],
    ],
];
