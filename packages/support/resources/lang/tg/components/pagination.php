<?php

declare(strict_types=1);

return [

    'label' => 'Саҳифабандӣ',

    'overview' => 'Аз :first то :last аз :total нишон дода мешавад',

    'fields' => [

        'records_per_page' => [

            'label' => 'дар як саҳифа',

            'options' => [
                'all' => 'Ҳама',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'Аввалин',
        ],

        'go_to_page' => [
            'label' => 'Гузаштан ба саҳифаи :page',
        ],

        'last' => [
            'label' => 'Охирин',
        ],

        'next' => [
            'label' => 'Навбатӣ',
        ],

        'previous' => [
            'label' => 'Қаблӣ',
        ],

    ],

];
