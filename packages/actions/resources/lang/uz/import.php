<?php

declare(strict_types=1);

return [

    'label' => ':labelni import qiliş',

    'modal' => [

        'heading' => ':labelni import qiliş',

        'form' => [

            'file' => [

                'label' => 'Fayl',

                'placeholder' => 'CSV faylini yuklang',

                'rules' => [
                    'duplicate_columns' => '{0} Faylda bittadan ortiq böş ustun sarlavhasi bölmasligi kerak.|{1,*} Faylda ikki nusxadagi ustun sarlavhalari bölmasligi kerak: :columns.',
                ],

            ],

            'columns' => [
                'label' => 'Ustunlar',
                'placeholder' => 'Ustunni tanlang',
            ],

        ],

        'actions' => [

            'download_example' => [
                'label' => 'Namuna CSV faylni yuklab oling',
            ],

            'import' => [
                'label' => 'Import',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Import yakunlandi',

            'actions' => [

                'download_failed_rows_csv' => [
                    'label' => "{1} Muvaffaqiyatsiz satr haqida ma'lumotni yuklab oling|[2,*] Muvaffaqiyatsiz satrlar haqida ma'lumotni yuklab oling",
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Yuklangan CSV fayl juda katta',
            'body' => 'Bir vaqtning özida :count dan ortiq qatorni import qila olmaysiz.',
        ],

        'started' => [
            'title' => 'Import boşlandi',
            'body' => 'Importingiz boşlandi va :count qatorlari fonda qayta işlanadi.',
        ],

    ],

    'example_csv' => [
        'file_name' => ':importer-example',
    ],

    'failure_csv' => [
        'file_name' => 'import-:import_id-:csv_name-failed-rows',
        'error_header' => 'xatolik',
        'system_error' => 'Tizim xatosi, yordam xizmatiga murojaat qiling.',
        'column_mapping_required_for_new_record' => ':attribute ustuni fayldagi ustunga moslaştirilmagan, lekin u yangi yozuvlar yaratiş uçun talab qilinadi.',
    ],

];
