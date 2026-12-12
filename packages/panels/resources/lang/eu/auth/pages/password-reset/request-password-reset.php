<?php

declare(strict_types=1);

return [

    'title' => 'Berrezarri zure pasahitza',

    'heading' => 'Pasahitza ahaztu duzu?',

    'actions' => [

        'login' => [
            'label' => 'itzuli saio-hasierara',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Helbide elektronikoa',
        ],

        'actions' => [

            'request' => [
                'label' => 'Bidali mezu elektronikoa',
            ],

        ],

    ],

    'notifications' => [

        'sent' => [
            'body' => 'Zure kontua existitzen ez bada, ez duzu mezu elektronikoa jasoko.',
        ],

        'throttled' => [
            'title' => 'Eskaera gehiegi',
            'body' => 'Mesedez, saiatu berriro :seconds segundu barru.',
        ],

    ],

];
