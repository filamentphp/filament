<?php

declare(strict_types=1);

return [

    'title' => 'Overte svoju e-mailovú adresu',

    'heading' => 'Overte svoju e-mailovú adresu',

    'actions' => [

        'resend_notification' => [
            'label' => 'Odoslať znovu',
        ],

    ],

    'messages' => [
        'notification_not_received' => 'Nedostali ste e-mail, ktorý sme poslali?',
        'notification_sent' => 'Na vašu e-mailovú adresu :email sme zaslali správu s pokynmi na overenie tejto adresy.',
    ],

    'notifications' => [

        'notification_resent' => [
            'title' => 'Overovací e-mail bol odoslaný',
        ],

        'notification_resend_throttled' => [
            'title' => 'Príliš veľa pokusov',
            'body' => 'Skúste to prosím znova o :seconds s.',
        ],

    ],

];
