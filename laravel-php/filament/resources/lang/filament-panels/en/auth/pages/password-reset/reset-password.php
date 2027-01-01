<?php

declare(strict_types=1);

return [
    'form' => [
        'actions' => [
            'reset' => [
                'label' => 'Reset password',
            ],
        ],
        'email' => [
            'label' => 'Email address',
        ],
        'password' => [
            'label' => 'Password',
        ],
        'password_confirmation' => [
            'label' => 'Confirm password',
        ],
        'token' => [
            'label' => 'Token',
        ],
    ],
    'heading' => 'Reset your password',
    'messages' => [
        'invalid' => 'This password reset link is invalid or has expired.',
    ],
    'notifications' => [
        'reset' => [
            'title' => 'Your password has been reset.',
        ],
    ],
    'title' => 'Reset your password',
];
