<?php

declare(strict_types=1);

return [
    'login_form' => [
        'code' => [
            'actions' => [
                'resend' => [
                    'label' => 'Send a new code by email',
                    'notifications' => [
                        'resent' => [
                            'title' => "We've sent you a new code by email",
                        ],
                    ],
                ],
            ],
            'label' => 'Email verification code',
            'notifications' => [
                'sent' => [
                    'title' => 'Code sent',
                ],
            ],
        ],
        'label' => 'Send a code to your email',
    ],
    'management_schema' => [
        'actions' => [
            'below_content' => 'Receive a temporary code at your email address to verify your identity during login.',
            'label' => 'Email verification codes',
            'messages' => [
                'disabled' => 'Disabled',
                'enabled' => 'Enabled',
            ],
        ],
    ],
];
