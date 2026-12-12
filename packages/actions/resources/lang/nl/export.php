<?php

declare(strict_types=1);

return [

    'label' => ':Label exporteren',

    'modal' => [

        'heading' => ':Label exporteren',

        'form' => [

            'columns' => [

                'label' => 'Kolommen',

                'actions' => [

                    'select_all' => [
                        'label' => 'Alles selecteren',
                    ],

                    'deselect_all' => [
                        'label' => 'Alles deselecteren',
                    ],

                ],

                'form' => [

                    'is_enabled' => [
                        'label' => ':column ingeschakeld',
                    ],

                    'label' => [
                        'label' => ':column label',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Exporteren',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Exporteren voltooid',

            'actions' => [

                'download_csv' => [
                    'label' => '.csv downloaden',
                ],

                'download_xlsx' => [
                    'label' => '.xlsx downloaden',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Export is te groot',
            'body' => 'Je mag niet meer dan 1 rij tegelijk exporteren.|Je mag niet meer dan :count rijen tegelijk exporteren.',
        ],

        'no_columns' => [
            'title' => 'Geen kolommen geselecteerd',
            'body' => 'Selecteer ten minste één kolom om te exporteren.',
        ],

        'started' => [
            'title' => 'Exporteren gestart',
            'body' => 'Je export is begonnen en 1 rij wordt op de achtergrond verwerkt. Je ontvangt een melding met de downloadlink wanneer deze is voltooid.|Je export is begonnen en :count rijen worden op de achtergrond verwerkt. Je ontvangt een melding met de downloadlink wanneer deze is voltooid.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
