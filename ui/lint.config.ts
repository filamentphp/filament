export default {
    plugins: ['typescript' as const, 'unicorn' as const, 'oxc' as const],
    rules: {
        'prefer-const': 'error' as const,
        'no-else-return': 'error' as const,
        'typescript/consistent-type-imports': [
            'error',
            { disallowTypeAnnotations: false },
        ] satisfies ['error', object],
        // Ambient virtual modules need a declaration reference, not a runtime import.
        'typescript/triple-slash-reference': [
            'error',
            { path: 'always' as const },
        ] satisfies ['error', object],
        'no-restricted-imports': [
            'error',
            {
                paths: [
                    {
                        name: '@ui-sdk/react/tooltip',
                        message:
                            'Use `withTooltip()` from `react/tooltip.tsx`, so every tooltip shares one look.',
                    },
                ],
            },
        ] satisfies ['error', object],
        'typescript/no-floating-promises': [
            'error',
            {
                // Node's test runner owns these promises, including their failures.
                allowForKnownSafeCalls: [
                    { from: 'package' as const, package: 'node', name: 'test' },
                ],
            },
        ] satisfies ['error', object],
    },
    overrides: [
        {
            files: ['react/tooltip.tsx'],
            rules: {
                'no-restricted-imports': 'off' as const,
            },
        },
        {
            files: ['**/*.js', '**/*.mjs'],
            rules: {
                // Unchecked JavaScript can interpolate values whose types are unknown.
                'typescript/restrict-template-expressions': 'off' as const,
            },
        },
    ],
}
