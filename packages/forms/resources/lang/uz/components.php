<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Blok',
            'position' => ':label, :count tadan :position-örin',
            'moved' => ':label :count tadan :position-öringa köçirildi',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Nusxalaş',
            ],

            'add' => [

                'label' => ':labelga qöşiş',

                'modal' => [

                    'heading' => ':labelga qöşiş',

                    'actions' => [

                        'add' => [
                            'label' => 'Qöşiş',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Orasiga kiritiş',

                'modal' => [

                    'heading' => ':labelga qöşiş',

                    'actions' => [

                        'add' => [
                            'label' => 'Qöşiş',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Öçiriş',
            ],

            'edit' => [

                'label' => 'Özgartiriş',

                'modal' => [

                    'heading' => 'Özgartiriş',

                    'actions' => [

                        'save' => [
                            'label' => 'Özgarişlarni saqlaş',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Köçiriş',
            ],

            'move_down' => [
                'label' => 'Pastga köçiriş',
            ],

            'move_up' => [
                'label' => 'Yuqoriga köçiriş',
            ],

            'collapse' => [
                'label' => 'Yiğiş',
            ],

            'expand' => [
                'label' => 'Yoyiş',
            ],

            'collapse_all' => [
                'label' => 'Barçasini yiğiş',
            ],

            'expand_all' => [
                'label' => 'Barçasini yoyiş',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Sörovingizga mos keladigan bloklar yöq.',

            'search_prompt' => 'Bloklarni qidiriş',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Kamida bitta variantni tanlang.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Barçasini tanlamaslik',
            ],

            'select_all' => [
                'label' => 'Barçasini belgilaş',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Rang tanlagiç',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Oy',
        ],

        'year_input' => [
            'label' => 'Yil',
        ],

        'hour_input' => [
            'label' => 'Soat',
        ],

        'minute_input' => [
            'label' => 'Daqiqa',
        ],

        'second_input' => [
            'label' => 'Soniya',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Fayllar yuklanmagan',

        'actions' => [

            'download' => [
                'label' => 'Yuklab oliş',
            ],

            'open' => [
                'label' => 'Yangi oynada oçiş',
            ],

        ],

        'editor' => [

            'label' => 'Rasm muharriri',

            'actions' => [

                'cancel' => [
                    'label' => 'Bekor qiliş',
                ],

                'drag_crop' => [
                    'label' => 'Kesiş rejimi',
                ],

                'drag_move' => [
                    'label' => 'Köçiriş rejimi',
                ],

                'flip_horizontal' => [
                    'label' => 'Gorizontal ravişda aylantiriş',
                ],

                'flip_vertical' => [
                    'label' => 'Vertikal ravişda aylantiriş',
                ],

                'move_down' => [
                    'label' => 'Pastga köçiriş',
                ],

                'move_left' => [
                    'label' => 'Çapga köçiriş',
                ],

                'move_right' => [
                    'label' => 'Öngga köçiriş',
                ],

                'move_up' => [
                    'label' => 'Yuqoriga köçiriş',
                ],

                'reset' => [
                    'label' => 'Qayta örnatiş',
                ],

                'rotate_left' => [
                    'label' => 'Çapga buriş',
                ],

                'rotate_right' => [
                    'label' => 'Öngga buriş',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Aspekt nisbati :ratio',
                ],

                'save' => [
                    'label' => 'Saqlaş',
                ],

                'zoom_100' => [
                    'label' => '100% gaça oşiriş',
                ],

                'zoom_in' => [
                    'label' => 'Kattalaştiriş',
                ],

                'zoom_out' => [
                    'label' => 'Kiçiklaştiriş',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Balandlik',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Aylaniş',
                    'unit' => 'gradus',
                ],

                'width' => [
                    'label' => 'Kenglik',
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

                'label' => 'Aspekt nisbatlari',

                'no_fixed' => [
                    'label' => 'Erkin',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => "SVG fayllarni tahrirlaş tavsiya etilmaydi, çunki masştab ötkazişda sifat yöqolişi mumkin.\n Davom etişni xohlaysizmi?",
                    'disabled' => 'SVG fayllarini tahrirlaş bloklangan, çunki masştab ölçaşda sifat yöqolişi mumkin.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Qator qöşiş',
            ],

            'delete' => [
                'label' => 'Qatorni öçiriş',
            ],

            'move_down' => [
                'label' => 'Pastga köçiriş',
            ],

            'move_up' => [
                'label' => 'Yuqoriga köçiriş',
            ],

            'reorder' => [
                'label' => 'Qatorni köçiriş',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Amallar',
            ],

            'reorder' => [
                'label' => 'Tartibini özgartiriş',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Kalit söz',
            ],

            'value' => [
                'label' => 'Qiymat',
            ],

        ],

        'reordering' => [
            'row' => 'Qator',
            'position' => ':label, :count tadan :position-örin',
            'moved' => ':label :count tadan :position-öringa köçirildi',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Yuklangan fayllar quyidagi turda bölişi kerak: :values.',

        'file_attachments_max_size_message' => 'Yuklangan fayllar :max kilobaytdan oşmasligi kerak.',

        'tools' => [
            'attach_files' => 'Fayl biriktiriş',
            'blockquote' => 'Iqtibos',
            'bold' => 'Qalin',
            'bullet_list' => 'Nuqtalangan röyxat',
            'code_block' => 'Kod',
            'heading' => 'Sarlavha',
            'italic' => 'Burilgan',
            'link' => 'Havola',
            'ordered_list' => 'Raqamli röyxat',
            'redo' => 'Qaytariş',
            'strike' => 'Çizilgan',
            'table' => 'Jadval',
            'undo' => 'Bekor qiliş',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Tanlaş',

                'actions' => [

                    'select' => [
                        'label' => 'Tanlaş',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Ha',
            'false' => 'Yöq',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Element',
            'position' => ':label, :count tadan :position-örin',
            'moved' => ':label :count tadan :position-öringa köçirildi',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Amallar',
            ],

            'reorder' => [
                'label' => 'Tartibini özgartiriş',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => ':label qöşiş',
            ],

            'add_between' => [
                'label' => 'Orasiga qöşiş',
            ],

            'delete' => [
                'label' => 'Öçiriş',
            ],

            'clone' => [
                'label' => 'Nusxalaş (klonlaş)',
            ],

            'reorder' => [
                'label' => 'Köçiriş',
            ],

            'move_down' => [
                'label' => 'Pastga köçiriş',
            ],

            'move_up' => [
                'label' => 'Yuqoriga köçiriş',
            ],

            'collapse' => [
                'label' => 'Yiğiş',
            ],

            'expand' => [
                'label' => 'Yoyiş',
            ],

            'collapse_all' => [
                'label' => 'Barçasini yiğiş',
            ],

            'expand_all' => [
                'label' => 'Barçasini yoyiş',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Fayl yuklaş',

                'modal' => [

                    'heading' => 'Fayl yuklaş',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Fayl',
                                'existing' => 'Faylni almaştiriş',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Muqobil matn',
                                'existing' => 'Muqobil matnni özgartiriş',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Panelni yopiş',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Qöyiş',
                        ],

                        'save' => [
                            'label' => 'Saqlaş',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Tör',

                'modal' => [

                    'heading' => 'Tör',

                    'form' => [

                        'preset' => [

                            'label' => 'Tayyor şablon',

                            'placeholder' => 'Tanlanmagan',

                            'options' => [
                                'two' => 'Ikkita',
                                'three' => 'Uçta',
                                'four' => 'Törtta',
                                'five' => 'Beşta',
                                'two_start_third' => 'Ikkita (boşida uçdan bir)',
                                'two_end_third' => 'Ikkita (oxirida uçdan bir)',
                                'two_start_fourth' => 'Ikkita (boşida törtdan bir)',
                                'two_end_fourth' => 'Ikkita (oxirida törtdan bir)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Ustunlar',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Qaysi ekran ölçamidan',

                            'options' => [
                                'default' => 'Barçasi',
                                'sm' => 'Kiçik',
                                'md' => 'Örta',
                                'lg' => 'Katta',
                                'xl' => 'Juda katta',
                                '2xl' => 'Eng katta',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Ikkita assimetrik ustun',
                        ],

                        'start_span' => [
                            'label' => 'Boşidagi kenglik',
                        ],

                        'end_span' => [
                            'label' => 'Oxiridagi kenglik',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Havola',

                'modal' => [

                    'heading' => 'Havola',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Yangi oynada oçiş',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Matn rangi',

                'modal' => [

                    'heading' => 'Matn rangi',

                    'form' => [

                        'color' => [
                            'label' => 'Rang',

                            'options' => [
                                'slate' => 'Kökimtir kulrang',
                                'gray' => 'Kulrang',
                                'zinc' => 'Rux rangi',
                                'neutral' => 'Neytral',
                                'stone' => 'Toş rangi',
                                'mauve' => 'Oç binafşa',
                                'olive' => 'Zaytun rang',
                                'mist' => 'Tuman rangi',
                                'taupe' => 'Jigarrang kulrang',
                                'red' => 'Qizil',
                                'orange' => 'Töq sariq',
                                'amber' => 'Qahrabo rang',
                                'yellow' => 'Sariq',
                                'lime' => 'Laym rang',
                                'green' => 'Yaşil',
                                'emerald' => 'Zumrad rang',
                                'teal' => 'Moviy yaşil',
                                'cyan' => 'Zangori',
                                'sky' => 'Havorang',
                                'blue' => 'Kök',
                                'indigo' => 'Indigo',
                                'violet' => 'Binafşa',
                                'purple' => 'Töq binafşa',
                                'fuchsia' => 'Fuksiya',
                                'pink' => 'Puşti',
                                'rose' => 'Atirgul rang',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Boşqa rang',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Blokni öçiriş',
                ],

                'edit' => [
                    'label' => 'Blokni tahrirlaş',
                ],

            ],

            'no_search_results_message' => 'Sörovingizga mos keladigan bloklar yöq.',

            'search_label' => 'Bloklarni qidiriş',

            'search_prompt' => 'Bloklarni qidiriş',

        ],

        'file_attachments_accepted_file_types_message' => 'Yuklangan fayllar quyidagi turda bölişi kerak: :values.',

        'file_attachments_max_size_message' => 'Yuklangan fayllar :max kilobaytdan oşmasligi kerak.',

        'no_merge_tag_search_results_message' => 'Örniga qöyiş teglari topilmadi.',

        'mentions' => [
            'no_options_message' => 'Variantlar mavjud emas.',
            'no_search_results_message' => 'Sörovingizga mos keladigan natijalar yöq.',
            'search_prompt' => 'Qidiruv uçun matn kiriting...',
            'searching_message' => 'Qidirilmoqda...',
        ],

        'toolbar' => [
            'label' => 'Muharrir asboblar paneli',
        ],

        'tools' => [
            'align_center' => 'Markazga tekislaş',
            'align_end' => 'Oxiriga tekislaş',
            'align_justify' => 'Ikki tomonga tekislaş',
            'align_start' => 'Boşiga tekislaş',
            'attach_files' => 'Fayl biriktiriş',
            'blockquote' => 'Iqtibos',
            'bold' => 'Qalin',
            'bullet_list' => 'Nuqtalangan röyxat',
            'clear_formatting' => 'Formatlaşni tozalaş',
            'code' => 'Satr içidagi kod',
            'code_block' => 'Kod',
            'custom_blocks' => 'Bloklar',
            'details' => 'Yoyiladigan matn',
            'h1' => 'Nomi',
            'h2' => 'Sarlavha 2',
            'h3' => 'Sarlavha 3',
            'h4' => 'Sarlavha 4',
            'h5' => 'Sarlavha 5',
            'h6' => 'Sarlavha 6',
            'grid' => 'Tör',
            'grid_delete' => 'Törni öçiriş',
            'highlight' => 'Ajratib körsatiş',
            'horizontal_rule' => 'Gorizontal çiziq',
            'italic' => 'Burilgan',
            'lead' => 'Kiriş matni',
            'link' => 'Havola',
            'merge_tags' => 'Örniga qöyiş teglari',
            'ordered_list' => 'Raqamli röyxat',
            'paragraph' => 'Paragraf',
            'redo' => 'Qaytariş',
            'small' => 'Kiçik matn',
            'strike' => 'Çizilgan',
            'subscript' => 'Pastki indeks',
            'superscript' => 'Yuqori indeks',
            'table' => 'Jadval',
            'table_delete' => 'Jadvalni öçiriş',
            'table_add_column_before' => 'Oldiga ustun qöşiş',
            'table_add_column_after' => 'Keyiniga ustun qöşiş',
            'table_delete_column' => 'Ustunni öçiriş',
            'table_add_row_before' => 'Yuqoriga qator qöşiş',
            'table_add_row_after' => 'Pastga qator qöşiş',
            'table_delete_row' => 'Qatorni öçiriş',
            'table_merge_cells' => 'Kataklarni birlaştiriş',
            'table_split_cell' => 'Katakni böliş',
            'table_toggle_header_row' => 'Sarlavha qatorini yoqiş/öçiriş',
            'table_toggle_header_cell' => 'Sarlavha katagini yoqiş/öçiriş',
            'text_color' => 'Matn rangi',
            'underline' => 'Pastki çiziq',
            'undo' => 'Bekor qiliş',
        ],

        'uploading_file_message' => 'Fayl yuklanmoqda...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Tanlovni tozalaş',
            ],

            'create_option' => [

                'label' => 'Yaratiş',

                'modal' => [

                    'heading' => 'Yaratiş',

                    'actions' => [

                        'create' => [
                            'label' => 'Yaratiş',
                        ],

                        'create_another' => [
                            'label' => 'Yana boşqa yaratiş',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Tahrirlaş',

                'modal' => [

                    'heading' => 'Tahrirlaş',

                    'actions' => [

                        'save' => [
                            'label' => 'Saqlaş',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => ':labelni olib taşlaş',
            ],

        ],

        'boolean' => [
            'true' => 'Ha',
            'false' => 'Yöq',
        ],

        'error_message' => 'Variantlarni yuklab bölmadi. Iltimos, qayta urinib köring.',

        'loading_message' => 'Yuklanmoqda...',

        'max_items_message' => 'Faqat :countta tanlaş mumkin.',

        'no_options_message' => 'Variantlar mavjud emas.',

        'no_search_results_message' => 'Sörovingizga mos keladigan natijalar yöq.',

        'placeholder' => 'Variant tanlaş',

        'required_description' => 'Variantni tanlang.',

        'searching_message' => 'Qidirilmoqda...',

        'search_label' => 'Qidiriş',

        'search_prompt' => 'Qidiruv uçun matn kiriting...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Öçiriş',
            ],

        ],

        'placeholder' => 'Yangi teg',

        'tag_added' => 'Qöşildi: :tag',

        'tag_removed' => 'Olib taşlandi: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Nusxalaş',
                'message' => 'Nusxalandi',
            ],

            'hide_password' => [
                'label' => 'Parolni yaşiriş',
            ],

            'show_password' => [
                'label' => 'Parolni körsatiş',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Kamida bitta variantni tanlang.',

        'boolean' => [
            'true' => 'Ha',
            'false' => 'Yöq',
        ],

    ],

];
