<?php

declare(strict_types=1);

return [

    'label' => 'Sahifalar navigatsiyasi',

    'overview' => '{1} 1 natija körsatilmoqda |[2,*] :firstdan :lastgaça jami natijalar :totalta',

    'fields' => [

        'records_per_page' => [

            'label' => 'Har bir sahifaga',

            'options' => [
                'all' => 'Barçasi',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'Birinçi',
        ],

        'go_to_page' => [
            'label' => ':pageçi sahifaga ötiş',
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
