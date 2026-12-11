<?php

declare(strict_types=1);

return [

    'label' => 'İçe aktar: :label',

    'modal' => [

        'heading' => 'İçe aktar: :label',

        'form' => [

            'file' => [
                'label' => 'Dosya',
                'placeholder' => 'Bir CSV dosyası seçin',
                'rules' => [
                    'duplicate_columns' => '{0} Dosya birden fazla boş sütun başlığı içeremez.|{1,*} Dosya tekrar eden sütun başlığı içeremez: :columns.',
                ],
            ],

            'columns' => [
                'label' => 'Sütunlar',
                'placeholder' => 'Sütunları eşleştirin',
            ],

        ],

        'actions' => [

            'download_example' => [
                'label' => 'Örnek CSV dosyasını indir',
            ],

            'import' => [
                'label' => 'İçe aktar',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'İçe aktarım tamamlandı',

            'actions' => [

                'download_failed_rows_csv' => [
                    'label' => 'Başarısız satır hakkında bilgileri indir|Başarısız satırlar hakkında bilgileri indir',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Yüklenen dosya çok büyük',
            'body' => 'Aynı anda 1\'den fazla satır içeren dosyaları içe aktaramazsınız.|Aynı anda :count satırdan fazlasını içeren dosyaları içe aktaramazsınız.',
        ],

        'started' => [
            'title' => 'İçe aktarım başladı',
            'body' => 'İçe aktarım başladı ve 1 satır arka planda işlenecek.|İçe aktarım başladı ve :count satır arka planda işlenecek.',
        ],

    ],

    'example_csv' => [
        'file_name' => ':importer-example',
    ],

    'failure_csv' => [
        'file_name' => 'import-:import_id-:csv_name-failed-rows',
        'error_header' => 'error',
        'system_error' => 'Sistem hatası, lütfen destek ekibiyle iletişime geçin.',
        'column_mapping_required_for_new_record' => ':attribute sütunu dosyadaki bir sütun ile eşleştirilmedi, fakat bu sütun yeni kayıt oluşturmak için gerekli bir sütun.',
    ],

];
