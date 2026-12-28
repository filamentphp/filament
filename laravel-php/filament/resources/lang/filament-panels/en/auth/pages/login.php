<?php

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
    'title' => 'Sign in',
];
