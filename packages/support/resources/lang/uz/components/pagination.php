<?php

declare(strict_types=1);

return [

    'label' => 'Sahifalar navigatsiyasi',

    'overview' => "{1} 1 natija ko'rsatilmoqda |[2,*] :firstdan :lastgacha jami natijalar :totalta",

    'fields' => [

        'records_per_page' => [

            'label' => 'Har bir sahifaga',

            'options' => [
                'all' => 'Barchasi',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'Birinchi',
        ],

        'go_to_page' => [
            'label' => ":pagechi sahifaga o'tish",
        ],

        'last' => [
            'label' => 'Oxirgi',
        ],

        'next' => [
            'label' => 'Keyingi',
        ],

        'previous' => [
            'label' => 'Oldingi',
        ],

    ],

];
