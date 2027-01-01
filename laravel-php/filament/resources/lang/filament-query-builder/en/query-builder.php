<?php

return [
    'actions' => [
        'add_rule' => [
            'label' => 'Add rule',
        ],
        'add_rule_group' => [
            'label' => 'Add group',
        ],
        'clone' => [
            'label' => 'Clone :label',
        ],
        'delete' => [
            'label' => 'Delete :label',
        ],
    ],
    'form' => [
        'or_groups' => [
            'block' => [
                'or' => 'or',
            ],
            'group' => [
                'description' => ':operator group',
                'label' => 'group',
            ],
        ],
        'rules' => [
            'combine' => 'Combine rules',
            'count' => ':count of :max rules',
            'item' => [
                'and' => 'and',
                'label' => ':label rule',
                'unavailable' => 'This rule is no longer available.',
            ],
            'match_all' => 'Match all rules',
            'match_any' => 'Match any rule',
        ],
    ],
    'item_separators' => [
        'and' => 'AND',
        'or' => 'OR',
    ],
    'label' => 'Query builder',
    'max_rules_reached_tooltip' => 'You can add up to :count rules.',
    'operators' => [
        'boolean' => [
            'is_true' => [
                'label' => [
                    'direct' => 'Is true',
                    'inverse' => 'Is false',
                ],
                'summary' => [
                    'direct' => ':attribute is true',
                    'inverse' => ':attribute is false',
                ],
            ],
        ],
        'date' => [
            'form' => [
                'date' => [
                    'label' => 'Date',
                ],
                'mode' => [
                    'label' => 'Date type',
                    'options' => [
                        'absolute' => 'Specific date',
                        'relative' => 'Rolling window',
                    ],
                ],
                'month' => [
                    'label' => 'Month',
                ],
                'preset' => [
                    'label' => 'Time period',
                ],
                'relative_unit' => [
                    'label' => 'Time unit',
                ],
                'relative_value' => [
                    'label' => 'How many',
                ],
                'tense' => [
                    'label' => 'Tense',
                    'options' => [
                        'future' => 'Future',
                        'past' => 'Past',
                    ],
                ],
                'year' => [
                    'label' => 'Year',
                ],
            ],
            'is_after' => [
                'label' => [
                    'direct' => 'Is after',
                    'inverse' => 'Is not after',
                ],
                'summary' => [
                    'direct' => ':attribute is after :date',
                    'inverse' => ':attribute is not after :date',
                ],
            ],
            'is_before' => [
                'label' => [
                    'direct' => 'Is before',
                    'inverse' => 'Is not before',
                ],
                'summary' => [
                    'direct' => ':attribute is before :date',
                    'inverse' => ':attribute is not before :date',
                ],
            ],
            'is_date' => [
                'label' => [
                    'direct' => 'Is date',
                    'inverse' => 'Is not date',
                ],
                'summary' => [
                    'direct' => ':attribute is :date',
                    'inverse' => ':attribute is not :date',
                ],
            ],
            'is_month' => [
                'label' => [
                    'direct' => 'Is month',
                    'inverse' => 'Is not month',
                ],
                'summary' => [
                    'direct' => ':attribute is :month',
                    'inverse' => ':attribute is not :month',
                ],
            ],
            'is_year' => [
                'label' => [
                    'direct' => 'Is year',
                    'inverse' => 'Is not year',
                ],
                'summary' => [
                    'direct' => ':attribute is :year',
                    'inverse' => ':attribute is not :year',
                ],
            ],
            'presets' => [
                'custom' => 'Custom',
                'next_2_weeks' => 'Next 2 weeks',
                'next_2_years' => 'Next 2 years',
                'next_5_years' => 'Next 5 years',
                'next_6_months' => 'Next 6 months',
                'next_decade' => 'Next decade',
                'next_hour' => 'Next hour',
                'next_minute' => 'Next minute',
                'next_month' => 'Next month',
                'next_quarter' => 'Next quarter',
                'next_week' => 'Next week',
                'next_year' => 'Next year',
                'past_2_weeks' => 'Past 2 weeks',
                'past_2_years' => 'Past 2 years',
                'past_5_years' => 'Past 5 years',
                'past_6_months' => 'Past 6 months',
                'past_decade' => 'Past decade',
                'past_hour' => 'Past hour',
                'past_minute' => 'Past minute',
                'past_month' => 'Past month',
                'past_quarter' => 'Past quarter',
                'past_week' => 'Past week',
                'past_year' => 'Past year',
                'this_decade' => 'This decade',
                'this_hour' => 'This hour',
                'this_minute' => 'This minute',
                'this_month' => 'This month',
                'this_quarter' => 'This quarter',
                'this_year' => 'This year',
                'today' => 'Today',
            ],
            'unit_labels' => [
                'day' => 'Days',
                'hour' => 'Hours',
                'minute' => 'Minutes',
                'month' => 'Months',
                'quarter' => 'Quarters',
                'second' => 'Seconds',
                'week' => 'Weeks',
                'year' => 'Years',
            ],
        ],
        'is_filled' => [
            'label' => [
                'direct' => 'Is filled',
                'inverse' => 'Is blank',
            ],
            'summary' => [
                'direct' => ':attribute is filled',
                'inverse' => ':attribute is blank',
            ],
        ],
        'number' => [
            'aggregates' => [
                'average' => [
                    'label' => 'Average',
                    'summary' => 'Average :attribute',
                ],
                'max' => [
                    'label' => 'Max',
                    'summary' => 'Max :attribute',
                ],
                'min' => [
                    'label' => 'Min',
                    'summary' => 'Min :attribute',
                ],
                'sum' => [
                    'label' => 'Sum',
                    'summary' => 'Sum of :attribute',
                ],
            ],
            'equals' => [
                'label' => [
                    'direct' => 'Equals',
                    'inverse' => 'Does not equal',
                ],
                'summary' => [
                    'direct' => ':attribute equals :number',
                    'inverse' => ':attribute does not equal :number',
                ],
            ],
            'form' => [
                'aggregate' => [
                    'label' => 'Aggregate',
                ],
                'from' => [
                    'label' => 'From',
                ],
                'number' => [
                    'label' => 'Number',
                ],
                'to' => [
                    'label' => 'To',
                ],
            ],
            'is_between' => [
                'label' => [
                    'direct' => 'Is between',
                    'inverse' => 'Is not between',
                ],
                'summary' => [
                    'direct' => ':attribute is between :from and :to',
                    'inverse' => ':attribute is not between :from and :to',
                ],
            ],
            'is_max' => [
                'label' => [
                    'direct' => 'Is maximum',
                    'inverse' => 'Is greater than',
                ],
                'summary' => [
                    'direct' => ':attribute is maximum :number',
                    'inverse' => ':attribute is greater than :number',
                ],
            ],
            'is_min' => [
                'label' => [
                    'direct' => 'Is minimum',
                    'inverse' => 'Is less than',
                ],
                'summary' => [
                    'direct' => ':attribute is minimum :number',
                    'inverse' => ':attribute is less than :number',
                ],
            ],
        ],
        'text' => [
            'contains' => [
                'label' => [
                    'direct' => 'Contains',
                    'inverse' => 'Does not contain',
                ],
                'summary' => [
                    'direct' => ':attribute contains :text',
                    'inverse' => ':attribute does not contain :text',
                ],
            ],
            'ends_with' => [
                'label' => [
                    'direct' => 'Ends with',
                    'inverse' => 'Does not end with',
                ],
                'summary' => [
                    'direct' => ':attribute ends with :text',
                    'inverse' => ':attribute does not end with :text',
                ],
            ],
            'equals' => [
                'label' => [
                    'direct' => 'Equals',
                    'inverse' => 'Does not equal',
                ],
                'summary' => [
                    'direct' => ':attribute equals :text',
                    'inverse' => ':attribute does not equal :text',
                ],
            ],
            'form' => [
                'text' => [
                    'label' => 'Text',
                ],
            ],
            'starts_with' => [
                'label' => [
                    'direct' => 'Starts with',
                    'inverse' => 'Does not start with',
                ],
                'summary' => [
                    'direct' => ':attribute starts with :text',
                    'inverse' => ':attribute does not start with :text',
                ],
            ],
        ],
    ],
];
