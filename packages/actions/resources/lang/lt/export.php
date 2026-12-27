<?php

declare(strict_types=1);

return [

    'label' => 'Eksportuoti :label',

    'modal' => [

        'heading' => 'Eksportuoti :label',

        'form' => [

            'columns' => [

                'label' => 'Stulpeliai',

                'actions' => [

                    'select_all' => [
                        'label' => 'Pažymėti visus',
                    ],

                    'deselect_all' => [
                        'label' => 'Atžymėti visus',
                    ],

                ],

                'form' => [

                    'is_enabled' => [
                        'label' => ':column įjungtas',
                    ],

                    'label' => [
                        'label' => ':column etiketė',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Eksportuoti',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Eksportas baigtas',

            'actions' => [

                'download_csv' => [
                    'label' => 'Atsisiųsti .csv',
                ],

                'download_xlsx' => [
                    'label' => 'Atsisiųsti .xlsx',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Eksportas per didelis',
            'body' => 'Negalite eksportuoti daugiau nei :count eilutės vienu metu.|Negalite eksportuoti daugiau nei :count eilutės vienu metu.|Negalite eksportuoti daugiau nei :count eilučių vienu metu.',
        ],

        'no_columns' => [
            'title' => 'Nepasirinkti stulpeliai',
            'body' => 'Prašome pasirinkti bent vieną stulpelį eksportui.',
        ],

        'started' => [
            'title' => 'Eksportas pradėtas',
            'body' => 'Eksportas pradėtas ir :count eilutė bus apdorota fone.|Eksportas pradėtas ir :count eilutės bus apdorotos fone.|Eksportas pradėtas ir :count eilučių bus apdorota fone.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
