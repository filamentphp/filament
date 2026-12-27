export default {
    rules: {
        'at-rule-no-unknown': [
            true,
            {
                ignoreAtRules: [
                    'apply',
                    'custom-variant',
                    'plugin',
                    'reference',
                    'source',
                    'theme',
                    'utility',
                    'variant',
                ],
            },
        ],
        'block-no-empty': true,
        'color-no-invalid-hex': true,
        'declaration-block-no-duplicate-properties': [
            true,
            { ignore: ['consecutive-duplicates-with-different-values'] },
        ],
        'declaration-block-no-shorthand-property-overrides': true,
        'function-calc-no-unspaced-operator': true,
        'property-no-unknown': true,
        'selector-pseudo-class-no-unknown': true,
        'selector-pseudo-element-no-unknown': true,
        'unit-no-unknown': true,
    },
}
