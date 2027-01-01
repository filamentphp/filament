<?php

declare(strict_types=1);

return [
    'login_form' => [
        'code' => [
            'actions' => [
                'use_recovery_code' => [
                    'label' => 'Use a recovery code instead',
                ],
            ],
            'label' => 'Enter the 6-digit code from the authenticator app',
            'messages' => [
                'invalid' => 'The code you entered is invalid.',
                'required' => 'The code field is required.',
            ],
            'validation_attribute' => 'code',
        ],
        'label' => 'Use a code from your authenticator app',
        'recovery_code' => [
            'label' => 'Recovery code',
            'messages' => [
                'invalid' => 'The recovery code you entered is invalid.',
                'required' => 'The recovery code field is required.',
            ],
            'validation_attribute' => 'recovery code',
        ],
    ],
    'management_schema' => [
        'actions' => [
            'below_content' => 'Use a secure app to generate a temporary code for login verification.',
            'label' => 'Authenticator app',
            'messages' => [
                'disabled' => 'Disabled',
                'enabled' => 'Enabled',
            ],
        ],
    ],
];
