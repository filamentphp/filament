<?php

declare(strict_types=1);

return [

    'label' => 'Import :label',

    'modal' => [

        'heading' => 'Import :label',

        'form' => [

            'file' => [

                'label' => 'Súbor',

                'placeholder' => 'Nahrať CSV súbor',

                'rules' => [
                    'duplicate_columns' => '{0} Súbor nesmie obsahovať viac ako jeden prázdny názov stĺpca.|{1,*} Súbor nesmie obsahovať duplicitné názvy stĺpcov: :columns.',
                ],

            ],

            'columns' => [
                'label' => 'Stĺpce',
                'placeholder' => 'Vyberte stĺpec',
            ],

        ],

        'actions' => [

            'download_example' => [
                'label' => 'Stiahnuť vzorový CSV súbor',
            ],

            'import' => [
                'label' => 'Importovať',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Import dokončený',

            'actions' => [

                'download_failed_rows_csv' => [
                    'label' => 'Stiahnuť informácie o chybnom riadku|Stiahnuť informácie o chybných riadkoch|Stiahnuť informácie o chybných riadkoch',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Nahraný CSV súbor je príliš veľký',
            'body' => 'Naraz nemôžete importovať viac ako 1 riadok.|Naraz nemôžete importovať viac ako :count riadky.|Naraz nemôžete importovať viac ako :count riadkov.',
        ],

        'started' => [
            'title' => 'Import bol spustený',
            'body' => 'Import bol spustený a na pozadí bude spracovaný 1 riadok.|Import bol spustený a na pozadí budú spracované :count riadky.|Import bol spustený a na pozadí bude spracovaných :count riadkov.',
        ],

    ],

    'example_csv' => [
        'file_name' => ':importer-example',
    ],

    'failure_csv' => [
        'file_name' => 'import-:import_id-:csv_name-failed-rows',
        'error_header' => 'chyba',
        'system_error' => 'Chyba systému, prosím, kontaktujte podporu.',
        'column_mapping_required_for_new_record' => 'Stĺpec :attribute nebol namapovaný na stĺpec v súbore, ale je potrebný pre vytvorenie nových záznamov.',
    ],

];
