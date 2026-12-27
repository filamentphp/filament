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
