<?php

return [
    'actions' => [
        'add_rule' => [
            'label' => 'إضافة قاعدة',
        ],
        'add_rule_group' => [
            'label' => 'إضافة مجموعة',
        ],
        'clone' => [
            'label' => 'استنساخ :label',
        ],
        'delete' => [
            'label' => 'حذف :label',
        ],
    ],
    'form' => [
        'or_groups' => [
            'block' => [
                'or' => 'أو',
            ],
            'group' => [
                'description' => 'مجموعة :operator',
                'label' => 'مجموعة',
            ],
        ],
        'rules' => [
            'combine' => 'دمج القواعد',
            'count' => ':count من :max قاعدة',
            'item' => [
                'and' => 'و',
                'label' => 'قاعدة :label',
                'unavailable' => 'لم تعد هذه القاعدة متاحة.',
            ],
            'match_all' => 'مطابقة جميع القواعد',
            'match_any' => 'مطابقة أي قاعدة',
        ],
    ],
    'item_separators' => [
        'and' => 'و',
        'or' => 'أو',
    ],
    'label' => 'منشئ الاستعلامات',
    'max_rules_reached_tooltip' => 'يمكنك إضافة ما يصل إلى :count قاعدة.',
    'operators' => [
        'boolean' => [
            'is_true' => [
                'label' => [
                    'direct' => 'صحيح',
                    'inverse' => 'خاطئ',
                ],
                'summary' => [
                    'direct' => ':attribute صحيح',
                    'inverse' => ':attribute خاطئ',
                ],
            ],
        ],
        'date' => [
            'form' => [
                'date' => [
                    'label' => 'التاريخ',
                ],
                'mode' => [
                    'label' => 'نوع التاريخ',
                    'options' => [
                        'absolute' => 'تاريخ محدد',
                        'relative' => 'نطاق زمني متحرّك',
                    ],
                ],
                'month' => [
                    'label' => 'الشهر',
                ],
                'preset' => [
                    'label' => 'الفترة الزمنية',
                ],
                'relative_unit' => [
                    'label' => 'وحدة الزمن',
                ],
                'relative_value' => [
                    'label' => 'كم العدد',
                ],
                'tense' => [
                    'label' => 'الزمن',
                    'options' => [
                        'future' => 'المستقبل',
                        'past' => 'الماضي',
                    ],
                ],
                'year' => [
                    'label' => 'السنة',
                ],
            ],
            'is_after' => [
                'label' => [
                    'direct' => 'بعد',
                    'inverse' => 'ليس بعد',
                ],
                'summary' => [
                    'direct' => ':attribute بعد :date',
                    'inverse' => ':attribute ليس بعد :date',
                ],
            ],
            'is_before' => [
                'label' => [
                    'direct' => 'قبل',
                    'inverse' => 'ليس قبل',
                ],
                'summary' => [
                    'direct' => ':attribute قبل :date',
                    'inverse' => ':attribute ليس قبل :date',
                ],
            ],
            'is_date' => [
                'label' => [
                    'direct' => 'تاريخ',
                    'inverse' => 'ليس تاريخاً',
                ],
                'summary' => [
                    'direct' => ':attribute هو :date',
                    'inverse' => ':attribute ليس :date',
                ],
            ],
            'is_month' => [
                'label' => [
                    'direct' => 'شهر',
                    'inverse' => 'ليس شهراً',
                ],
                'summary' => [
                    'direct' => ':attribute هو :month',
                    'inverse' => ':attribute ليس :month',
                ],
            ],
            'is_year' => [
                'label' => [
                    'direct' => 'سنة',
                    'inverse' => 'ليس سنةً',
                ],
                'summary' => [
                    'direct' => ':attribute هو :year',
                    'inverse' => ':attribute ليس :year',
                ],
            ],
            'presets' => [
                'custom' => 'مخصص',
                'next_2_weeks' => 'الأسبوعان القادمان',
                'next_2_years' => 'السنتان القادمتان',
                'next_5_years' => 'السنوات الخمس القادمة',
                'next_6_months' => 'الأشهر الستة القادمة',
                'next_decade' => 'العقد القادم',
                'next_hour' => 'الساعة القادمة',
                'next_minute' => 'الدقيقة القادمة',
                'next_month' => 'الشهر القادم',
                'next_quarter' => 'الربع السنوي القادم',
                'next_week' => 'الأسبوع القادم',
                'next_year' => 'السنة القادمة',
                'past_2_weeks' => 'الأسبوعان الماضيان',
                'past_2_years' => 'السنتان الماضيتان',
                'past_5_years' => 'السنوات الخمس الماضية',
                'past_6_months' => 'الأشهر الستة الماضية',
                'past_decade' => 'العقد الماضي',
                'past_hour' => 'الساعة الماضية',
                'past_minute' => 'الدقيقة الماضية',
                'past_month' => 'الشهر الماضي',
                'past_quarter' => 'الربع السنوي الماضي',
                'past_week' => 'الأسبوع الماضي',
                'past_year' => 'السنة الماضية',
                'this_decade' => 'هذا العقد',
                'this_hour' => 'هذه الساعة',
                'this_minute' => 'هذه الدقيقة',
                'this_month' => 'هذا الشهر',
                'this_quarter' => 'هذا الربع',
                'this_year' => 'هذه السنة',
                'today' => 'اليوم',
            ],
            'unit_labels' => [
                'day' => 'أيام',
                'hour' => 'ساعات',
                'minute' => 'دقائق',
                'month' => 'أشهر',
                'quarter' => 'أرباع السنة',
                'second' => 'ثواني',
                'week' => 'أسابيع',
                'year' => 'سنوات',
            ],
        ],
        'is_filled' => [
            'label' => [
                'direct' => 'غير فارغ',
                'inverse' => 'فارغ',
            ],
            'summary' => [
                'direct' => ':attribute غير فارغ',
                'inverse' => ':attribute فارغ',
            ],
        ],
        'number' => [
            'aggregates' => [
                'average' => [
                    'label' => 'المتوسط',
                    'summary' => 'متوسط :attribute',
                ],
                'max' => [
                    'label' => 'الأعلى',
                    'summary' => 'الأعلى :attribute',
                ],
                'min' => [
                    'label' => 'الأدنى',
                    'summary' => 'الأدنى :attribute',
                ],
                'sum' => [
                    'label' => 'المجموع',
                    'summary' => 'مجموع :attribute',
                ],
            ],
            'equals' => [
                'label' => [
                    'direct' => 'يساوي',
                    'inverse' => 'لا يساوي',
                ],
                'summary' => [
                    'direct' => ':attribute يساوي :number',
                    'inverse' => ':attribute لا يساوي :number',
                ],
            ],
            'form' => [
                'aggregate' => [
                    'label' => 'الإجمالي',
                ],
                'from' => [
                    'label' => 'من',
                ],
                'number' => [
                    'label' => 'الرقم',
                ],
                'to' => [
                    'label' => 'إلى',
                ],
            ],
            'is_between' => [
                'label' => [
                    'direct' => 'بين',
                    'inverse' => 'ليس بين',
                ],
                'summary' => [
                    'direct' => ':attribute بين :from و:to',
                    'inverse' => ':attribute ليس بين :from و:to',
                ],
            ],
            'is_max' => [
                'label' => [
                    'direct' => 'الحد الأقصى',
                    'inverse' => 'أكبر من',
                ],
                'summary' => [
                    'direct' => ':attribute حده الأقصى :number',
                    'inverse' => ':attribute أكبر من :number',
                ],
            ],
            'is_min' => [
                'label' => [
                    'direct' => 'الحد الأدنى',
                    'inverse' => 'أقل من',
                ],
                'summary' => [
                    'direct' => ':attribute حده الأدنى :number',
                    'inverse' => ':attribute أقل من :number',
                ],
            ],
        ],
        'text' => [
            'contains' => [
                'label' => [
                    'direct' => 'يحتوي على',
                    'inverse' => 'لا يحتوي على',
                ],
                'summary' => [
                    'direct' => ':attribute يحتوي على :text',
                    'inverse' => ':attribute لا يحتوي على :text',
                ],
            ],
            'ends_with' => [
                'label' => [
                    'direct' => 'ينتهي بـ',
                    'inverse' => 'لا ينتهي بـ',
                ],
                'summary' => [
                    'direct' => ':attribute ينتهي بـ :text',
                    'inverse' => ':attribute لا ينتهي بـ :text',
                ],
            ],
            'equals' => [
                'label' => [
                    'direct' => 'يساوي',
                    'inverse' => 'لا يساوي',
                ],
                'summary' => [
                    'direct' => ':attribute يساوي :text',
                    'inverse' => ':attribute لا يساوي :text',
                ],
            ],
            'form' => [
                'text' => [
                    'label' => 'النص',
                ],
            ],
            'starts_with' => [
                'label' => [
                    'direct' => 'يبدأ بـ',
                    'inverse' => 'لا يبدأ بـ',
                ],
                'summary' => [
                    'direct' => ':attribute يبدأ بـ :text',
                    'inverse' => ':attribute لا يبدأ بـ :text',
                ],
            ],
        ],
    ],
];
