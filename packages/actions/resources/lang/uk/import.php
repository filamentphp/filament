<?php

declare(strict_types=1);

return [

    'label' => 'Імпорт :label',

    'modal' => [

        'heading' => 'Імпорт :label',

        'form' => [

            'file' => [

                'label' => 'Файл',

                'placeholder' => 'Завантажити CSV-файл',

                'rules' => [
                    'duplicate_columns' => '{0} Файл не повинен містити більше ніж один порожній заголовок стовпця.|{1,*} Файл не повинен містити повторюваних заголовків стовпців: :columns.',
                ],

            ],

            'columns' => [
                'label' => 'Стовпці',
                'placeholder' => 'Виберіть стовпець',
            ],

        ],

        'actions' => [

            'download_example' => [
                'label' => 'Завантажити приклад CSV-файлу',
            ],

            'import' => [
                'label' => 'Імпорт',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Імпорт завершено',

            'actions' => [

                'download_failed_rows_csv' => [
                    'label' => 'Завантажити дані про рядки з помилками',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Завантажений файл CSV занадто великий.',
            'body' => 'За раз можна імпортувати не більше :count рядка.|За раз можна імпортувати не більше :count рядків.|За раз можна імпортувати не більше :count рядків.',
        ],

        'started' => [
            'title' => 'Імпорт розпочався',
            'body' => 'Імпорт розпочато. У фоні буде оброблено :count рядок.|Імпорт розпочато. У фоні буде оброблено :count рядки.|Імпорт розпочато. У фоні буде оброблено :count рядків.',
        ],

    ],

    'example_csv' => [
        'file_name' => ':importer-example',
    ],

    'failure_csv' => [
        'file_name' => 'import-:import_id-:csv_name-failed-rows',
        'error_header' => 'Помилка',
        'system_error' => 'Системна помилка, зверніться до служби підтримки.',
        'column_mapping_required_for_new_record' => 'Стовпець :attribute не було зіставлено зі стовпцем у файлі, але він необхідний для створення нових записів.',
    ],

];
