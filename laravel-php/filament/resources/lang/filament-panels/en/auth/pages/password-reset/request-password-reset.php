<?php

declare(strict_types=1);

return [
    'actions' => [
        'login' => [
            'label' => 'Back to login',
        ],
    ],
    'form' => [
        'actions' => [
            'request' => [
                'label' => 'Send email',
            ],
        ],
        'email' => [
            'label' => 'Email address',
        ],
    ],
    'heading' => 'Forgot password?',
    'notifications' => [
        'sent' => [
            'body' => "If your account doesn't exist, you will not receive the email.",
            'title' => 'We have emailed your password reset link.',
        ],
    ],
    'title' => 'Forgot password?',
];
