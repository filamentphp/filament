<?php

declare(strict_types=1);

return [

    'label' => 'Sörov yaratuvçi',

    'form' => [

        'operator' => [
            'label' => 'Operator',
        ],

        'or_groups' => [

            'label' => 'Guruhlar',

            'group' => [
                'label' => 'Guruh',
            ],

            'block' => [
                'label' => 'Ajraliş (YOKI)',
                'picker_group' => 'Mantiq',
                'or' => 'yoki',
            ],

        ],

        'rules' => [

            'label' => 'Qoidalar',

            'item' => [
                'and' => 'VA',
            ],

        ],

    ],

    'no_rules' => '(Qoidalar yöq)',

    'max_rules_reached_tooltip' => 'Qoidalar soni eng köpi bilan :count ta bölişi mumkin.',

    'item_separators' => [
        'and' => 'VA',
        'or' => 'YOKI',
    ],

    'operators' => [

        'is_filled' => [

            'label' => [
                'direct' => 'Töldirilgan bölsa',
                'inverse' => 'Böş bölsa',
            ],

            'summary' => [
                'direct' => ':attribute tölgan bölsa',
                'inverse' => ':attribute böş bölsa',
            ],

        ],

        'boolean' => [

            'is_true' => [

                'label' => [
                    'direct' => 'Rost bölsa',
                    'inverse' => 'Yolğon bölsa',
                ],

                'summary' => [
                    'direct' => ':attribute rost bölsa',
                    'inverse' => ':attribute yolğon bölsa',
                ],

            ],

        ],

        'date' => [

            'is_after' => [

                'label' => [
                    'direct' => 'Keyin',
                    'inverse' => 'Keyin emas',
                ],

                'summary' => [
                    'direct' => ':date dan keyin :attribute bölsa',
                    'inverse' => ':date :attribute dan keyin bölmasa',
                ],

            ],

            'is_before' => [

                'label' => [
                    'direct' => 'Oldin bölsa',
                    'inverse' => 'Oldin bölmasa',
                ],

                'summary' => [
                    'direct' => ':date dan oldin :attribute bölsa',
                    'inverse' => ':date :attribute dan oldin bölmasa',
                ],

            ],

            'is_date' => [

                'label' => [
                    'direct' => 'Sana bölsa',
                    'inverse' => 'Sana bölmasa',
                ],

                'summary' => [
                    'direct' => ':attribute :date bölsa',
                    'inverse' => ':attribute :date bölmasa',
                ],

            ],

            'is_month' => [

                'label' => [
                    'direct' => 'Oy bölsa',
                    'inverse' => 'Oy bölmasa',
                ],

                'summary' => [
                    'direct' => ':attribute :month bölsa',
                    'inverse' => ':attribute :month bölmasa',
                ],

            ],

            'is_year' => [

                'label' => [
                    'direct' => 'Yil bölsa',
                    'inverse' => 'Yil bölmasa',
                ],

                'summary' => [
                    'direct' => ':attribute :year bölsa',
                    'inverse' => ':attribute :year bölmasa',
                ],

            ],

            'unit_labels' => [
                'second' => 'Soniya',
                'minute' => 'Daqiqa',
                'hour' => 'Soat',
                'day' => 'Kun',
                'week' => 'Hafta',
                'month' => 'Oy',
                'quarter' => 'Çorak',
                'year' => 'Yil',
            ],

            'presets' => [
                'past_decade' => 'Sönggi ön yil',
                'past_5_years' => 'Sönggi 5 yil',
                'past_2_years' => 'Sönggi 2 yil',
                'past_year' => 'Sönggi bir yil',
                'past_6_months' => 'Sönggi 6 oy',
                'past_quarter' => 'Sönggi çorak',
                'past_month' => 'Sönggi bir oy',
                'past_2_weeks' => 'Sönggi 2 hafta',
                'past_week' => 'Sönggi bir hafta',
                'past_hour' => 'Sönggi bir soat',
                'past_minute' => 'Sönggi bir daqiqa',
                'this_decade' => 'Şu ön yillik',
                'this_year' => 'Şu yil',
                'this_quarter' => 'Şu çorak',
                'this_month' => 'Şu oy',
                'today' => 'Bugun',
                'this_hour' => 'Şu soat',
                'this_minute' => 'Şu daqiqa',
                'next_minute' => 'Keyingi daqiqa',
                'next_hour' => 'Keyingi soat',
                'next_week' => 'Keyingi hafta',
                'next_2_weeks' => 'Keyingi 2 hafta',
                'next_month' => 'Keyingi oy',
                'next_quarter' => 'Keyingi çorak',
                'next_6_months' => 'Keyingi 6 oy',
                'next_year' => 'Keyingi yil',
                'next_2_years' => 'Keyingi 2 yil',
                'next_5_years' => 'Keyingi 5 yil',
                'next_decade' => 'Keyingi ön yil',
                'custom' => 'Boşqa',
            ],

            'form' => [

                'date' => [
                    'label' => 'Sana',
                ],

                'month' => [
                    'label' => 'Oy',
                ],

                'year' => [
                    'label' => 'Yil',
                ],

                'mode' => [

                    'label' => 'Sana turi',

                    'options' => [
                        'absolute' => 'Aniq sana',
                        'relative' => 'Nisbiy davr',
                    ],

                ],

                'preset' => [
                    'label' => 'Vaqt oraliği',
                ],

                'relative_value' => [
                    'label' => 'Neçta',
                ],

                'relative_unit' => [
                    'label' => 'Vaqt birligi',
                ],

                'tense' => [

                    'label' => 'Zamon',

                    'options' => [
                        'past' => 'Ötgan',
                        'future' => 'Kelasi',
                    ],

                ],

            ],

        ],

        'number' => [

            'equals' => [

                'label' => [
                    'direct' => 'Teng',
                    'inverse' => 'Teng emas',
                ],

                'summary' => [
                    'direct' => ':attribute teng :number ga ',
                    'inverse' => ':attribute teng emas :number ga',
                ],

            ],

            'is_max' => [

                'label' => [
                    'direct' => 'Maksimal bölsa',
                    'inverse' => 'Dan katta bölsa',
                ],

                'summary' => [
                    'direct' => ':attribute maksimal :number',
                    'inverse' => ':attribute :number dan katta',
                ],

            ],

            'is_min' => [

                'label' => [
                    'direct' => 'Minimal',
                    'inverse' => 'Dan kiçkina',
                ],

                'summary' => [
                    'direct' => ':attribute minimal :number',
                    'inverse' => ':attribute :number dan kiçkina',
                ],

            ],

            'aggregates' => [

                'average' => [
                    'label' => 'Örtaça',
                    'summary' => 'Örtaça :attribute',
                ],

                'max' => [
                    'label' => 'Maksimal',
                    'summary' => 'Maksimal :attribute',
                ],

                'min' => [
                    'label' => 'Minimal',
                    'summary' => 'Minimal :attribute',
                ],

                'sum' => [
                    'label' => 'Umumiy natija (SUM)',
                    'summary' => 'Umumiy natija (SUM) :attribute',
                ],

            ],

            'form' => [

                'aggregate' => [
                    'label' => 'Agregat',
                ],

                'number' => [
                    'label' => 'Raqam',
                ],

            ],

        ],

        'relationship' => [

            'equals' => [

                'label' => [
                    'direct' => 'Mavjud',
                    'inverse' => 'Mavjud emas',
                ],

                'summary' => [
                    'direct' => ':relationship mavjud :count ta',
                    'inverse' => ':relationship mavjud emas :count',
                ],

            ],

            'has_max' => [

                'label' => [
                    'direct' => 'Maksimalga ega',
                    'inverse' => 'Dan ortiq',
                ],

                'summary' => [
                    'direct' => ':relationship :count maksimalga ega',
                    'inverse' => ':relationship :count dan ortiq',
                ],

            ],

            'has_min' => [

                'label' => [
                    'direct' => 'Minimalga ega',
                    'inverse' => 'Dan kam',
                ],

                'summary' => [
                    'direct' => ':relationship :count minimalga ega',
                    'inverse' => ':count :relationship dan ortiq',
                ],

            ],

            'is_empty' => [

                'label' => [
                    'direct' => 'Böş bölsa',
                    'inverse' => 'Böş bölmasa',
                ],

                'summary' => [
                    'direct' => ':relationship böş',
                    'inverse' => ':relationship böş emas',
                ],

            ],

            'is_related_to' => [

                'label' => [

                    'single' => [
                        'direct' => 'Hisoblanadi',
                        'inverse' => 'Hisoblanmaydi',
                    ],

                    'multiple' => [
                        'direct' => 'Öz içiga oladi',
                        'inverse' => 'Öz içiga olmaydi',
                    ],

                ],

                'summary' => [

                    'single' => [
                        'direct' => ':values :relationship',
                        'inverse' => ':values :relationship emas',
                    ],

                    'multiple' => [
                        'direct' => ':relationship :values ni öz içiga oladi',
                        'inverse' => ':relationship :values ni öz içiga olmaydi',
                    ],

                    'values_glue' => [
                        0 => ', ',
                        'final' => ' yoki ',
                    ],

                ],

                'form' => [

                    'value' => [
                        'label' => 'Qiymat',
                    ],

                    'values' => [
                        'label' => 'Qiymatlar',
                    ],

                ],

            ],

            'form' => [

                'count' => [
                    'label' => 'Soni',
                ],

            ],

        ],

        'select' => [

            'is' => [

                'label' => [
                    'direct' => 'Hisoblanadi',
                    'inverse' => 'Hisoblanmaydi',
                ],

                'summary' => [
                    'direct' => ':attribute :values hisoblanadi',
                    'inverse' => ':attribute :values hisoblanmaydi',
                    'values_glue' => [
                        ', ',
                        'final' => ' yoki ',
                    ],
                ],

                'form' => [

                    'value' => [
                        'label' => 'Qiymat',
                    ],

                    'values' => [
                        'label' => 'Qiymatlar',
                    ],

                ],

            ],

        ],

        'text' => [

            'contains' => [

                'label' => [
                    'direct' => 'Öz içiga oladi',
                    'inverse' => 'Öz içiga olmagan',
                ],

                'summary' => [
                    'direct' => ':attribute :text ni öz içiga oladi',
                    'inverse' => ':attribute :text öz içiga olmaydi',
                ],

            ],

            'ends_with' => [

                'label' => [
                    'direct' => 'Bilan tugaydi',
                    'inverse' => 'Bilan tugamaydi',
                ],

                'summary' => [
                    'direct' => ':attribute :text bilan tugaydi',
                    'inverse' => ':attribute :text bilan tugamaydi',
                ],

            ],

            'equals' => [

                'label' => [
                    'direct' => 'Teng',
                    'inverse' => 'Teng emas',
                ],

                'summary' => [
                    'direct' => ':attribute :text ga teng',
                    'inverse' => ':attribute :text ga teng emas',
                ],

            ],

            'starts_with' => [

                'label' => [
                    'direct' => 'Bilan boşlanadi',
                    'inverse' => 'Bilan boşlanmaydi',
                ],

                'summary' => [
                    'direct' => ':attribute :text bilan boşlanadi',
                    'inverse' => ':attribute :text bilan boşlanmaydi',
                ],

            ],

            'form' => [

                'text' => [
                    'label' => 'Matn',
                ],

            ],

        ],

    ],

    'actions' => [

        'add_rule' => [
            'label' => 'Qoida qöşiş',
        ],

        'add_rule_group' => [
            'label' => 'Qoida guruhini qöşiş',
        ],

    ],

];
