<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Sütunlar',

        'position' => 'Konum: :position / :count.',

        'position_in_group' => ':group grubunda konum: :position / :count.',

        'reordered' => ':column sütunu :position / :count konumuna taşındı.',

        'reordered_deferred' => ':column sütunu :position / :count konumuna taşındı. Değişikliklerinizi kaydetmek için sütunları uygulayın.',

        'reordered_in_group' => ':column sütunu :group grubunda :position / :count konumuna taşındı.',

        'reordered_in_group_deferred' => ':column sütunu :group grubunda :position / :count konumuna taşındı. Değişikliklerinizi kaydetmek için sütunları uygulayın.',

        'actions' => [

            'apply' => [
                'label' => 'Sütunları uygula',
            ],

            'move_up' => [
                'label' => ':column sütununu yukarı taşı',
            ],

            'move_down' => [
                'label' => ':column sütununu aşağı taşı',
            ],

            'reset' => [
                'label' => 'Sıfırla',
            ],

            'reorder' => [
                'label' => 'Sütunu yeniden sırala',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'İşlem|İşlemler',
        ],

        'editable' => [
            'saving' => 'Değişiklik kaydediliyor...',
            'saved' => 'Değişiklik kaydedildi.',
            'failure' => 'Kaydetme işlemi doğrulanamadı. Tekrar denemeden önce sayfayı yenileyin.',
            'unavailable' => 'Bu öğe artık düzenlenemez.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Evet',
                'false' => 'Hayır',
            ],

        ],

        'select' => [

            'loading_message' => 'Yükleniyor...',

            'no_options_message' => 'Kullanılabilir seçenek yok.',

            'no_search_results_message' => 'Arama kriterlerinize uyan seçenek yok.',

            'placeholder' => 'Bir seçenek seçin',

            'searching_message' => 'Aranıyor...',

            'search_prompt' => 'Aramak için yazmaya başlayın...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => ':count kayıt daha az göster',
                'expand_list' => ':count kayıt daha fazla göster',
            ],

            'more_list_items' => 've :count daha',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Toplu işlemler için tüm öğeleri seç/seçimi kaldır.',
        ],

        'bulk_select_record' => [
            'label' => 'Toplu işlemler için :key öğesini seç/seçimi kaldır.',
        ],

        'bulk_select_group' => [
            'label' => 'Toplu işlemler için :title grubunu seç/seçimi kaldır.',
        ],

        'search' => [
            'label' => 'Ara',
            'placeholder' => 'Ara',
            'indicator' => 'Ara',
        ],

    ],

    'summary' => [

        'heading' => 'Özet',

        'subheadings' => [
            'all' => 'Tüm :label',
            'group' => ':group özeti',
            'page' => 'Bu sayfa',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Ortalama',
            ],

            'count' => [
                'label' => 'Sayı',
            ],

            'sum' => [
                'label' => 'Toplam',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Sıralamayı bitir',
        ],

        'enable_reordering' => [
            'label' => 'Kayıtları sırala',
        ],

        'filter' => [
            'label' => 'Filtrele',
        ],

        'group' => [
            'label' => 'Grupla',
        ],

        'open_bulk_actions' => [
            'label' => 'Toplu işlemler',
        ],

        'column_manager' => [
            'label' => 'Sütunları göster/gizle',
        ],

        'reorder_record' => [
            'label' => ':key öğesini yeniden sırala',
        ],

        'move_record_up' => [
            'label' => ':label öğesini yukarı taşı',
        ],

        'move_record_down' => [
            'label' => ':label öğesini aşağı taşı',
        ],

        'toggle_record_content' => [
            'label' => ':key öğesini genişlet/daralt',
        ],

    ],

    'empty' => [

        'heading' => ':model Yok',

        'description' => 'Başlamak için bir :model oluşturun.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Filtreleri uygula',
            ],

            'remove' => [
                'label' => 'Filtreyi kaldır',
            ],

            'remove_all' => [
                'label' => 'Tüm filtreleri kaldır',
                'tooltip' => 'Tüm filtreleri kaldır',
            ],

            'reset' => [
                'label' => 'Sıfırla',
            ],

        ],

        'heading' => 'Filtreler',

        'indicator' => 'Aktif filtreler',

        'multi_select' => [
            'placeholder' => 'Tümü',
        ],

        'select' => [

            'placeholder' => 'Tümü',

            'relationship' => [
                'empty_option_label' => 'Yok',
            ],

        ],

        'trashed' => [

            'label' => 'Silinmiş kayıtlar',

            'only_trashed' => 'Sadece silinmiş kayıtlar',

            'with_trashed' => 'Silinmiş kayıtlarla birlikte',

            'without_trashed' => 'Silinmiş kayıtlar olmadan',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Şuna göre grupla',
            ],

            'direction' => [

                'label' => 'Grup yönü',

                'options' => [
                    'asc' => 'Artan',
                    'desc' => 'Azalan',
                ],

            ],

        ],

    ],

    'reorder_indicator' => 'Kayıtları sıralamak için sürükleyip bırakın.',

    'reordering' => [
        'position' => ':label, konum: :position / :count.',
        'moved' => ':label öğesi :position / :count konumuna taşındı.',
    ],

    'selection_indicator' => [

        'selected_count' => '1 kayıt seçildi|:count kayıt seçildi',

        'actions' => [

            'select_all' => [
                'label' => 'Tüm :count kaydı seç',
            ],

            'deselect_all' => [
                'label' => 'Tüm seçimleri kaldır',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Şuna göre sırala',
            ],

            'direction' => [

                'label' => 'Sıralama yönü',

                'options' => [
                    'asc' => 'Artan',
                    'desc' => 'Azalan',
                ],

            ],

        ],

    ],

    'loading' => 'Yükleniyor...',

    'result_count' => '{0} Sonuç yok|{1} :count sonuç|[2,*] :count sonuç',

    'default_model_label' => 'kayıt',

];
