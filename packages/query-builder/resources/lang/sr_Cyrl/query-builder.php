<?php

declare(strict_types=1);

return [

    'label' => 'Израда упита',

    'form' => [

        'operator' => [
            'label' => 'Оператор',
        ],

        'or_groups' => [

            'label' => 'Група',

            'group' => [
                'label' => 'Група',
            ],

            'block' => [
                'label' => 'Или (OR)',
                'picker_group' => 'Логика',
                'or' => 'OR',
            ],

        ],

        'rules' => [

            'label' => 'Правила',

            'item' => [
                'and' => 'AND',
            ],

        ],

    ],

    'no_rules' => '(Без правила)',

    'max_rules_reached_tooltip' => 'Достигли сте највећи број правила (:count).',

    'item_separators' => [
        'and' => 'AND',
        'or' => 'OR',
    ],

    'operators' => [

        'is_filled' => [

            'label' => [
                'direct' => 'Има вредност',
                'inverse' => 'Нема вредност',
            ],

            'summary' => [
                'direct' => ':attribute има вредност',
                'inverse' => ':attribute нема вредност',
            ],

        ],

        'boolean' => [

            'is_true' => [

                'label' => [
                    'direct' => 'Исправо',
                    'inverse' => 'Није исправно',
                ],

                'summary' => [
                    'direct' => ':attribute је исправан',
                    'inverse' => ':attribute није исправан',
                ],

            ],

        ],

        'date' => [

            'is_after' => [

                'label' => [
                    'direct' => 'Долази после',
                    'inverse' => 'Не долази после',
                ],

                'summary' => [
                    'direct' => ':attribute долази после :date',
                    'inverse' => ':attribute не долази после :date',
                ],

            ],

            'is_before' => [

                'label' => [
                    'direct' => 'Долази пре',
                    'inverse' => 'Не долази пре',
                ],

                'summary' => [
                    'direct' => ':attribute долази пре :date',
                    'inverse' => ':attribute не долази пре :date',
                ],

            ],

            'is_date' => [

                'label' => [
                    'direct' => 'Датум',
                    'inverse' => 'Није датум',
                ],

                'summary' => [
                    'direct' => ':attribute је датум :date',
                    'inverse' => ':attribute није датум :date',
                ],

            ],

            'is_month' => [

                'label' => [
                    'direct' => 'Месец',
                    'inverse' => 'Није месец',
                ],

                'summary' => [
                    'direct' => ':attribute је :month',
                    'inverse' => ':attribute није :month',
                ],

            ],

            'is_year' => [

                'label' => [
                    'direct' => 'Година',
                    'inverse' => 'Није година',
                ],

                'summary' => [
                    'direct' => ':attribute је :year',
                    'inverse' => ':attribute није :year',
                ],

            ],

            'unit_labels' => [
                'second' => 'Секунде',
                'minute' => 'Минути',
                'hour' => 'Сати',
                'day' => 'Дани',
                'week' => 'Недеље',
                'month' => 'Месеци',
                'quarter' => 'Квартали',
                'year' => 'Године',
            ],

            'presets' => [
                'past_decade' => 'Последња деценија',
                'past_5_years' => 'Последњих 5 година',
                'past_2_years' => 'Последње 2 године',
                'past_year' => 'Последња година',
                'past_6_months' => 'Последњих 6 месеци',
                'past_quarter' => 'Последњи квартал',
                'past_month' => 'Последњи месец',
                'past_2_weeks' => 'Последње 2 недеље',
                'past_week' => 'Последња недеља',
                'past_hour' => 'Последњи сат',
                'past_minute' => 'Последњи минут',
                'this_decade' => 'Ова деценија',
                'this_year' => 'Ова година',
                'this_quarter' => 'Овај квартал',
                'this_month' => 'Овај месец',
                'today' => 'Данас',
                'this_hour' => 'Овај сат',
                'this_minute' => 'Овај минут',
                'next_minute' => 'Следећи минут',
                'next_hour' => 'Следећи сат',
                'next_week' => 'Следећа недеља',
                'next_2_weeks' => 'Следеће 2 недеље',
                'next_month' => 'Следећи месец',
                'next_quarter' => 'Следећи квартал',
                'next_6_months' => 'Следећих 6 месеци',
                'next_year' => 'Следећа година',
                'next_2_years' => 'Следеће 2 године',
                'next_5_years' => 'Следећих 5 година',
                'next_decade' => 'Следећа деценија',
                'custom' => 'Прилагођено',
            ],

            'form' => [

                'date' => [
                    'label' => 'Датум',
                ],

                'month' => [
                    'label' => 'Месец',
                ],

                'year' => [
                    'label' => 'Година',
                ],

                'mode' => [

                    'label' => 'Врста датума',

                    'options' => [
                        'absolute' => 'Одређени датум',
                        'relative' => 'Покретни период',
                    ],

                ],

                'preset' => [
                    'label' => 'Временски период',
                ],

                'relative_value' => [
                    'label' => 'Колико',
                ],

                'relative_unit' => [
                    'label' => 'Јединица времена',
                ],

                'tense' => [

                    'label' => 'Смер',

                    'options' => [
                        'past' => 'Прошлост',
                        'future' => 'Будућност',
                    ],

                ],

            ],

        ],

        'number' => [

            'equals' => [

                'label' => [
                    'direct' => 'Једнако',
                    'inverse' => 'Неједнако',
                ],

                'summary' => [
                    'direct' => ':attribute је :number',
                    'inverse' => ':attribute није :number',
                ],

            ],

            'is_max' => [

                'label' => [
                    'direct' => 'Највећи',
                    'inverse' => 'Већи је од',
                ],

                'summary' => [
                    'direct' => ':attribute је највећи :number',
                    'inverse' => ':attribute је већи од :number',
                ],

            ],

            'is_min' => [

                'label' => [
                    'direct' => 'Најмањи',
                    'inverse' => 'Мањи је од',
                ],

                'summary' => [
                    'direct' => ':attribute је најмањи :number',
                    'inverse' => ':attribute је мањи од :number',
                ],

            ],

            'aggregates' => [

                'average' => [
                    'label' => 'Просечан',
                    'summary' => 'Просек :attribute',
                ],

                'max' => [
                    'label' => 'Највећи',
                    'summary' => 'Највећи :attribute',
                ],

                'min' => [
                    'label' => 'Најмањи',
                    'summary' => 'Најмањи :attribute',
                ],

                'sum' => [
                    'label' => 'Збир',
                    'summary' => 'Sum of :attribute',
                ],

            ],

            'form' => [

                'aggregate' => [
                    'label' => 'Агрегирано',
                ],

                'number' => [
                    'label' => 'Број',
                ],

            ],

        ],

        'relationship' => [

            'equals' => [

                'label' => [
                    'direct' => 'Има',
                    'inverse' => 'Нема',
                ],

                'summary' => [
                    'direct' => 'Има :count :relationship',
                    'inverse' => 'Нема :count :relationship',
                ],

            ],

            'has_max' => [

                'label' => [
                    'direct' => 'Има највише',
                    'inverse' => 'Има више од',
                ],

                'summary' => [
                    'direct' => 'Има највише :count :relationship',
                    'inverse' => 'Има више од :count :relationship',
                ],

            ],

            'has_min' => [

                'label' => [
                    'direct' => 'Има најмање',
                    'inverse' => 'Има мање од',
                ],

                'summary' => [
                    'direct' => 'Има најмање :count :relationship',
                    'inverse' => 'Има мање од :count :relationship',
                ],

            ],

            'is_empty' => [

                'label' => [
                    'direct' => 'Не садржи податке',
                    'inverse' => 'Садржи податке',
                ],

                'summary' => [
                    'direct' => ':relationship је празно',
                    'inverse' => ':relationship није празно',
                ],

            ],

            'is_related_to' => [

                'label' => [

                    'single' => [
                        'direct' => 'Јесте',
                        'inverse' => 'Није',
                    ],

                    'multiple' => [
                        'direct' => 'Садржи',
                        'inverse' => 'Не садржи',
                    ],

                ],

                'summary' => [

                    'single' => [
                        'direct' => ':relationship је :values',
                        'inverse' => ':relationship није :values',
                    ],

                    'multiple' => [
                        'direct' => ':relationship садржи :values',
                        'inverse' => ':relationship не садржи :values',
                    ],

                    'values_glue' => [
                        0 => ', ',
                        'final' => ' или ',
                    ],

                ],

                'form' => [

                    'value' => [
                        'label' => 'Вредност',
                    ],

                    'values' => [
                        'label' => 'Вредности',
                    ],

                ],

            ],

            'form' => [

                'count' => [
                    'label' => 'Број',
                ],

            ],

        ],

        'select' => [

            'is' => [

                'label' => [
                    'direct' => 'Је',
                    'inverse' => 'Није',
                ],

                'summary' => [
                    'direct' => ':attribute је :values',
                    'inverse' => ':attribute није :values',
                    'values_glue' => [
                        ', ',
                        'final' => ' или ',
                    ],
                ],

                'form' => [

                    'value' => [
                        'label' => 'Вредност',
                    ],

                    'values' => [
                        'label' => 'Вредности',
                    ],

                ],

            ],

        ],

        'text' => [

            'contains' => [

                'label' => [
                    'direct' => 'Садржи',
                    'inverse' => 'Не садржи',
                ],

                'summary' => [
                    'direct' => ':attribute садржи :text',
                    'inverse' => ':attribute не садржи :text',
                ],

            ],

            'ends_with' => [

                'label' => [
                    'direct' => 'Завршава са',
                    'inverse' => 'Не завршава са',
                ],

                'summary' => [
                    'direct' => ':attribute завршава са :text',
                    'inverse' => ':attribute не завршава са :text',
                ],

            ],

            'equals' => [

                'label' => [
                    'direct' => 'Једнако',
                    'inverse' => 'Различито',
                ],

                'summary' => [
                    'direct' => ':attribute исто као :text',
                    'inverse' => ':attribute различито од :text',
                ],

            ],

            'starts_with' => [

                'label' => [
                    'direct' => 'Почиње са',
                    'inverse' => 'Не почиње са',
                ],

                'summary' => [
                    'direct' => ':attribute почиње са :text',
                    'inverse' => ':attribute не почиње са :text',
                ],

            ],

            'form' => [

                'text' => [
                    'label' => 'Текст',
                ],

            ],

        ],

    ],

    'actions' => [

        'add_rule' => [
            'label' => 'Дода правило',
        ],

        'add_rule_group' => [
            'label' => 'Дода групу пра',
        ],

    ],

];
