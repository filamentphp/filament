<?php

declare(strict_types=1);

return [
    'label' => 'Set up',
    'modal' => [
        'actions' => [
            'submit' => [
                'label' => 'Enable authenticator app',
            ],
        ],
        'content' => [
            'qr_code' => [
                'alt' => 'QR code to scan with an authenticator app',
                'instruction' => 'Scan this QR code with your authenticator app:',
            ],
            'text_code' => [
                'label' => 'Setup key',
            ],
        ],
        'form' => [
            'code' => [
                'messages' => [
                    'rate_limited' => 'Too many attempts. Please try again later.',
                ],
            ],
            'password' => [
                'label' => 'Current password',
                'validation_attribute' => 'current password',
            ],
        ],
        'heading' => 'Set up authenticator app',
    ],
];
