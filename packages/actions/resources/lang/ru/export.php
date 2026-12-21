<?php

declare(strict_types=1);

return [

    'label' => 'Экспорт :label',

    'modal' => [

        'heading' => 'Экспорт :label',

        'form' => [

            'columns' => [

                'label' => 'Столбцы',

                'actions' => [

                    'select_all' => [
                        'label' => 'Выделить все',
                    ],

                    'deselect_all' => [
                        'label' => 'Снять выделение',
                    ],

                ],

                'form' => [

                    'is_enabled' => [
                        'label' => ':column включено',
                    ],

                    'label' => [
                        'label' => ':column метка',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Экспорт',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Экспорт завершен',

            'actions' => [

                'download_csv' => [
                    'label' => 'Скачать .csv',
                ],

                'download_xlsx' => [
                    'label' => 'Скачать .xlsx',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Экспорт слишком велик',
            'body' => 'Вы не можете экспортировать более :count строки одновременно.|Вы не можете экспортировать более :count строк одновременно.|Вы не можете экспортировать более :count строк одновременно.',
        ],

        'no_columns' => [
            'title' => 'Столбцы не выбраны',
            'body' => 'Пожалуйста, выберите хотя бы один столбец для экспорта.',
        ],

        'started' => [
            'title' => 'Экспорт начался',
            'body' => 'Ваш экспорт начался, и :count строка будет обработана в фоновом режиме.|Ваш экспорт начался, и :count строки будут обработаны в фоновом режиме.|Ваш экспорт начался, и :count строк будет обработано в фоновом режиме.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
