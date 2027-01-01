<?php

declare(strict_types=1);

return [
    'notifications' => [
        'rejected' => [
            'body' => 'The email change could not be completed. Please try changing your email address again.',
            'title' => 'Email address could not be changed',
        ],
        'stale' => [
            'title' => 'This email change is no longer pending.',
        ],
        'unavailable' => [
            'body' => 'It was claimed by another account while your verification link was outstanding.',
            'title' => 'That email address is no longer available.',
        ],
        'verified' => [
            'body' => 'Your email address has been successfully changed to :email.',
            'title' => 'Email address changed',
        ],
    ],
];
