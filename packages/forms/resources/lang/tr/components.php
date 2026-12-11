<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Blok',
            'position' => ':label, konum: :position / :count',
            'moved' => ':label, :position / :count konumuna taşındı',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Klonla',
            ],

            'add' => [

                'label' => ':Label listesine ekle',

                'modal' => [

                    'heading' => ':Label listesine ekle',

                    'actions' => [

                        'add' => [
                            'label' => 'Ekle',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Bloklar arasına ekle',

                'modal' => [

                    'heading' => ':Label listesine ekle',

                    'actions' => [

                        'add' => [
                            'label' => 'Ekle',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Sil',
            ],

            'edit' => [

                'label' => 'Düzenle',

                'modal' => [

                    'heading' => 'Bloğu düzenle',

                    'actions' => [

                        'save' => [
                            'label' => 'Değişiklikleri kaydet',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Taşı',
            ],

            'move_down' => [
                'label' => 'Aşağı taşı',
            ],

            'move_up' => [
                'label' => 'Yukarı taşı',
            ],

            'collapse' => [
                'label' => 'Daralt',
            ],

            'expand' => [
                'label' => 'Genişlet',
            ],

            'collapse_all' => [
                'label' => 'Tümünü daralt',
            ],

            'expand_all' => [
                'label' => 'Tümünü genişlet',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Arama kriterlerinize uyan blok yok.',

            'search_prompt' => 'Blok ara',

        ],

    ],

    'color_picker' => [
        'panel_label' => 'Renk seçici',
    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Ay',
        ],

        'year_input' => [
            'label' => 'Yıl',
        ],

        'hour_input' => [
            'label' => 'Saat',
        ],

        'minute_input' => [
            'label' => 'Dakika',
        ],

        'second_input' => [
            'label' => 'Saniye',
        ],

    ],

    'checkbox_list' => [

        'required_description' => 'En az bir seçenek seçin.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Tüm seçimi kaldır',
            ],

            'select_all' => [
                'label' => 'Tümünü seç',
            ],

        ],

    ],

    'file_upload' => [

        'placeholder' => 'Yüklenmiş dosya yok',

        'actions' => [

            'download' => [
                'label' => 'İndir',
            ],

            'open' => [
                'label' => 'Yeni sekmede aç',
            ],

        ],

        'editor' => [

            'label' => 'Görsel düzenleyici',

            'actions' => [

                'cancel' => [
                    'label' => 'İptal',
                ],

                'drag_crop' => [
                    'label' => 'Sürükleme modu "kırpma"',
                ],

                'drag_move' => [
                    'label' => 'Sürükleme modu "taşıma"',
                ],

                'flip_horizontal' => [
                    'label' => 'Görüntüyü yatay olarak çevir',
                ],

                'flip_vertical' => [
                    'label' => 'Görüntüyü dikey olarak çevir',
                ],

                'move_down' => [
                    'label' => 'Görüntüyü aşağı taşı',
                ],

                'move_left' => [
                    'label' => 'Görüntüyü sola taşı',
                ],

                'move_right' => [
                    'label' => 'Görüntüyü sağa taşı',
                ],

                'move_up' => [
                    'label' => 'Görüntüyü yukarı taşı',
                ],

                'reset' => [
                    'label' => 'Sıfırla',
                ],

                'rotate_left' => [
                    'label' => 'Görüntüyü sola döndür',
                ],

                'rotate_right' => [
                    'label' => 'Görüntüyü sağa döndür',
                ],

                'set_aspect_ratio' => [
                    'label' => 'En boy oranını :ratio olarak ayarla',
                ],

                'save' => [
                    'label' => 'Kaydet',
                ],

                'zoom_100' => [
                    'label' => 'Görüntüyü %100 yakınlaştır',
                ],

                'zoom_in' => [
                    'label' => 'Yakınlaştır',
                ],

                'zoom_out' => [
                    'label' => 'Uzaklaştır',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Yükseklik',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Döndürme',
                    'unit' => '°',
                ],

                'width' => [
                    'label' => 'Genişlik',
                    'unit' => 'px',
                ],

                'x_position' => [
                    'label' => 'X',
                    'unit' => 'px',
                ],

                'y_position' => [
                    'label' => 'Y',
                    'unit' => 'px',
                ],

            ],

            'aspect_ratios' => [

                'label' => 'En boy oranı',

                'no_fixed' => [
                    'label' => 'Serbest',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'SVG dosyalarını düzenleme, ölçeklendirme yaptığınızda kalite kaybına neden olabileceği için tavsiye edilmez.\n Devam etmek istediğinize emin misiniz?',
                    'disabled' => 'SVG dosyalarını düzenleme, ölçeklendirme yaptığınızda kalite kaybına neden olduğu için engellendi.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Satır ekle',
            ],

            'delete' => [
                'label' => 'Satır sil',
            ],

            'move_down' => [
                'label' => 'Aşağı taşı',
            ],

            'move_up' => [
                'label' => 'Yukarı taşı',
            ],

            'reorder' => [
                'label' => 'Satır sırala',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'İşlemler',
            ],

            'reorder' => [
                'label' => 'Yeniden sırala',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Anahtar',
            ],

            'value' => [
                'label' => 'Değer',
            ],

        ],

        'reordering' => [
            'row' => 'Satır',
            'position' => ':label, konum: :position / :count',
            'moved' => ':label, :position / :count konumuna taşındı',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Yüklenen dosyalar şu türlerden olmalıdır: :values.',

        'file_attachments_max_size_message' => 'Yüklenen dosyalar :max kilobayttan büyük olmamalıdır.',

        'tools' => [
            'attach_files' => 'Dosya ekle',
            'blockquote' => 'Alıntı',
            'bold' => 'Kalın',
            'bullet_list' => 'Liste',
            'code_block' => 'Kod bloğu',
            'heading' => 'Başlık',
            'italic' => 'Eğik',
            'link' => 'Bağlantı',
            'ordered_list' => 'Numaralı liste',
            'redo' => 'Yinele',
            'strike' => 'Üstü çizili',
            'table' => 'Tablo',
            'undo' => 'Geri al',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Seç',

                'actions' => [

                    'select' => [
                        'label' => 'Seç',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Evet',
            'false' => 'Hayır',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Öğe',
            'position' => ':label, konum: :position / :count',
            'moved' => ':label, :position / :count konumuna taşındı',
        ],

        'actions' => [

            'add' => [
                'label' => ':Label listesine ekle',
            ],

            'add_between' => [
                'label' => 'Arasına yerleştir',
            ],

            'delete' => [
                'label' => 'Sil',
            ],

            'clone' => [
                'label' => 'Klonla',
            ],

            'reorder' => [
                'label' => 'Taşı',
            ],

            'move_down' => [
                'label' => 'Aşağı taşı',
            ],

            'move_up' => [
                'label' => 'Yukarı taşı',
            ],

            'collapse' => [
                'label' => 'Daralt',
            ],

            'expand' => [
                'label' => 'Genişlet',
            ],

            'collapse_all' => [
                'label' => 'Tümünü daralt',
            ],

            'expand_all' => [
                'label' => 'Tümünü genişlet',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'İşlemler',
            ],

            'reorder' => [
                'label' => 'Yeniden sırala',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Dosya yükle',

                'modal' => [

                    'heading' => 'Dosya yükle',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Dosya',
                                'existing' => 'Dosyayı değiştir',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Açıklama metni',
                                'existing' => 'Açıklama metnini değiştir',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Paneli kapat',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Ekle',
                        ],

                        'save' => [
                            'label' => 'Kaydet',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Grid',

                'modal' => [

                    'heading' => 'Grid',

                    'form' => [

                        'preset' => [

                            'label' => 'Ön ayar',

                            'placeholder' => 'Yok',

                            'options' => [
                                'two' => 'İki',
                                'three' => 'Üç',
                                'four' => 'Dört',
                                'five' => 'Beş',
                                'two_start_third' => 'İki (Başta Üçte Bir)',
                                'two_end_third' => 'İki (Sonda Üçte Bir)',
                                'two_start_fourth' => 'İki (Başta Dörtte Bir)',
                                'two_end_fourth' => 'İki (Sonda Dörtte Bir)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Sütunlar',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Kesme noktasından',

                            'options' => [
                                'default' => 'Tümü',
                                'sm' => 'Küçük (sm)',
                                'md' => 'Orta (md)',
                                'lg' => 'Büyük (lg)',
                                'xl' => 'Çok büyük (xl)',
                                '2xl' => 'İki kat büyük (2xl)',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'İki asimetrik sütun',
                        ],

                        'start_span' => [
                            'label' => 'Başlangıç aralığı',
                        ],

                        'end_span' => [
                            'label' => 'Bitiş aralığı',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Düzenle',

                'modal' => [

                    'heading' => 'Bağlantı',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Yeni sekmede aç',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Yazı rengi',

                'modal' => [

                    'heading' => 'Yazı rengi',

                    'form' => [

                        'color' => [
                            'label' => 'Renk',

                            'options' => [
                                'slate' => 'Kayrak grisi',
                                'gray' => 'Gri',
                                'zinc' => 'Çinko',
                                'neutral' => 'Nötr',
                                'stone' => 'Taş',
                                'mauve' => 'Eflatun',
                                'olive' => 'Zeytin yeşili',
                                'mist' => 'Sis',
                                'taupe' => 'Bozkahve',
                                'red' => 'Kırmızı',
                                'orange' => 'Turuncu',
                                'amber' => 'Kehribar',
                                'yellow' => 'Sarı',
                                'lime' => 'Misket limonu',
                                'green' => 'Yeşil',
                                'emerald' => 'Zümrüt',
                                'teal' => 'Camgöbeği',
                                'cyan' => 'Siyan',
                                'sky' => 'Gök mavisi',
                                'blue' => 'Mavi',
                                'indigo' => 'İndigo',
                                'violet' => 'Menekşe',
                                'purple' => 'Mor',
                                'fuchsia' => 'Fuşya',
                                'pink' => 'Pembe',
                                'rose' => 'Gül',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Özel renk',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Bloğu sil',
                ],

                'edit' => [
                    'label' => 'Bloğu düzenle',
                ],

            ],

            'no_search_results_message' => 'Arama kriterlerinize uyan blok yok.',

            'search_label' => 'Blok ara',

            'search_prompt' => 'Blok ara',

        ],

        'file_attachments_accepted_file_types_message' => 'Yüklenen dosyalar şu türlerden olmalıdır: :values.',

        'file_attachments_max_size_message' => 'Yüklenen dosyalar :max kilobayttan büyük olmamalıdır.',

        'no_merge_tag_search_results_message' => 'Uygun birleşme etiketi bulunamadı.',

        'mentions' => [
            'no_options_message' => 'Seçenek bulunamadı.',
            'no_search_results_message' => 'Aramanızla eşleşen sonuç bulunamadı.',
            'search_prompt' => 'Aramak için yazmaya başlayın...',
            'searching_message' => 'Aranıyor...',
        ],

        'toolbar' => [
            'label' => 'Editör araç çubuğu',
        ],

        'tools' => [
            'align_center' => 'Ortaya hizala',
            'align_end' => 'Sona hizala',
            'align_justify' => 'İki yana yasla',
            'align_start' => 'Başa hizala',
            'attach_files' => 'Dosya ekle',
            'blockquote' => 'Alıntı',
            'bold' => 'Kalın',
            'bullet_list' => 'Sırasız liste',
            'clear_formatting' => 'Biçimlendirmeyi temizle',
            'code' => 'Kod',
            'code_block' => 'Kod bloğu',
            'custom_blocks' => 'Bloklar',
            'details' => 'Detaylar',
            'h1' => 'Başlık',
            'h2' => 'Başlık 2',
            'h3' => 'Alt başlık',
            'h4' => 'Başlık 4',
            'h5' => 'Başlık 5',
            'h6' => 'Başlık 6',
            'grid' => 'Grid',
            'grid_delete' => 'Grid\'i sil',
            'highlight' => 'Vurgula',
            'horizontal_rule' => 'Yatay çizgi',
            'italic' => 'Eğik',
            'lead' => 'Öne çıkan metin',
            'link' => 'Bağlantı',
            'merge_tags' => 'Birleşme etiketleri',
            'ordered_list' => 'Sıralı liste',
            'paragraph' => 'Paragraf',
            'redo' => 'Yinele',
            'small' => 'Küçük metin',
            'strike' => 'Üstü çizili',
            'subscript' => 'Alt simge',
            'superscript' => 'Üst simge',
            'table' => 'Tablo',
            'table_delete' => 'Tabloyu sil',
            'table_add_column_before' => 'Öncesine sütun ekle',
            'table_add_column_after' => 'Sonrasına sütun ekle',
            'table_delete_column' => 'Sütunu sil',
            'table_add_row_before' => 'Üstüne satır ekle',
            'table_add_row_after' => 'Altına satır ekle',
            'table_delete_row' => 'Satırı sil',
            'table_merge_cells' => 'Hücreleri birleştir',
            'table_split_cell' => 'Hücreyi böl',
            'table_toggle_header_row' => 'Başlık satırını aç/kapat',
            'table_toggle_header_cell' => 'Başlık hücresini aç/kapat',
            'text_color' => 'Yazı rengi',
            'underline' => 'Altı çizili',
            'undo' => 'Geri al',
        ],

        'uploading_file_message' => 'Dosya yükleniyor...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Seçimi temizle',
            ],

            'create_option' => [

                'label' => 'Oluştur',

                'modal' => [

                    'heading' => 'Oluştur',

                    'actions' => [

                        'create' => [
                            'label' => 'Oluştur',
                        ],

                        'create_another' => [
                            'label' => 'Oluştur & yeni oluştur',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Düzenle',

                'modal' => [

                    'heading' => 'Düzenle',

                    'actions' => [

                        'save' => [
                            'label' => 'Kaydet',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => ':label seçeneğini kaldır',
            ],

        ],

        'boolean' => [
            'true' => 'Evet',
            'false' => 'Hayır',
        ],

        'error_message' => 'Seçenekler yüklenemedi. Lütfen tekrar deneyin.',

        'loading_message' => 'Yükleniyor...',

        'max_items_message' => 'Sadece :count adet seçilebilir.',

        'no_options_message' => 'Seçenek bulunamadı.',

        'no_search_results_message' => 'Arama kriterlerinize uyan seçenek yok.',

        'placeholder' => 'Bir seçenek seçin',

        'required_description' => 'Bir seçenek seçin.',

        'searching_message' => 'Aranıyor...',

        'search_label' => 'Ara',

        'search_prompt' => 'Aramak için yazmaya başlayın...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Sil',
            ],

        ],

        'placeholder' => 'Yeni etiket',

        'tag_added' => 'Eklendi: :tag',

        'tag_removed' => 'Kaldırıldı: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Kopyala',
                'message' => 'Kopyalandı',
            ],

            'hide_password' => [
                'label' => 'Şifreyi gizle',
            ],

            'show_password' => [
                'label' => 'Şifreyi göster',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'En az bir seçenek seçin.',

        'boolean' => [
            'true' => 'Evet',
            'false' => 'Hayır',
        ],

    ],

];
