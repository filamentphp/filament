<?php

declare(strict_types=1);

return [

    'title' => 'Weka upya nenosiri lako',

    'heading' => 'Umesahau nenosiri?',

    'actions' => [
        'login' => [
            'label' => 'rudi kuingia',
        ],
    ],

    'form' => [
        'email' => [
            'label' => 'Barua pepe',
        ],

        'actions' => [
            'request' => [
                'label' => 'Tuma barua pepe',
            ],
        ],
    ],

    'notifications' => [
        'sent' => [
            'body' => 'Ikiwa akaunti yako haipo, hutapokea barua pepe.',
        ],

        'throttled' => [
            'title' => 'Maombi mengi mno',
            'body' => 'Tafadhali jaribu tena baada ya sekunde :seconds.',
        ],
    ],

];
