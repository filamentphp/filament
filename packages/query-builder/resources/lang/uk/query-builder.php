<?php

declare(strict_types=1);

return [

    'label' => 'Конструктор запитів',

    'form' => [

        'operator' => [
            'label' => 'Оператор',
        ],

        'or_groups' => [

            'label' => 'Групи',

            'group' => [
                'label' => 'Група',
            ],

            'block' => [
                'label' => 'Умова АБО',
                'picker_group' => 'Логіка',
                'or' => 'АБО',
            ],

        ],

        'rules' => [

            'label' => 'Правила',

            'item' => [
                'and' => 'ТА',
            ],

        ],

    ],

    'no_rules' => '(Правила відсутні)',

    'max_rules_reached_tooltip' => 'Досягнуто максимальної кількості правил: :count.',

    'item_separators' => [
        'and' => 'ТА',
        'or' => 'АБО',
    ],

    'operators' => [

        'is_filled' => [

            'label' => [
                'direct' => 'Заповнений',
                'inverse' => 'Не заповнений',
            ],

            'summary' => [
                'direct' => ':attribute заповнений',
                'inverse' => ':attribute не заповнений',
            ],

        ],

        'boolean' => [

            'is_true' => [

                'label' => [
                    'direct' => 'Правда',
                    'inverse' => 'Неправда',
                ],

                'summary' => [
                    'direct' => ':attribute правда',
                    'inverse' => ':attribute неправда',
                ],

            ],

        ],

        'date' => [

            'is_after' => [

                'label' => [
                    'direct' => 'Пізніше',
                    'inverse' => 'Не пізніше',
                ],

                'summary' => [
                    'direct' => ':attribute пізніше :date',
                    'inverse' => ':attribute не пізніше :date',
                ],

            ],

            'is_before' => [

                'label' => [
                    'direct' => 'Раніше',
                    'inverse' => 'Не раніше',
                ],

                'summary' => [
                    'direct' => ':attribute раніше :date',
                    'inverse' => ':attribute не раніше :date',
                ],

            ],

            'is_date' => [

                'label' => [
                    'direct' => 'Є датою',
                    'inverse' => 'Не є датою',
                ],

                'summary' => [
                    'direct' => ':attribute є :date',
                    'inverse' => ':attribute не є :date',
                ],

            ],

            'is_month' => [

                'label' => [
                    'direct' => 'Є місяцем',
                    'inverse' => 'Не є місяцем',
                ],

                'summary' => [
                    'direct' => ':attribute є :month',
                    'inverse' => ':attribute не є :month',
                ],

            ],

            'is_year' => [

                'label' => [
                    'direct' => 'Є роком',
                    'inverse' => 'Не є роком',
                ],

                'summary' => [
                    'direct' => ':attribute є :year',
                    'inverse' => ':attribute не є :year',
                ],

            ],

            'unit_labels' => [
                'second' => 'Секунди',
                'minute' => 'Хвилини',
                'hour' => 'Години',
                'day' => 'Дні',
                'week' => 'Тижні',
                'month' => 'Місяці',
                'quarter' => 'Квартали',
                'year' => 'Роки',
            ],

            'presets' => [
                'past_decade' => 'Останнє десятиліття',
                'past_5_years' => 'Останні 5 років',
                'past_2_years' => 'Останні 2 роки',
                'past_year' => 'Останній рік',
                'past_6_months' => 'Останні 6 місяців',
                'past_quarter' => 'Останній квартал',
                'past_month' => 'Останній місяць',
                'past_2_weeks' => 'Останні 2 тижні',
                'past_week' => 'Останній тиждень',
                'past_hour' => 'Остання година',
                'past_minute' => 'Остання хвилина',
                'this_decade' => 'Поточне десятиліття',
                'this_year' => 'Поточний рік',
                'this_quarter' => 'Поточний квартал',
                'this_month' => 'Поточний місяць',
                'today' => 'Сьогодні',
                'this_hour' => 'Поточна година',
                'this_minute' => 'Поточна хвилина',
                'next_minute' => 'Наступна хвилина',
                'next_hour' => 'Наступна година',
                'next_week' => 'Наступний тиждень',
                'next_2_weeks' => 'Наступні 2 тижні',
                'next_month' => 'Наступний місяць',
                'next_quarter' => 'Наступний квартал',
                'next_6_months' => 'Наступні 6 місяців',
                'next_year' => 'Наступний рік',
                'next_2_years' => 'Наступні 2 роки',
                'next_5_years' => 'Наступні 5 років',
                'next_decade' => 'Наступне десятиліття',
                'custom' => 'Власний період',
            ],

            'form' => [

                'date' => [
                    'label' => 'Дата',
                ],

                'month' => [
                    'label' => 'Місяць',
                ],

                'year' => [
                    'label' => 'Рік',
                ],

                'mode' => [

                    'label' => 'Тип дати',

                    'options' => [
                        'absolute' => 'Конкретна дата',
                        'relative' => 'Ковзний період',
                    ],

                ],

                'preset' => [
                    'label' => 'Період',
                ],

                'relative_value' => [
                    'label' => 'Кількість',
                ],

                'relative_unit' => [
                    'label' => 'Одиниця часу',
                ],

                'tense' => [

                    'label' => 'Напрямок часу',

                    'options' => [
                        'past' => 'Минуле',
                        'future' => 'Майбутнє',
                    ],

                ],

            ],

        ],

        'number' => [

            'equals' => [

                'label' => [
                    'direct' => 'Дорівнює',
                    'inverse' => 'Не дорівнює',
                ],

                'summary' => [
                    'direct' => ':attribute дорівнює :number',
                    'inverse' => ':attribute не дорівнює :number',
                ],

            ],

            'is_max' => [

                'label' => [
                    'direct' => 'Не більше',
                    'inverse' => 'Більше ніж',
                ],

                'summary' => [
                    'direct' => ':attribute не більше :number',
                    'inverse' => ':attribute більше ніж :number',
                ],

            ],

            'is_min' => [

                'label' => [
                    'direct' => 'Не менше',
                    'inverse' => 'Менше ніж',
                ],

                'summary' => [
                    'direct' => ':attribute не менше :number',
                    'inverse' => ':attribute менше ніж :number',
                ],

            ],

            'aggregates' => [

                'average' => [
                    'label' => 'Середнє',
                    'summary' => 'Середнє :attribute',
                ],

                'max' => [
                    'label' => 'Максимум',
                    'summary' => 'Максимум :attribute',
                ],

                'min' => [
                    'label' => 'Мінімум',
                    'summary' => 'Мінімум :attribute',
                ],

                'sum' => [
                    'label' => 'Сума',
                    'summary' => 'Сума :attribute',
                ],

            ],

            'form' => [

                'aggregate' => [
                    'label' => 'Агрегація',
                ],

                'number' => [
                    'label' => 'Число',
                ],

            ],

        ],

        'relationship' => [

            'equals' => [

                'label' => [
                    'direct' => 'Має',
                    'inverse' => 'Не має',
                ],

                'summary' => [
                    'direct' => 'Має :count :relationship',
                    'inverse' => 'Не має :count :relationship',
                ],

            ],

            'has_max' => [

                'label' => [
                    'direct' => 'Має максимум',
                    'inverse' => 'Має більше ніж',
                ],

                'summary' => [
                    'direct' => 'Має максимум :count :relationship',
                    'inverse' => 'Має більше ніж :count :relationship',
                ],

            ],

            'has_min' => [

                'label' => [
                    'direct' => 'Має мінімум',
                    'inverse' => 'Має менше ніж',
                ],

                'summary' => [
                    'direct' => 'Має мінімум :count :relationship',
                    'inverse' => 'Має менше ніж :count :relationship',
                ],

            ],

            'is_empty' => [

                'label' => [
                    'direct' => 'Порожній',
                    'inverse' => 'Непорожній',
                ],

                'summary' => [
                    'direct' => ':relationship порожній',
                    'inverse' => ':relationship непорожній',
                ],

            ],

            'is_related_to' => [

                'label' => [

                    'single' => [
                        'direct' => 'Є',
                        'inverse' => 'Не є',
                    ],

                    'multiple' => [
                        'direct' => 'Містить',
                        'inverse' => 'Не містить',
                    ],

                ],

                'summary' => [

                    'single' => [
                        'direct' => ':relationship є :values',
                        'inverse' => ':relationship не є :values',
                    ],

                    'multiple' => [
                        'direct' => ':relationship містить :values',
                        'inverse' => ':relationship не містить :values',
                    ],

                    'values_glue' => [
                        0 => ', ',
                        'final' => ' або ',
                    ],

                ],

                'form' => [

                    'value' => [
                        'label' => 'Значення',
                    ],

                    'values' => [
                        'label' => 'Значення',
                    ],

                ],

            ],

            'form' => [

                'count' => [
                    'label' => 'Кількість',
                ],

            ],

        ],

        'select' => [

            'is' => [

                'label' => [
                    'direct' => 'Є',
                    'inverse' => 'Не є',
                ],

                'summary' => [
                    'direct' => ':attribute є :values',
                    'inverse' => ':attribute не є :values',
                    'values_glue' => [
                        ', ',
                        'final' => ' або ',
                    ],
                ],

                'form' => [

                    'value' => [
                        'label' => 'Значення',
                    ],

                    'values' => [
                        'label' => 'Значення',
                    ],

                ],

            ],

        ],

        'text' => [

            'contains' => [

                'label' => [
                    'direct' => 'Містить',
                    'inverse' => 'Не містить',
                ],

                'summary' => [
                    'direct' => ':attribute містить :text',
                    'inverse' => ':attribute не містить :text',
                ],

            ],

            'ends_with' => [

                'label' => [
                    'direct' => 'Закінчується на',
                    'inverse' => 'Не закінчується на',
                ],

                'summary' => [
                    'direct' => ':attribute закінчується на :text',
                    'inverse' => ':attribute не закінчується на :text',
                ],

            ],

            'equals' => [

                'label' => [
                    'direct' => 'Дорівнює',
                    'inverse' => 'Не дорівнює',
                ],

                'summary' => [
                    'direct' => ':attribute дорівнює :text',
                    'inverse' => ':attribute не дорівнює :text',
                ],

            ],

            'starts_with' => [

                'label' => [
                    'direct' => 'Починається з',
                    'inverse' => 'Не починається з',
                ],

                'summary' => [
                    'direct' => ':attribute починається з :text',
                    'inverse' => ':attribute не починається з :text',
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
            'label' => 'Додати правило',
        ],

        'add_rule_group' => [
            'label' => 'Додати групу правил',
        ],

    ],

];
