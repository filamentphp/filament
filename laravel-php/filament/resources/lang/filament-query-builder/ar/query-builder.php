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
