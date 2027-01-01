<?php

declare(strict_types=1);

return [

    'label' => ':labelni export qilish',

    'modal' => [

        'heading' => ':labelni export qilish',

        'form' => [

            'columns' => [

                'label' => 'Ustunlar',

                'actions' => [

                    'select_all' => [
                        'label' => 'Barchasini belgilash',
                    ],

                    'deselect_all' => [
                        'label' => 'Barchasini belgilamaslik',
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
                    'label' => 'Yuklab olish .csv',
                ],

                'download_xlsx' => [
                    'label' => 'Yuklab olish .xlsx',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Export qilish uchun juda katta',
            'body' => "Bir vaqtning o'zida :count satrdan ortiq eksport qila olmaysiz.",
        ],

        'no_columns' => [
            'title' => 'Ustunlar tanlanmagan',
            'body' => 'Iltimos, export qilish uchun kamida bitta ustunni tanlang.',
        ],

        'started' => [
            'title' => 'Export boshlandi',
            'body' => "Eksportingiz boshlandi va :count qatorlari fonda qayta ishlanadi. Yuklab olish tugallangandan so'ng siz yuklab olish havolasi bilan bildirishnoma olasiz.",
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
