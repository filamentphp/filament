<?php

declare(strict_types=1);

return [

    'title' => 'Thibitisha barua pepe yako',

    'heading' => 'Thibitisha barua pepe yako',

    'actions' => [
        'resend_notification' => [
            'label' => 'Tuma tena',
        ],
    ],

    'messages' => [
        'notification_not_received' => 'Hujapokea barua pepe tuliyotuma?',
        'notification_sent' => 'Tumetuma barua pepe kwenda :email yenye maelekezo ya jinsi ya kuthibitisha barua pepe yako.',
    ],

    'notifications' => [
        'notification_resent' => [
            'title' => 'Tumetuma barua pepe tena.',
        ],

        'notification_resend_throttled' => [
            'title' => 'Majaribio mengi mno ya kutuma tena',
            'body' => 'Tafadhali jaribu tena baada ya sekunde :seconds.',
        ],
    ],

];
