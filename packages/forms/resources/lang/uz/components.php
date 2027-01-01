<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Blok',
            'position' => ":label, :count tadan :position-o'rin",
            'moved' => ":label :count tadan :position-o'ringa ko'chirildi",
        ],

        'actions' => [

            'clone' => [
                'label' => 'Nusxalash',
            ],

            'add' => [

                'label' => ":labelga qo'shish",

                'modal' => [

                    'heading' => ":labelga qo'shish",

                    'actions' => [

                        'add' => [
                            'label' => "Qo'shish",
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Orasiga kiritish',

                'modal' => [

                    'heading' => ":labelga qo'shish",

                    'actions' => [

                        'add' => [
                            'label' => "Qo'shish",
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => "O'chirish",
            ],

            'edit' => [

                'label' => "O'zgartirish",

                'modal' => [

                    'heading' => "O'zgartirish",

                    'actions' => [

                        'save' => [
                            'label' => "O'zgarishlarni saqlash",
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => "Ko'chirish",
            ],

            'move_down' => [
                'label' => "Pastga ko'chirish",
            ],

            'move_up' => [
                'label' => "Yuqoriga ko'chirish",
            ],

            'collapse' => [
                'label' => "Yig'ish",
            ],

            'expand' => [
                'label' => 'Yoyish',
            ],

            'collapse_all' => [
                'label' => "Barchasini yig'ish",
            ],

            'expand_all' => [
                'label' => 'Barchasini yoyish',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => "So'rovingizga mos keladigan bloklar yo'q.",

            'search_prompt' => 'Bloklarni qidirish',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Kamida bitta variantni tanlang.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Barchasini tanlamaslik',
            ],

            'select_all' => [
                'label' => 'Barchasini belgilash',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Rang tanlagich',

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
                'label' => 'Yuklab olish',
            ],

            'open' => [
                'label' => 'Yangi oynada ochish',
            ],

        ],

        'editor' => [

            'label' => 'Rasm muharriri',

            'actions' => [

                'cancel' => [
                    'label' => 'Bekor qilish',
                ],

                'drag_crop' => [
                    'label' => 'Kesish rejimi',
                ],

                'drag_move' => [
                    'label' => "Ko'chirish rejimi",
                ],

                'flip_horizontal' => [
                    'label' => 'Gorizontal ravishda aylantirish',
                ],

                'flip_vertical' => [
                    'label' => 'Vertikal ravishda aylantirish',
                ],

                'move_down' => [
                    'label' => "Pastga ko'chirish",
                ],

                'move_left' => [
                    'label' => "Chapga ko'chirish",
                ],

                'move_right' => [
                    'label' => "O'ngga ko'chirish",
                ],

                'move_up' => [
                    'label' => "Yuqoriga ko'chirish",
                ],

                'reset' => [
                    'label' => "Qayta o'rnatish",
                ],

                'rotate_left' => [
                    'label' => 'Chapga burish',
                ],

                'rotate_right' => [
                    'label' => "O'ngga burish",
                ],

                'set_aspect_ratio' => [
                    'label' => 'Aspekt nisbati :ratio',
                ],

                'save' => [
                    'label' => 'Saqlash',
                ],

                'zoom_100' => [
                    'label' => '100% gacha oshirish',
                ],

                'zoom_in' => [
                    'label' => 'Kattalashtirish',
                ],

                'zoom_out' => [
                    'label' => 'Kichiklashtirish',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Balandlik',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Aylanish',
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
                    'confirmation' => "SVG fayllarni tahrirlash tavsiya etilmaydi, chunki masshtab o‘tkazishda sifat yo‘qolishi mumkin.\n Davom etishni xohlaysizmi?",
                    'disabled' => 'SVG fayllarini tahrirlash bloklangan, chunki masshtab oʻlchashda sifat yoʻqolishi mumkin.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => "Qator qo'shish",
            ],

            'delete' => [
                'label' => "Qatorni o'chirish",
            ],

            'move_down' => [
                'label' => "Pastga ko'chirish",
            ],

            'move_up' => [
                'label' => "Yuqoriga ko'chirish",
            ],

            'reorder' => [
                'label' => "Qatorni ko'chirish",
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Amallar',
            ],

            'reorder' => [
                'label' => "Tartibini o'zgartirish",
            ],

        ],

        'fields' => [

            'key' => [
                'label' => "Kalit so'z",
            ],

            'value' => [
                'label' => 'Qiymat',
            ],

        ],

        'reordering' => [
            'row' => 'Qator',
            'position' => ":label, :count tadan :position-o'rin",
            'moved' => ":label :count tadan :position-o'ringa ko'chirildi",
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => "Yuklangan fayllar quyidagi turda bo'lishi kerak: :values.",

        'file_attachments_max_size_message' => 'Yuklangan fayllar :max kilobaytdan oshmasligi kerak.',

        'tools' => [
            'attach_files' => 'Fayl biriktirish',
            'blockquote' => 'Iqtibos',
            'bold' => 'Qalin',
            'bullet_list' => "Nuqtalangan ro'yxat",
            'code_block' => 'Kod',
            'heading' => 'Sarlavha',
            'italic' => 'Burilgan',
            'link' => 'Havola',
            'ordered_list' => "Raqamli ro'yxat",
            'redo' => 'Qaytarish',
            'strike' => 'Chizilgan',
            'table' => 'Jadval',
            'undo' => 'Bekor qilish',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Tanlash',

                'actions' => [

                    'select' => [
                        'label' => 'Tanlash',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Ha',
            'false' => "Yo'q",
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Element',
            'position' => ":label, :count tadan :position-o'rin",
            'moved' => ":label :count tadan :position-o'ringa ko'chirildi",
        ],

        'columns' => [

            'actions' => [
                'label' => 'Amallar',
            ],

            'reorder' => [
                'label' => "Tartibini o'zgartirish",
            ],

        ],

        'actions' => [

            'add' => [
                'label' => ":label qo'shish",
            ],

            'add_between' => [
                'label' => "Orasiga qo'shish",
            ],

            'delete' => [
                'label' => "O'chirish",
            ],

            'clone' => [
                'label' => 'Nusxalash (klonlash)',
            ],

            'reorder' => [
                'label' => "Ko'chirish",
            ],

            'move_down' => [
                'label' => "Pastga ko'chirish",
            ],

            'move_up' => [
                'label' => "Yuqoriga ko'chirish",
            ],

            'collapse' => [
                'label' => "Yig'ish",
            ],

            'expand' => [
                'label' => 'Yoyish',
            ],

            'collapse_all' => [
                'label' => "Barchasini yig'ish",
            ],

            'expand_all' => [
                'label' => 'Barchasini yoyish',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Fayl yuklash',

                'modal' => [

                    'heading' => 'Fayl yuklash',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Fayl',
                                'existing' => 'Faylni almashtirish',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Muqobil matn',
                                'existing' => "Muqobil matnni o'zgartirish",
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Panelni yopish',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => "Qo'yish",
                        ],

                        'save' => [
                            'label' => 'Saqlash',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => "To'r",

                'modal' => [

                    'heading' => "To'r",

                    'form' => [

                        'preset' => [

                            'label' => 'Tayyor shablon',

                            'placeholder' => 'Tanlanmagan',

                            'options' => [
                                'two' => 'Ikkita',
                                'three' => 'Uchta',
                                'four' => "To'rtta",
                                'five' => 'Beshta',
                                'two_start_third' => 'Ikkita (boshida uchdan bir)',
                                'two_end_third' => 'Ikkita (oxirida uchdan bir)',
                                'two_start_fourth' => "Ikkita (boshida to'rtdan bir)",
                                'two_end_fourth' => "Ikkita (oxirida to'rtdan bir)",
                            ],
                        ],

                        'columns' => [
                            'label' => 'Ustunlar',
                        ],

                        'from_breakpoint' => [

                            'label' => "Qaysi ekran o'lchamidan",

                            'options' => [
                                'default' => 'Barchasi',
                                'sm' => 'Kichik',
                                'md' => "O'rta",
                                'lg' => 'Katta',
                                'xl' => 'Juda katta',
                                '2xl' => 'Eng katta',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Ikkita assimetrik ustun',
                        ],

                        'start_span' => [
                            'label' => 'Boshidagi kenglik',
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
                            'label' => 'Yangi oynada ochish',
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
                                'slate' => "Ko'kimtir kulrang",
                                'gray' => 'Kulrang',
                                'zinc' => 'Rux rangi',
                                'neutral' => 'Neytral',
                                'stone' => 'Tosh rangi',
                                'mauve' => 'Och binafsha',
                                'olive' => 'Zaytun rang',
                                'mist' => 'Tuman rangi',
                                'taupe' => 'Jigarrang kulrang',
                                'red' => 'Qizil',
                                'orange' => "To'q sariq",
                                'amber' => 'Qahrabo rang',
                                'yellow' => 'Sariq',
                                'lime' => 'Laym rang',
                                'green' => 'Yashil',
                                'emerald' => 'Zumrad rang',
                                'teal' => 'Moviy yashil',
                                'cyan' => 'Zangori',
                                'sky' => 'Havorang',
                                'blue' => "Ko'k",
                                'indigo' => 'Indigo',
                                'violet' => 'Binafsha',
                                'purple' => "To'q binafsha",
                                'fuchsia' => 'Fuksiya',
                                'pink' => 'Pushti',
                                'rose' => 'Atirgul rang',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Boshqa rang',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => "Blokni o'chirish",
                ],

                'edit' => [
                    'label' => 'Blokni tahrirlash',
                ],

            ],

            'no_search_results_message' => "So'rovingizga mos keladigan bloklar yo'q.",

            'search_label' => 'Bloklarni qidirish',

            'search_prompt' => 'Bloklarni qidirish',

        ],

        'file_attachments_accepted_file_types_message' => "Yuklangan fayllar quyidagi turda bo'lishi kerak: :values.",

        'file_attachments_max_size_message' => 'Yuklangan fayllar :max kilobaytdan oshmasligi kerak.',

        'no_merge_tag_search_results_message' => "O'rniga qo'yish teglari topilmadi.",

        'mentions' => [
            'no_options_message' => 'Variantlar mavjud emas.',
            'no_search_results_message' => "So'rovingizga mos keladigan natijalar yo'q.",
            'search_prompt' => 'Qidiruv uchun matn kiriting...',
            'searching_message' => 'Qidirilmoqda...',
        ],

        'toolbar' => [
            'label' => 'Muharrir asboblar paneli',
        ],

        'tools' => [
            'align_center' => 'Markazga tekislash',
            'align_end' => 'Oxiriga tekislash',
            'align_justify' => 'Ikki tomonga tekislash',
            'align_start' => 'Boshiga tekislash',
            'attach_files' => 'Fayl biriktirish',
            'blockquote' => 'Iqtibos',
            'bold' => 'Qalin',
            'bullet_list' => "Nuqtalangan ro'yxat",
            'clear_formatting' => 'Formatlashni tozalash',
            'code' => 'Satr ichidagi kod',
            'code_block' => 'Kod',
            'custom_blocks' => 'Bloklar',
            'details' => 'Yoyiladigan matn',
            'h1' => 'Nomi',
            'h2' => 'Sarlavha 2',
            'h3' => 'Sarlavha 3',
            'h4' => 'Sarlavha 4',
            'h5' => 'Sarlavha 5',
            'h6' => 'Sarlavha 6',
            'grid' => "To'r",
            'grid_delete' => "To'rni o'chirish",
            'highlight' => "Ajratib ko'rsatish",
            'horizontal_rule' => 'Gorizontal chiziq',
            'italic' => 'Burilgan',
            'lead' => 'Kirish matni',
            'link' => 'Havola',
            'merge_tags' => "O'rniga qo'yish teglari",
            'ordered_list' => "Raqamli ro'yxat",
            'paragraph' => 'Paragraf',
            'redo' => 'Qaytarish',
            'small' => 'Kichik matn',
            'strike' => 'Chizilgan',
            'subscript' => 'Pastki indeks',
            'superscript' => 'Yuqori indeks',
            'table' => 'Jadval',
            'table_delete' => "Jadvalni o'chirish",
            'table_add_column_before' => "Oldiga ustun qo'shish",
            'table_add_column_after' => "Keyiniga ustun qo'shish",
            'table_delete_column' => "Ustunni o'chirish",
            'table_add_row_before' => "Yuqoriga qator qo'shish",
            'table_add_row_after' => "Pastga qator qo'shish",
            'table_delete_row' => "Qatorni o'chirish",
            'table_merge_cells' => 'Kataklarni birlashtirish',
            'table_split_cell' => "Katakni bo'lish",
            'table_toggle_header_row' => "Sarlavha qatorini yoqish/o'chirish",
            'table_toggle_header_cell' => "Sarlavha katagini yoqish/o'chirish",
            'text_color' => 'Matn rangi',
            'underline' => 'Pastki chiziq',
            'undo' => 'Bekor qilish',
        ],

        'uploading_file_message' => 'Fayl yuklanmoqda...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Tanlovni tozalash',
            ],

            'create_option' => [

                'label' => 'Yaratish',

                'modal' => [

                    'heading' => 'Yaratish',

                    'actions' => [

                        'create' => [
                            'label' => 'Yaratish',
                        ],

                        'create_another' => [
                            'label' => 'Yana boshqa yaratish',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Tahrirlash',

                'modal' => [

                    'heading' => 'Tahrirlash',

                    'actions' => [

                        'save' => [
                            'label' => 'Saqlash',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => ':labelni olib tashlash',
            ],

        ],

        'boolean' => [
            'true' => 'Ha',
            'false' => "Yo'q",
        ],

        'error_message' => "Variantlarni yuklab bo'lmadi. Iltimos, qayta urinib ko'ring.",

        'loading_message' => 'Yuklanmoqda...',

        'max_items_message' => 'Faqat :countta tanlash mumkin.',

        'no_options_message' => 'Variantlar mavjud emas.',

        'no_search_results_message' => "So'rovingizga mos keladigan natijalar yo'q.",

        'placeholder' => 'Variant tanlash',

        'required_description' => 'Variantni tanlang.',

        'searching_message' => 'Qidirilmoqda...',

        'search_label' => 'Qidirish',

        'search_prompt' => 'Qidiruv uchun matn kiriting...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => "O'chirish",
            ],

        ],

        'placeholder' => 'Yangi teg',

        'tag_added' => "Qo'shildi: :tag",

        'tag_removed' => 'Olib tashlandi: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Nusxalash',
                'message' => 'Nusxalandi',
            ],

            'hide_password' => [
                'label' => 'Parolni yashirish',
            ],

            'show_password' => [
                'label' => "Parolni ko'rsatish",
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Kamida bitta variantni tanlang.',

        'boolean' => [
            'true' => 'Ha',
            'false' => "Yo'q",
        ],

    ],

];
