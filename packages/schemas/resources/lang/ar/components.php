<?php

declare(strict_types=1);

return [

    'wizard' => [
        'actions' => [
            'previous_step' => [
                'label' => 'الخطوة السابقة',
            ],

            'next_step' => [
                'label' => 'الخطوة التالية',
            ],
        ],

        'header' => [
            'step' => [
                'statuses' => [
                    'completed' => 'مكتمل',

                    'upcoming' => 'غير مكتمل',
                ],
            ],
        ],
    ],

    'callout' => [
        'statuses' => [
            'danger' => 'خطأ:',

            'info' => 'ملاحظة:',

            'success' => 'نجاح:',

            'warning' => 'تحذير:',
        ],
    ],

    'tabs' => [
        'actions' => [
            'more' => [
                'label' => 'المزيد من علامات التبويب',
            ],
        ],
    ],

    'section' => [
        'actions' => [
            'collapse' => [
                'label' => 'طي القسم',
            ],

            'expand' => [
                'label' => 'توسيع القسم',
            ],
        ],
    ],

];
