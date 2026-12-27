<?php

declare(strict_types=1);

return [

    'title' => 'Login',

    'heading' => 'Sign in',

    'actions' => [

        'register' => [
            'before' => 'or',
            'label' => 'sign up for an account',
        ],

        'request_password_reset' => [
            'label' => 'Forgot password?',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Email address',
        ],

        'password' => [
            'label' => 'Password',
        ],

        'remember' => [
            'label' => 'Remember me',
        ],

        'actions' => [

            'authenticate' => [
                'label' => 'Sign in',
            ],

        ],

    ],

    'multi_factor' => [

        'heading' => 'Verify your identity',

        'subheading' => 'To continue signing in, you need to verify your identity.',

        'form' => [

            'provider' => [
                'label' => 'How would you like to verify?',
            ],
            'trust_device' => [
                'label' => 'Trust this device',
            ],

            'actions' => [

                'authenticate' => [
                    'label' => 'Confirm sign in',
                ],

            ],

        ],

    ],

    'messages' => [

        'failed' => 'These credentials do not match our records.',

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Too many login attempts',
            'body' => 'Please try again in :seconds seconds.',
        ],

    ],

];
