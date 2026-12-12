<?php

declare(strict_types=1);

return [

    'label' => 'Ներմուծել :label',

    'modal' => [

        'heading' => 'Ներմուծել :label',

        'form' => [

            'file' => [

                'label' => 'Ֆայլ',

                'placeholder' => 'Վերբեռնեք CSV ֆայլ',

                'rules' => [
                    'duplicate_columns' => '{0} Ֆայլը չպետք է պարունակի մեկից ավելի դատարկ սյունակի վերնագիր։|{1,*} Ֆայլը չպետք է պարունակի սյունակների կրկնվող վերնագրեր՝ :columns։',
                ],

            ],

            'columns' => [
                'label' => 'Սյունակներ',
                'placeholder' => 'Ընտրեք սյունակ',
            ],

        ],

        'actions' => [

            'download_example' => [
                'label' => 'Ներբեռնել CSV ֆայլի օրինակ',
            ],

            'import' => [
                'label' => 'Ներմուծել',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Ներմուծումն ավարտված է',

            'actions' => [

                'download_failed_rows_csv' => [
                    'label' => 'Ներբեռնել սխալ տողի տեղեկատվությունը|Ներբեռնել սխալ տողերի տեղեկատվությունը',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Վերբեռնված CSV ֆայլը չափազանց մեծ է',
            'body' => 'Դուք չեք կարող միաժամանակ ներմուծել ավելի քան 1 տող։|Դուք չեք կարող միաժամանակ ներմուծել ավելի քան :count տող։',
        ],

        'started' => [
            'title' => 'Ներմուծումը սկսվել է',
            'body' => 'Ձեր ներմուծումը սկսվել է, և 1 տող կմշակվի հետին պլանում։|Ձեր ներմուծումը սկսվել է, և :count տող կմշակվի հետին պլանում։',
        ],

    ],

    'example_csv' => [
        'file_name' => ':importer-example',
    ],

    'failure_csv' => [
        'file_name' => 'import-:import_id-:csv_name-failed-rows',
        'error_header' => 'սխալ',
        'system_error' => 'Համակարգային սխալ։ Խնդրում ենք կապվել աջակցման ծառայության հետ։',
        'column_mapping_required_for_new_record' => ':attribute սյունակը չի համապատասխանեցվել ֆայլի որևէ սյունակի, սակայն այն պարտադիր է նոր գրառումներ ստեղծելու համար։',
    ],

];
