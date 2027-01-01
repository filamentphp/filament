<?php

declare(strict_types=1);

return [
    'login_form' => [
        'code' => [
            'actions' => [
                'use_recovery_code' => [
                    'label' => 'استخدام رمز استرداد بدلًا من ذلك',
                ],
            ],
            'label' => 'أدخل الرمز المكوّن من 6 أرقام من تطبيق المصادقة',
            'messages' => [
                'invalid' => 'الرمز الذي أدخلته غير صالح.',
                'required' => 'حقل الرمز مطلوب.',
            ],
            'validation_attribute' => 'الرمز',
        ],
        'label' => 'استخدم رمزًا من تطبيق المصادقة',
        'recovery_code' => [
            'label' => 'رمز الاسترداد',
            'messages' => [
                'invalid' => 'رمز الاسترداد الذي أدخلته غير صالح.',
                'required' => 'حقل رمز الاسترداد مطلوب.',
            ],
            'validation_attribute' => 'رمز الاسترداد',
        ],
    ],
    'management_schema' => [
        'actions' => [
            'below_content' => 'استخدم تطبيقًا آمنًا لإنشاء رمز مؤقت للتحقق من هويتك عند تسجيل الدخول.',
            'label' => 'تطبيق المصادقة',
            'messages' => [
                'disabled' => 'معطّل',
                'enabled' => 'مفعّل',
            ],
        ],
    ],
];
