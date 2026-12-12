<?php

declare(strict_types=1);

return [

    'title' => 'Հաստատեք ձեր էլ. փոստի հասցեն',

    'heading' => 'Հաստատեք ձեր էլ. փոստի հասցեն',

    'actions' => [

        'resend_notification' => [
            'label' => 'Ուղարկել նորից',
        ],

    ],

    'messages' => [
        'notification_not_received' => 'Չե՞ք ստացել մեր ուղարկած էլ. նամակը',
        'notification_sent' => 'Մենք նամակ ենք ուղարկել :email հասցեին՝ ձեր էլ. փոստի հասցեն հաստատելու հրահանգներով։',
    ],

    'notifications' => [

        'notification_resent' => [
            'title' => 'Մենք կրկին ուղարկեցինք նամակը։',
        ],

        'notification_resend_throttled' => [
            'title' => 'Կրկին ուղարկելու չափազանց շատ փորձեր',
            'body' => 'Խնդրում ենք :seconds վայրկյան անց կրկին փորձել։',
        ],

    ],

];
