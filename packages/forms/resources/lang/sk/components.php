<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Blok',
            'position' => ':label, pozícia :position z :count',
            'moved' => ':label je teraz na pozícii :position z :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Duplikovať',
            ],

            'add' => [

                'label' => 'Pridať do :label',

                'modal' => [

                    'heading' => 'Pridať do :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Pridať',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Pridať medzi bloky',

                'modal' => [

                    'heading' => 'Pridať do :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Pridať',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Odstrániť',
            ],

            'edit' => [

                'label' => 'Upraviť',

                'modal' => [

                    'heading' => 'Upraviť blok',

                    'actions' => [

                        'save' => [
                            'label' => 'Uložiť zmeny',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Presunúť',
            ],

            'move_down' => [
                'label' => 'Presunúť dole',
            ],

            'move_up' => [
                'label' => 'Presunúť hore',
            ],

            'collapse' => [
                'label' => 'Zbaliť',
            ],

            'expand' => [
                'label' => 'Rozbaliť',
            ],

            'collapse_all' => [
                'label' => 'Zbaliť všetko',
            ],

            'expand_all' => [
                'label' => 'Rozbaliť všetko',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Žiadne bloky nezodpovedajú vášmu hľadaniu.',

            'search_prompt' => 'Hľadať bloky',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Vyberte aspoň jednu možnosť.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Odznačiť všetko',
            ],

            'select_all' => [
                'label' => 'Označiť všetko',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Výber farby',

        'actions' => [

            'eye_dropper' => [
                'label' => 'Vybrať farbu z obrazovky',
            ],

        ],

        'preset_colors' => [
            'label' => 'Prednastavené farby',
        ],

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Mesiac',
        ],

        'year_input' => [
            'label' => 'Rok',
        ],

        'hour_input' => [
            'label' => 'Hodina',
        ],

        'minute_input' => [
            'label' => 'Minúta',
        ],

        'second_input' => [
            'label' => 'Sekunda',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Žiadne nahrané súbory',

        'actions' => [

            'download' => [
                'label' => 'Stiahnuť',
            ],

            'open' => [
                'label' => 'Otvoriť v novej záložke',
            ],

        ],

        'editor' => [

            'label' => 'Editor obrázkov',

            'actions' => [

                'cancel' => [
                    'label' => 'Zrušiť',
                ],

                'drag_crop' => [
                    'label' => 'Ťahaním orezať (crop)',
                ],

                'drag_move' => [
                    'label' => 'Ťahaním posunúť (move)',
                ],

                'flip_horizontal' => [
                    'label' => 'Preklopiť obrázok horizontálne',
                ],

                'flip_vertical' => [
                    'label' => 'Preklopiť obrázok vertikálne',
                ],

                'move_down' => [
                    'label' => 'Presunúť obrázok dole',
                ],

                'move_left' => [
                    'label' => 'Presunúť obrázok doľava',
                ],

                'move_right' => [
                    'label' => 'Presunúť obrázok doprava',
                ],

                'move_up' => [
                    'label' => 'Presunúť obrázok hore',
                ],

                'reset' => [
                    'label' => 'Resetovať',
                ],

                'rotate_left' => [
                    'label' => 'Otočiť obrázok doľava',
                ],

                'rotate_right' => [
                    'label' => 'Otočiť obrázok doprava',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Nastaviť pomer strán na :ratio',
                ],

                'save' => [
                    'label' => 'Uložiť',
                ],

                'zoom_100' => [
                    'label' => 'Priblížiť obrázok na 100%',
                ],

                'zoom_in' => [
                    'label' => 'Priblížiť',
                ],

                'zoom_out' => [
                    'label' => 'Oddiaľiť',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Výška',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Rotácia',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Šírka',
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

                'label' => 'Pomery strán',

                'no_fixed' => [
                    'label' => 'Voľne',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => "Úprava SVG obrázkov nie je odporúčaná, pretože zmena veľkosti môže znížiť kvalitu.\n Naozaj chcete pokračovať?",
                    'disabled' => 'Úprava SVG obrázkov nie je dostupná, pretože zmena veľkosti môže znížiť kvalitu.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Pridať riadok',
            ],

            'delete' => [
                'label' => 'Odstrániť riadok',
            ],

            'move_down' => [
                'label' => 'Presunúť dole',
            ],

            'move_up' => [
                'label' => 'Presunúť hore',
            ],

            'reorder' => [
                'label' => 'Presunúť riadok',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Akcie',
            ],

            'reorder' => [
                'label' => 'Presunúť',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Kľúč',
            ],

            'value' => [
                'label' => 'Hodnota',
            ],

        ],

        'reordering' => [
            'row' => 'Riadok',
            'position' => ':label, pozícia :position z :count',
            'moved' => ':label je teraz na pozícii :position z :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Nahrané súbory musia byť typu: :values.',

        'file_attachments_max_size_message' => 'Nahrané súbory nesmú byť väčšie ako :max kilobajtov.',

        'tools' => [
            'attach_files' => 'Pripojiť súbory',
            'blockquote' => 'Citát',
            'bold' => 'Tučné písmo',
            'bullet_list' => 'Odrážkový zoznam',
            'code_block' => 'Blok kódu',
            'heading' => 'Nadpis',
            'italic' => 'Kurzíva',
            'link' => 'Odkaz',
            'ordered_list' => 'Číslovaný zoznam',
            'redo' => 'Vpred',
            'strike' => 'Prečiarknutie',
            'table' => 'Tabuľka',
            'undo' => 'Späť',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Vybrať',

                'actions' => [

                    'select' => [
                        'label' => 'Vybrať',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Áno',
            'false' => 'Nie',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Položka',
            'position' => ':label, pozícia :position z :count',
            'moved' => ':label je teraz na pozícii :position z :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Akcie',
            ],

            'reorder' => [
                'label' => 'Presunúť',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Pridať do :label',
            ],

            'add_between' => [
                'label' => 'Vložiť medzi',
            ],

            'delete' => [
                'label' => 'Odstrániť',
            ],

            'clone' => [
                'label' => 'Duplikovať',
            ],

            'reorder' => [
                'label' => 'Presunúť',
            ],

            'move_down' => [
                'label' => 'Presunúť dole',
            ],

            'move_up' => [
                'label' => 'Presunúť hore',
            ],

            'collapse' => [
                'label' => 'Zbaliť',
            ],

            'expand' => [
                'label' => 'Rozbaliť',
            ],

            'collapse_all' => [
                'label' => 'Zbaliť všetko',
            ],

            'expand_all' => [
                'label' => 'Rozbaliť všetko',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Nahrať súbor',

                'modal' => [

                    'heading' => 'Nahrať súbor',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Súbor',
                                'existing' => 'Nahradiť súbor',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Alternatívny text',
                                'existing' => 'Zmeniť alternatívny text',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Zavrieť panel',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Vložiť',
                        ],

                        'save' => [
                            'label' => 'Uložiť',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Mriežka',

                'modal' => [

                    'heading' => 'Mriežka',

                    'form' => [

                        'preset' => [

                            'label' => 'Prednastavenie',

                            'placeholder' => 'Žiadne',

                            'options' => [
                                'two' => 'Dva',
                                'three' => 'Tri',
                                'four' => 'Štyri',
                                'five' => 'Päť',
                                'two_start_third' => 'Dva (prvý zaberá tretinu)',
                                'two_end_third' => 'Dva (druhý zaberá tretinu)',
                                'two_start_fourth' => 'Dva (prvý zaberá štvrtinu)',
                                'two_end_fourth' => 'Dva (druhý zaberá štvrtinu)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Stĺpce',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Od breakpointu',

                            'options' => [
                                'default' => 'Všetko',
                                'sm' => 'Malý',
                                'md' => 'Stredný',
                                'lg' => 'Veľký',
                                'xl' => 'Extra veľký',
                                '2xl' => 'Dvakrát extra veľký',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Dva asymetrické stĺpce',
                        ],

                        'start_span' => [
                            'label' => 'Začiatok rozsahu',
                        ],

                        'end_span' => [
                            'label' => 'Koniec rozsahu',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Odkaz',

                'modal' => [

                    'heading' => 'Odkaz',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Otvoriť v novej záložke',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Farba textu',

                'modal' => [

                    'heading' => 'Farba textu',

                    'form' => [

                        'color' => [
                            'label' => 'Farba',

                            'options' => [
                                'slate' => 'Bridlicová',
                                'gray' => 'Sivá',
                                'zinc' => 'Zinková',
                                'neutral' => 'Neutrálna',
                                'stone' => 'Kamenná',
                                'mauve' => 'Staroružová',
                                'olive' => 'Olivová',
                                'mist' => 'Hmlová',
                                'taupe' => 'Taupe',
                                'red' => 'Červená',
                                'orange' => 'Oranžová',
                                'amber' => 'Jantárová',
                                'yellow' => 'Žltá',
                                'lime' => 'Limetková',
                                'green' => 'Zelená',
                                'emerald' => 'Smaragdová',
                                'teal' => 'Modrozelená',
                                'cyan' => 'Azúrová',
                                'sky' => 'Nebeská',
                                'blue' => 'Modrá',
                                'indigo' => 'Indigová',
                                'violet' => 'Fialová',
                                'purple' => 'Purpurová',
                                'fuchsia' => 'Fuchsiová',
                                'pink' => 'Ružová',
                                'rose' => 'Ružová',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Vlastná farba',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Odstrániť blok',
                ],

                'edit' => [
                    'label' => 'Upraviť blok',
                ],

            ],

            'no_search_results_message' => 'Žiadne bloky nezodpovedajú vášmu hľadaniu.',

            'search_label' => 'Hľadať bloky',

            'search_prompt' => 'Hľadať bloky',

        ],

        'file_attachments_accepted_file_types_message' => 'Nahrané súbory musia byť typu: :values.',

        'file_attachments_max_size_message' => 'Nahrané súbory nesmú byť väčšie ako :max kilobajtov.',

        'no_merge_tag_search_results_message' => 'Žiadne výsledky pre značky zlučovania.',

        'mentions' => [
            'no_options_message' => 'Nie sú dostupné žiadne možnosti.',
            'no_search_results_message' => 'Žiadne výsledky nezodpovedajú vášmu hľadaniu.',
            'search_prompt' => 'Začnite písať na vyhľadávanie...',
            'searching_message' => 'Hľadám...',
        ],

        'toolbar' => [
            'label' => 'Panel nástrojov',
        ],

        'tools' => [
            'align_center' => 'Zarovnať na stred',
            'align_end' => 'Zarovnať vpravo',
            'align_justify' => 'Zarovnať do bloku',
            'align_start' => 'Zarovnať vľavo',
            'attach_files' => 'Pripojiť súbory',
            'blockquote' => 'Citát',
            'bold' => 'Tučné písmo',
            'bullet_list' => 'Odrážkový zoznam',
            'clear_formatting' => 'Vymazať formátovanie',
            'code' => 'Kód',
            'code_block' => 'Blok kódu',
            'custom_blocks' => 'Bloky',
            'details' => 'Detaily',
            'h1' => 'Nadpis',
            'h2' => 'Nadpis 2',
            'h3' => 'Nadpis 3',
            'h4' => 'Nadpis 4',
            'h5' => 'Nadpis 5',
            'h6' => 'Nadpis 6',
            'grid' => 'Mriežka',
            'grid_delete' => 'Odstrániť mriežku',
            'highlight' => 'Zvýrazniť',
            'horizontal_rule' => 'Vodorovná čiara',
            'italic' => 'Kurzíva',
            'lead' => 'Úvodný text',
            'link' => 'Odkaz',
            'merge_tags' => 'Zlúčiť značky',
            'ordered_list' => 'Číslovaný zoznam',
            'paragraph' => 'Odsek',
            'redo' => 'Vpred',
            'small' => 'Malý text',
            'strike' => 'Prečiarknutie',
            'subscript' => 'Dolný index',
            'superscript' => 'Horný index',
            'table' => 'Tabuľka',
            'table_delete' => 'Odstrániť tabuľku',
            'table_add_column_before' => 'Pridať stĺpec pred',
            'table_add_column_after' => 'Pridať stĺpec za',
            'table_delete_column' => 'Odstrániť stĺpec',
            'table_add_row_before' => 'Pridať riadok nad',
            'table_add_row_after' => 'Pridať riadok pod',
            'table_delete_row' => 'Odstrániť riadok',
            'table_merge_cells' => 'Zlúčiť bunky',
            'table_split_cell' => 'Rozdeliť bunku',
            'table_toggle_header_row' => 'Prepnúť riadok hlavičky',
            'table_toggle_header_cell' => 'Prepnúť bunku hlavičky',
            'text_color' => 'Farba textu',
            'underline' => 'Podčiarknutie',
            'undo' => 'Späť',
        ],

        'uploading_file_message' => 'Nahráva sa súbor...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Vymazať výber',
            ],

            'create_option' => [

                'label' => 'Vytvoriť',

                'modal' => [

                    'heading' => 'Vytvoriť',

                    'actions' => [

                        'create' => [
                            'label' => 'Vytvoriť',
                        ],

                        'create_another' => [
                            'label' => 'Vytvoriť a pridať ďalšie',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Upraviť',

                'modal' => [

                    'heading' => 'Upraviť',

                    'actions' => [

                        'save' => [
                            'label' => 'Uložiť',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Odstrániť :label',
            ],

        ],

        'boolean' => [
            'true' => 'Áno',
            'false' => 'Nie',
        ],

        'error_message' => 'Možnosti sa nepodarilo načítať. Skúste to prosím znova.',

        'loading_message' => 'Načítam...',

        'max_items_message' => 'Maximálny počet pre výber je: :count.',

        'no_options_message' => 'Nie sú dostupné žiadne možnosti.',

        'no_search_results_message' => 'Žiadne možnosti neodpovedajú vášmu hľadaniu.',

        'placeholder' => 'Vyberte možnosť',

        'required_description' => 'Vyberte možnosť.',

        'searching_message' => 'Hľadám...',

        'search_label' => 'Hľadať',

        'search_prompt' => 'Začnite písať...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Odstrániť',
            ],

        ],

        'placeholder' => 'Nová značka',

        'tag_added' => 'Pridané: :tag',

        'tag_removed' => 'Odstránené: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Kopírovať',
                'message' => 'Skopírované',
            ],

            'hide_password' => [
                'label' => 'Skryť heslo',
            ],

            'show_password' => [
                'label' => 'Zobraziť heslo',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Vyberte aspoň jednu možnosť.',

        'boolean' => [
            'true' => 'Áno',
            'false' => 'Nie',
        ],

    ],

];
