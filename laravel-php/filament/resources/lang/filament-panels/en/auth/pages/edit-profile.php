<?php

declare(strict_types=1);

return [
    'actions' => [
        'back' => [
            'label' => 'Back',
        ],
    ],
    'form' => [
        'actions' => [
            'save' => [
                'label' => 'Save changes',
            ],
        ],
        'current_password' => [
            'label' => 'Current password',
        ],
        'email' => [
            'label' => 'Email address',
        ],
        'name' => [
            'label' => 'Name',
        ],
        'original_email' => [
            'label' => 'Original email',
        ],
        'password' => [
            'label' => 'New password',
        ],
        'password_confirmation' => [
            'label' => 'Confirm new password',
        ],
    ],
    'label' => 'Profile',
    'multi_factor_authentication' => [
        'label' => 'Two-factor authentication (2FA)',
    ],
    'notifications' => [
        'email_change_verification_sent' => [
            'body' => 'A request to change your email address has been sent to :email. Please check your email to verify the change.',
            'title' => 'Email address change request sent',
        ],
        'saved' => [
            'title' => 'Saved',
        ],
    ],
];
