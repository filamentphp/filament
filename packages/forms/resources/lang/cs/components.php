<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Blok',
            'position' => ':label, pozice :position z :count',
            'moved' => ':label je nyní na pozici :position z :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Klonovat',
            ],

            'add' => [

                'label' => 'Přidat k :label',

                'modal' => [

                    'heading' => 'Přidat k :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Přidat',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Vložit',

                'modal' => [

                    'heading' => 'Přidat k :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Přidat',
                        ],

                    ],

                ],

            ],

            'edit' => [

                'label' => 'Upravit',

                'modal' => [

                    'heading' => 'Upravit blok',

                    'actions' => [

                        'save' => [
                            'label' => 'Uložit',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Smazat',
            ],

            'reorder' => [
                'label' => 'Přesunout',
            ],

            'move_down' => [
                'label' => 'Posunout dolů',
            ],

            'move_up' => [
                'label' => 'Posunout nahoru',
            ],

            'collapse' => [
                'label' => 'Skrýt',
            ],

            'expand' => [
                'label' => 'Zobrazit',
            ],

            'collapse_all' => [
                'label' => 'Skrýt vše',
            ],

            'expand_all' => [
                'label' => 'Zobrazit vše',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Žádné bloky neodpovídají vašemu hledání.',

            'search_prompt' => 'Hledat bloky',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Vyberte alespoň jednu možnost.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Odznačit vše',
            ],

            'select_all' => [
                'label' => 'Vybrat vše',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Výběr barvy',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Měsíc',
        ],

        'year_input' => [
            'label' => 'Rok',
        ],

        'hour_input' => [
            'label' => 'Hodina',
        ],

        'minute_input' => [
            'label' => 'Minuta',
        ],

        'second_input' => [
            'label' => 'Sekunda',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Žádné nahrané soubory',

        'actions' => [

            'download' => [
                'label' => 'Stáhnout',
            ],

            'open' => [
                'label' => 'Otevřít v nové záložce',
            ],

        ],

        'editor' => [

            'label' => 'Editor obrázků',

            'actions' => [

                'cancel' => [
                    'label' => 'Zrušit',
                ],

                'drag_crop' => [
                    'label' => 'Táhněte pro oříznutí',
                ],

                'drag_move' => [
                    'label' => 'Táhněte pro přesun',
                ],

                'flip_horizontal' => [
                    'label' => 'Překlopit obrázek horizontálně',
                ],

                'flip_vertical' => [
                    'label' => 'Překlopit obrázek vertikálně',
                ],

                'move_down' => [
                    'label' => 'Posunout obrázek dolů',
                ],

                'move_left' => [
                    'label' => 'Posunout obrázek doleva',
                ],

                'move_right' => [
                    'label' => 'Posunout obrázek doprava',
                ],

                'move_up' => [
                    'label' => 'Posunout obrázek nahoru',
                ],

                'reset' => [
                    'label' => 'Reset',
                ],

                'rotate_left' => [
                    'label' => 'Otočit obrázek doleva',
                ],

                'rotate_right' => [
                    'label' => 'Otočit obrázek doprava',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Nastavit poměr stran na :ratio',
                ],

                'save' => [
                    'label' => 'Uložit',
                ],

                'zoom_100' => [
                    'label' => 'Zvětšit obrázek na 100 %',
                ],

                'zoom_in' => [
                    'label' => 'Přiblížit',
                ],

                'zoom_out' => [
                    'label' => 'Oddálit',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Výška',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Rotace',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Šířka',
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

                'label' => 'Poměr stran',

                'no_fixed' => [
                    'label' => 'Vlastní',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'Editace SVG souborů není doporučena, protože může dojít ke ztrátě kvality při škálování.\n Opravdu chcete pokračovat?',
                    'disabled' => 'Úprava souborů SVG je zakázána, protože může vést ke ztrátě kvality při škálování.',
                ],

            ],

        ],

    ],

    'js_field' => [
        'failed_to_load' => 'Toto pole se nepodařilo načíst. Pro nový pokus obnovte stránku.',
    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Přidat řádek',
            ],

            'delete' => [
                'label' => 'Smazat řádek',
            ],

            'move_down' => [
                'label' => 'Posunout dolů',
            ],

            'move_up' => [
                'label' => 'Posunout nahoru',
            ],

            'reorder' => [
                'label' => 'Přesunout řádek',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Akce',
            ],

            'reorder' => [
                'label' => 'Přesunout',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Klíč',
            ],

            'value' => [
                'label' => 'Hodnota',
            ],

        ],

        'reordering' => [
            'row' => 'Řádek',
            'position' => ':label, pozice :position z :count',
            'moved' => ':label je nyní na pozici :position z :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Nahrané soubory musí být typu: :values.',

        'file_attachments_max_size_message' => 'Nahrané soubory nesmí být větší než :max kB.',

        'tools' => [
            'attach_files' => 'Přidat soubory',
            'blockquote' => 'Bloková citace',
            'bold' => 'Tučně',
            'bullet_list' => 'Seznam s odrážkami',
            'code_block' => 'Blok kódu',
            'heading' => 'Nadpis',
            'italic' => 'Kurzíva',
            'link' => 'Odkaz',
            'ordered_list' => 'Číslovaný seznam',
            'redo' => 'Vpřed',
            'strike' => 'Přeškrtnutí',
            'table' => 'Tabulka',
            'undo' => 'Zpět',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Vybrat',

                'actions' => [

                    'select' => [
                        'label' => 'Vybrat',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Ano',
            'false' => 'Ne',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Položka',
            'position' => ':label, pozice :position z :count',
            'moved' => ':label je nyní na pozici :position z :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Akce',
            ],

            'reorder' => [
                'label' => 'Přesunout',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Přidat k :label',
            ],

            'add_between' => [
                'label' => 'Vložit mezi',
            ],

            'delete' => [
                'label' => 'Smazat',
            ],

            'clone' => [
                'label' => 'Klonovat',
            ],

            'reorder' => [
                'label' => 'Přesunout',
            ],

            'move_down' => [
                'label' => 'Posunout dolů',
            ],

            'move_up' => [
                'label' => 'Posunout nahoru',
            ],

            'collapse' => [
                'label' => 'Skrýt',
            ],

            'expand' => [
                'label' => 'Zobrazit',
            ],

            'collapse_all' => [
                'label' => 'Skrýt vše',
            ],

            'expand_all' => [
                'label' => 'Zobrazit vše',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Nahrát soubor',

                'modal' => [

                    'heading' => 'Nahrát soubor',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Soubor',
                                'existing' => 'Nahradit soubor',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Alternativní text',
                                'existing' => 'Změnit alternativní text',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Zavřít panel',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Vložit',
                        ],

                        'save' => [
                            'label' => 'Uložit',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Mřížka',

                'modal' => [

                    'heading' => 'Mřížka',

                    'form' => [

                        'preset' => [

                            'label' => 'Přednastavení',

                            'placeholder' => 'Žádné',

                            'options' => [
                                'two' => 'Dva',
                                'three' => 'Tři',
                                'four' => 'Čtyři',
                                'five' => 'Pět',
                                'two_start_third' => 'Dva (první zabírá třetinu)',
                                'two_end_third' => 'Dva (druhý zabírá třetinu)',
                                'two_start_fourth' => 'Dva (první zabírá čtvrtinu)',
                                'two_end_fourth' => 'Dva (druhý zabírá čtvrtinu)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Sloupce',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Od breakpointu',

                            'options' => [
                                'default' => 'Vše',
                                'sm' => 'Malý',
                                'md' => 'Střední',
                                'lg' => 'Velký',
                                'xl' => 'Extra velký',
                                '2xl' => 'Dvakrát extra velký',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Dva asymetrické sloupce',
                        ],

                        'start_span' => [
                            'label' => 'Začátek rozsahu',
                        ],

                        'end_span' => [
                            'label' => 'Konec rozsahu',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Upravit',

                'modal' => [

                    'heading' => 'Odkaz',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Otevřít v nové záložce',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Barva textu',

                'modal' => [

                    'heading' => 'Barva textu',

                    'form' => [

                        'color' => [
                            'label' => 'Barva',

                            'options' => [
                                'slate' => 'Břidlicová',
                                'gray' => 'Šedá',
                                'zinc' => 'Zinková',
                                'neutral' => 'Neutrální',
                                'stone' => 'Kamenná',
                                'mauve' => 'Starorůžová',
                                'olive' => 'Olivová',
                                'mist' => 'Mlhová',
                                'taupe' => 'Taupe',
                                'red' => 'Červená',
                                'orange' => 'Oranžová',
                                'amber' => 'Jantarová',
                                'yellow' => 'Žlutá',
                                'lime' => 'Limetková',
                                'green' => 'Zelená',
                                'emerald' => 'Smaragdová',
                                'teal' => 'Modrozelená',
                                'cyan' => 'Azurová',
                                'sky' => 'Nebeská',
                                'blue' => 'Modrá',
                                'indigo' => 'Indigová',
                                'violet' => 'Fialová',
                                'purple' => 'Purpurová',
                                'fuchsia' => 'Fuchsiová',
                                'pink' => 'Růžová',
                                'rose' => 'Růžová',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Vlastní barva',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Smazat blok',
                ],

                'edit' => [
                    'label' => 'Upravit blok',
                ],

            ],

            'no_search_results_message' => 'Žádné bloky neodpovídají vašemu hledání.',

            'search_label' => 'Hledat bloky',

            'search_prompt' => 'Hledat bloky',

        ],

        'file_attachments_accepted_file_types_message' => 'Nahrané soubory musí být typu: :values.',

        'file_attachments_max_size_message' => 'Nahrané soubory nesmí být větší než :max kB.',

        'no_merge_tag_search_results_message' => 'Žádné výsledky pro značky slučování.',

        'mentions' => [
            'no_options_message' => 'Nejsou dostupné žádné možnosti.',
            'no_search_results_message' => 'Žádné výsledky neodpovídají vašemu hledání.',
            'search_prompt' => 'Zadejte hledaný výraz...',
            'searching_message' => 'Hledám...',
        ],

        'toolbar' => [
            'label' => 'Panel nástrojů',
        ],

        'tools' => [
            'align_center' => 'Zarovnat na střed',
            'align_end' => 'Zarovnat vpravo',
            'align_justify' => 'Zarovnat do bloku',
            'align_start' => 'Zarovnat vlevo',
            'attach_files' => 'Přidat soubory',
            'blockquote' => 'Bloková citace',
            'bold' => 'Tučně',
            'bullet_list' => 'Seznam s odrážkami',
            'clear_formatting' => 'Vymazat formátování',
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
            'grid' => 'Mřížka',
            'grid_delete' => 'Smazat mřížku',
            'highlight' => 'Zvýraznit',
            'horizontal_rule' => 'Vodorovná čára',
            'italic' => 'Kurzíva',
            'lead' => 'Úvodní text',
            'link' => 'Odkaz',
            'merge_tags' => 'Sloučit značky',
            'ordered_list' => 'Číslovaný seznam',
            'paragraph' => 'Odstavec',
            'redo' => 'Vpřed',
            'small' => 'Malý text',
            'strike' => 'Přeškrtnutí',
            'subscript' => 'Dolní index',
            'superscript' => 'Horní index',
            'table' => 'Tabulka',
            'table_delete' => 'Smazat tabulku',
            'table_add_column_before' => 'Přidat sloupec před',
            'table_add_column_after' => 'Přidat sloupec za',
            'table_delete_column' => 'Smazat sloupec',
            'table_add_row_before' => 'Přidat řádek nad',
            'table_add_row_after' => 'Přidat řádek pod',
            'table_delete_row' => 'Smazat řádek',
            'table_merge_cells' => 'Sloučit buňky',
            'table_split_cell' => 'Rozdělit buňku',
            'table_toggle_header_row' => 'Přepnout řádek záhlaví',
            'table_toggle_header_cell' => 'Přepnout buňku záhlaví',
            'text_color' => 'Barva textu',
            'underline' => 'Podtržení',
            'undo' => 'Zpět',
        ],

        'uploading_file_message' => 'Nahrávání souboru...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Vymazat výběr',
            ],

            'create_option' => [

                'label' => 'Vytvořit',

                'modal' => [

                    'heading' => 'Vytvořit',

                    'actions' => [

                        'create' => [
                            'label' => 'Vytvořit',
                        ],

                        'create_another' => [
                            'label' => 'Vytvořit a přidat další',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Upravit',

                'modal' => [

                    'heading' => 'Upravit',

                    'actions' => [

                        'save' => [
                            'label' => 'Uložit',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Odebrat :label',
            ],

        ],

        'boolean' => [
            'true' => 'Ano',
            'false' => 'Ne',
        ],

        'error_message' => 'Možnosti se nepodařilo načíst. Zkuste to prosím znovu.',

        'loading_message' => 'Načítání...',

        'max_items_message' => 'Lze vybrat pouze 1 položku.|Lze vybrat pouze :count položky.|Lze vybrat pouze :count položek.',

        'no_options_message' => 'Nejsou dostupné žádné možnosti.',

        'no_search_results_message' => 'Vašemu hledání neodpovídají žádné výsledky.',

        'placeholder' => 'Zvolte některou z možností',

        'required_description' => 'Vyberte možnost.',

        'searching_message' => 'Hledání...',

        'search_label' => 'Hledat',

        'search_prompt' => 'Zadejte hledaný výraz...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Smazat',
            ],

        ],

        'placeholder' => 'Nový štítek',

        'tag_added' => 'Přidáno: :tag',

        'tag_removed' => 'Odstraněno: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Kopírovat',
                'message' => 'Zkopírováno',
            ],

            'hide_password' => [
                'label' => 'Skrýt heslo',
            ],

            'show_password' => [
                'label' => 'Zobrazit heslo',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Vyberte alespoň jednu možnost.',

        'boolean' => [
            'true' => 'Ano',
            'false' => 'Ne',
        ],

    ],

];
