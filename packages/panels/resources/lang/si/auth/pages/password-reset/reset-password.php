<?php

declare(strict_types=1);

return [

    'title' => 'ඔබගේ මුරපදය යළි සකසන්න',

    'heading' => 'ඔබගේ මුරපදය යළි සකසන්න',

    'form' => [

        'email' => [
            'label' => 'විද්‍යුත් තැපැල් ලිපිනය',
        ],

        'password' => [
            'label' => 'මුරපදය',
            'validation_attribute' => 'මුරපදය',
        ],

        'password_confirmation' => [
            'label' => 'මුරපදය තහවුරු කරන්න',
        ],

        'actions' => [

            'reset' => [
                'label' => 'මුරපදය යළි සකසන්න',
            ],

        ],

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'යළි සැකසීමේ උත්සාහයන් වැඩියි',
            'body' => 'කරුණාකර තත්පර :seconds කින් නැවත උත්සාහ කරන්න.',
        ],

    ],

];
