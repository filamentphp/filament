<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'Boğlaş',

        'modal' => [

            'heading' => ':labelni boğlaş',

            'fields' => [

                'record_id' => [
                    'label' => 'Yozuv',
                ],

            ],

            'actions' => [

                'associate' => [
                    'label' => 'Boğlaş',
                ],

                'associate_another' => [
                    'label' => 'Boğlaş va yana boşqa boğlaş',
                ],

            ],

        ],

        'notifications' => [

            'associated' => [
                'title' => 'Boğlangan',
            ],

        ],

    ],

];
