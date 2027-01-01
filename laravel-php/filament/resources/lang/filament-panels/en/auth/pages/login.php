<?php

declare(strict_types=1);

return [
    'actions' => [
        'register' => [
            'before' => 'Or',
            'label' => 'sign up for an account',
        ],
        'request_password_reset' => [
            'label' => 'Forgot password?',
        ],
    ],
    'form' => [
        'actions' => [
            'authenticate' => [
                'label' => 'Sign in',
            ],
        ],
        'email' => [
            'label' => 'Email address',
        ],
        'password' => [
            'label' => 'Password',
        ],
        'remember' => [
            'label' => 'Remember me',
        ],
    ],
    'heading' => 'Sign in',
    'messages' => [
        'failed' => 'These credentials do not match our records.',
    ],
    'multi_factor' => [
        'form' => [
            'actions' => [
                'authenticate' => [
                    'label' => 'Confirm sign in',
                ],
            ],
            'provider' => [
                'label' => 'How would you like to verify?',
            ],
        ],
        'heading' => 'Verify your identity',
        'subheading' => 'To continue signing in, you need to verify your identity.',
        'title' => 'Verify your identity',
    ],
    'title' => 'Sign in',
];
