<?php

declare(strict_types=1);

return [

    'title' => 'Elektron poçta manzilingizni tasdiqlang',

    'heading' => 'Hurmatli foydalanuvçi elektron poçta manzilingizni tasdiqlang',

    'actions' => [

        'resend_notification' => [
            'label' => 'Yana bir bor yuboriş',
        ],

    ],

    'messages' => [
        'notification_not_received' => 'Biz yuborgan xatni olmadingizmi?',
        'notification_sent' => 'Biz :email manziliga elektron poçta manzilingizni tekşiriş böyiça körsatmalar bilan xat yubordik. Elektron poçtangizni tekşiring',
    ],

    'notifications' => [

        'notification_resent' => [
            'title' => 'Biz elektron poçta xabarini qayta yubordik.',
        ],

        'notification_resend_throttled' => [
            'title' => 'Qayta yuborişlar soni juda köp',
            'body' => 'Iltimos, :seconds soniyadan keyin qayta urinib köring.',
        ],

    ],

];
