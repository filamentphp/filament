<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Տարանջատել',

        'modal' => [

            'heading' => 'Տարանջատել :label',

            'actions' => [

                'dissociate' => [
                    'label' => 'Տարանջատել',
                ],

            ],

        ],

        'notifications' => [

            'dissociated' => [
                'title' => 'Տարանջատվել է',
            ],

        ],

    ],

    'multiple' => [

        'label' => 'Տարանջատել ընտրվածները',

        'modal' => [

            'heading' => 'Տարանջատել ընտրված :label',

            'actions' => [

                'dissociate' => [
                    'label' => 'Տարանջատել',
                ],

            ],

        ],

        'notifications' => [

            'dissociated' => [
                'title' => 'Տարանջատվել է',
            ],

        ],

    ],

];
