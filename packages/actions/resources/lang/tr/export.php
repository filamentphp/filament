<?php

declare(strict_types=1);

return [

    'label' => 'Dışa aktar: :label',

    'modal' => [

        'heading' => 'Dışa aktar: :label',

        'form' => [

            'columns' => [

                'label' => 'Sütunlar',

                'form' => [

                    'is_enabled' => [
                        'label' => ':column etkin',
                    ],

                    'label' => [
                        'label' => ':column etiketi',
                    ],

                ],

                'actions' => [

                    'select_all' => [
                        'label' => 'Tümünü seç',
                    ],

                    'deselect_all' => [
                        'label' => 'Tüm seçimleri kaldır',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Dışa aktar',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Dışa aktarım tamamlandı',

            'actions' => [

                'download_csv' => [
                    'label' => '.csv olarak indir',
                ],

                'download_xlsx' => [
                    'label' => '.xlsx olarak indir',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Maksimum satır sayısı aşıldı',
            'body' => 'Tek seferde :count satırdan fazlasını dışa aktaramazsınız.',
        ],

        'no_columns' => [
            'title' => 'Hiçbir sütun seçilmedi',
            'body' => 'Lütfen dışa aktarmak için en az bir sütun seçin.',
        ],

        'started' => [
            'title' => 'Dışa aktarım başladı',
            'body' => 'Dışa aktarım başladı ve :count satır arka planda işlenecek. İşlem tamamlandığında indirme bağlantısını içeren bir bildirim alacaksınız.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
