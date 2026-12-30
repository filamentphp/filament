<?php

declare(strict_types=1);

return [

    'label' => ':labelni export qiliş',

    'modal' => [

        'heading' => ':labelni export qiliş',

        'form' => [

            'columns' => [

                'label' => 'Ustunlar',

                'actions' => [

                    'select_all' => [
                        'label' => 'Barçasini belgilaş',
                    ],

                    'deselect_all' => [
                        'label' => 'Barçasini belgilamaslik',
                    ],

                ],

                'form' => [

                    'is_enabled' => [
                        'label' => ':column yoqilgan',
                    ],

                    'label' => [
                        'label' => ':column belgi',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Export',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Export yakunlandi',

            'actions' => [

                'download_csv' => [
                    'label' => 'Yuklab oliş .csv',
                ],

                'download_xlsx' => [
                    'label' => 'Yuklab oliş .xlsx',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Export qiliş uçun juda katta',
            'body' => 'Bir vaqtning özida :count satrdan ortiq eksport qila olmaysiz.',
        ],

        'no_columns' => [
            'title' => 'Ustunlar tanlanmagan',
            'body' => 'Iltimos, export qiliş uçun kamida bitta ustunni tanlang.',
        ],

        'started' => [
            'title' => 'Export boşlandi',
            'body' => 'Eksportingiz boşlandi va :count qatorlari fonda qayta işlanadi. Yuklab oliş tugallangandan söng siz yuklab oliş havolasi bilan bildirişnoma olasiz.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
