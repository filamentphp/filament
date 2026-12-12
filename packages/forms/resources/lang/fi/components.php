<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Lohko',
            'position' => ':label, sijainti :position / :count',
            'moved' => ':label siirretty kohtaan :position / :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Kloonaa',
            ],

            'add' => [

                'label' => 'Lisää :label',

                'modal' => [

                    'heading' => 'Lisää :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Lisää',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Lisää lohkon väliin',

                'modal' => [

                    'heading' => 'Lisää :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Lisää',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Poista',
            ],

            'edit' => [

                'label' => 'Muokkaa',

                'modal' => [

                    'heading' => 'Muokkaa lohkoa',

                    'actions' => [

                        'save' => [
                            'label' => 'Tallenna muutokset',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Siirrä',
            ],

            'move_down' => [
                'label' => 'Siirrä alas',
            ],

            'move_up' => [
                'label' => 'Siirrä ylös',
            ],

            'collapse' => [
                'label' => 'Sulje',
            ],

            'expand' => [
                'label' => 'Avaa',
            ],

            'collapse_all' => [
                'label' => 'Sulje kaikki',
            ],

            'expand_all' => [
                'label' => 'Avaa kaikki',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Haun perusteella ei löytynyt lohkoja.',

            'search_prompt' => 'Hae lohkoja',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Valitse vähintään yksi vaihtoehto.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Poista valinnat',
            ],

            'select_all' => [
                'label' => 'Valitse kaikki',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Värinpoimija',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Kuukausi',
        ],

        'year_input' => [
            'label' => 'Vuosi',
        ],

        'hour_input' => [
            'label' => 'Tunti',
        ],

        'minute_input' => [
            'label' => 'Minuutti',
        ],

        'second_input' => [
            'label' => 'Sekuntti',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Ei ladattuja tiedostoja',

        'actions' => [

            'download' => [
                'label' => 'Lataa',
            ],

            'open' => [
                'label' => 'Avaa uudessa välilehdessä',
            ],

        ],

        'editor' => [

            'label' => 'Kuvan muokkaus',

            'actions' => [

                'cancel' => [
                    'label' => 'Peruuta',
                ],

                'drag_crop' => [
                    'label' => 'Siirtotila "rajaus"',
                ],

                'drag_move' => [
                    'label' => 'Siirtotila "siirrä"',
                ],

                'flip_horizontal' => [
                    'label' => 'Käännä kuva vaakasuunnassa',
                ],

                'flip_vertical' => [
                    'label' => 'Käännä kuva pystysuunnassa',
                ],

                'move_down' => [
                    'label' => 'Siirrä kuvaa alas',
                ],

                'move_left' => [
                    'label' => 'Siirrä kuvaa vasemmalle ',
                ],

                'move_right' => [
                    'label' => 'Siirrä kuvaa oikealle',
                ],

                'move_up' => [
                    'label' => 'Siirrä kuvaa ylös',
                ],

                'reset' => [
                    'label' => 'Palauta',
                ],

                'rotate_left' => [
                    'label' => 'Käännä kuvaa vasemmalle',
                ],

                'rotate_right' => [
                    'label' => 'Käännä kuvaa oikealle',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Aseta kuvasuhteeksi :ratio',
                ],

                'save' => [
                    'label' => 'Tallenna',
                ],

                'zoom_100' => [
                    'label' => 'Oikea koko',
                ],

                'zoom_in' => [
                    'label' => 'Lähennä',
                ],

                'zoom_out' => [
                    'label' => 'Loitonna',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Korkeus',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Kierre',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Leveys',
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

                'label' => 'Kuvasuhde',

                'no_fixed' => [
                    'label' => 'Vapaa',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'SVG-tiedostojen muokkausta ei suositella, koska laatu voi heikentyä kokoa muuttaessa.\n Oletko varma että haluat jatkaa?',
                    'disabled' => 'SVG-tiedostojen muokkaus on poissa käytöstä koska se voi johtaa laadun heikkenemiseen.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Lisää rivi',
            ],

            'delete' => [
                'label' => 'Poista rivi',
            ],

            'move_down' => [
                'label' => 'Siirrä alas',
            ],

            'move_up' => [
                'label' => 'Siirrä ylös',
            ],

            'reorder' => [
                'label' => 'Järjestele rivi',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Toiminnot',
            ],

            'reorder' => [
                'label' => 'Uudelleenjärjestä',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Avain',
            ],

            'value' => [
                'label' => 'Arvo',
            ],

        ],

        'reordering' => [
            'row' => 'Rivi',
            'position' => ':label, sijainti :position / :count',
            'moved' => ':label siirretty kohtaan :position / :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Lähetetyn tiedoston pitää olla tyyppiä:: :values.',

        'file_attachments_max_size_message' => 'Lähetetyt tiedostot eivät voi olla isompia kuin :max kilotavua.',

        'tools' => [
            'attach_files' => 'Liitä tiedostoja',
            'blockquote' => 'Lainaus',
            'bold' => 'Lihavointi',
            'bullet_list' => 'Lista',
            'code_block' => 'Koodialue',
            'heading' => 'Otsikko',
            'italic' => 'Kursivoitu',
            'link' => 'Linkki',
            'ordered_list' => 'Luettelo',
            'redo' => 'Toista',
            'strike' => 'Yliviivaus',
            'table' => 'Taulukko',
            'undo' => 'Peruuta',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Valitse',

                'actions' => [

                    'select' => [
                        'label' => 'Valitse',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Kyllä',
            'false' => 'Ei',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Kohde',
            'position' => ':label, sijainti :position / :count',
            'moved' => ':label siirretty kohtaan :position / :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Toiminnot',
            ],

            'reorder' => [
                'label' => 'Uudelleenjärjestä',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Lisää :label',
            ],

            'add_between' => [
                'label' => 'Lisää väliin',
            ],

            'delete' => [
                'label' => 'Poista',
            ],

            'clone' => [
                'label' => 'Kloonaa',
            ],

            'reorder' => [
                'label' => 'Siirrä',
            ],

            'move_down' => [
                'label' => 'Siirrä alas',
            ],

            'move_up' => [
                'label' => 'Siirrä ylös',
            ],

            'collapse' => [
                'label' => 'Sulje',
            ],

            'expand' => [
                'label' => 'Avaa',
            ],

            'collapse_all' => [
                'label' => 'Sulje kaikki',
            ],

            'expand_all' => [
                'label' => 'Avaa kaikki',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Lisää tiedosto',

                'modal' => [

                    'heading' => 'Siirrä tiedosto',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Tiedosto',
                                'existing' => 'Korvaa tiedosto',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Vaihtoehtoinen teksti',
                                'existing' => 'Korvaa vaihtoehtoinen teksti',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Sulje paneeli',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Sijoita',
                        ],

                        'save' => [
                            'label' => 'Tallenna',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Ruudukko',

                'modal' => [

                    'heading' => 'Ruudukko',

                    'form' => [

                        'preset' => [

                            'label' => 'Pohja',

                            'placeholder' => 'Ei mitään',

                            'options' => [
                                'two' => 'Kaksi',
                                'three' => 'Kolme',
                                'four' => 'Neljä',
                                'five' => 'Viisi',
                                'two_start_third' => 'Kaksi (33/66)',
                                'two_end_third' => 'Kaksi (66/33)',
                                'two_start_fourth' => 'Kaksi (25/75)',
                                'two_end_fourth' => 'Kaksi (75/25)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Sarakkeet',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Kokoluokasta',

                            'options' => [
                                'default' => 'Kaikki',
                                'sm' => 'Pieni',
                                'md' => 'Keskikoko',
                                'lg' => 'Iso',
                                'xl' => 'Isompi',
                                '2xl' => 'Isoin',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Kaksi epäsymmetristä saraketta',
                        ],

                        'start_span' => [
                            'label' => 'Alun leveys',
                        ],

                        'end_span' => [
                            'label' => 'Lopun leveys',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Muokkaa',

                'modal' => [

                    'heading' => 'Linkki',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Avaa uudessa välilehdessä',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Tekstin väri',

                'modal' => [

                    'heading' => 'Tekstin väri',

                    'form' => [

                        'color' => [
                            'label' => 'Väri',

                            'options' => [
                                'slate' => 'Liuskekivi',
                                'gray' => 'Harmaa',
                                'zinc' => 'Sinkki',
                                'neutral' => 'Neutraali',
                                'stone' => 'Kivi',
                                'mauve' => 'Malva',
                                'olive' => 'Oliivi',
                                'mist' => 'Sumu',
                                'taupe' => 'Ruskeanharmaa',
                                'red' => 'Punainen',
                                'orange' => 'Oranssi',
                                'amber' => 'Meripihka',
                                'yellow' => 'Keltainen',
                                'lime' => 'Lime',
                                'green' => 'Vihreä',
                                'emerald' => 'Smaragdi',
                                'teal' => 'Sinivihreä',
                                'cyan' => 'Syaani',
                                'sky' => 'Taivas',
                                'blue' => 'Sininen',
                                'indigo' => 'Indigo',
                                'violet' => 'Violetti',
                                'purple' => 'Purppura',
                                'fuchsia' => 'Fuksia',
                                'pink' => 'Pinkki',
                                'rose' => 'Ruusu',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Omavalintainen väri',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Poista lohko',
                ],

                'edit' => [
                    'label' => 'Muokkaa lohkoa',
                ],

            ],

            'no_search_results_message' => 'Haun perusteella ei löytynyt lohkoja.',

            'search_label' => 'Hae lohkoja',

            'search_prompt' => 'Hae lohkoja',

        ],

        'file_attachments_accepted_file_types_message' => 'Lähetetyn tiedoston pitää olla tyyppiä:: :values.',

        'file_attachments_max_size_message' => 'Lähetetyt tiedostot eivät voi olla isompia kuin :max kilotavua.',

        'no_merge_tag_search_results_message' => 'Tunnisteita ei löytynyt.',

        'mentions' => [
            'no_options_message' => 'Ei vaihtoehtoja saatavilla.',
            'no_search_results_message' => 'Ei hakuasi vastaavia vaihtoehtoja.',
            'search_prompt' => 'Aloita kirjoittaminen hakeaksesi...',
            'searching_message' => 'Haetaan...',
        ],

        'toolbar' => [
            'label' => 'Muokkauspalkki',
        ],

        'tools' => [
            'align_center' => 'Keskitä',
            'align_end' => 'Tasaa oikealle',
            'align_justify' => 'Tasaa keskelle',
            'align_start' => 'Tasaa vasemmalle',
            'attach_files' => 'Liitä tiedostoja',
            'blockquote' => 'Lainaus',
            'bold' => 'Lihavointi',
            'bullet_list' => 'Lista',
            'clear_formatting' => 'Tyhjennä muotoilu',
            'code' => 'Koodi',
            'code_block' => 'Koodialue',
            'custom_blocks' => 'Lohkot',
            'details' => 'Lisätiedot',
            'h1' => 'Otsikko',
            'h2' => 'Otsikko 2',
            'h3' => 'Otsikko 3',
            'h4' => 'Otsikko 4',
            'h5' => 'Otsikko 5',
            'h6' => 'Otsikko 6',
            'grid' => 'Ruudukko',
            'grid_delete' => 'Poista ruudukko',
            'highlight' => 'Korostus',
            'horizontal_rule' => 'Erotin',
            'italic' => 'Kursivoitu',
            'lead' => 'Johdatus',
            'link' => 'Linkki',
            'merge_tags' => 'Yhdistä tunniste',
            'ordered_list' => 'Luettelo',
            'paragraph' => 'Kappale',
            'redo' => 'Toista',
            'small' => 'Pieni teksti',
            'strike' => 'Yliviivaus',
            'subscript' => 'Alaindeksi',
            'superscript' => 'Yläindeksi',
            'table' => 'Taulukko',
            'table_delete' => 'Poista taulukko',
            'table_add_column_before' => 'Lisää sarake ennen',
            'table_add_column_after' => 'Lisää sarake jälkeen',
            'table_delete_column' => 'Poista sarake',
            'table_add_row_before' => 'Lisää rivi ennen',
            'table_add_row_after' => 'Lisää rivi jälkeen',
            'table_delete_row' => 'Poista rivi',
            'table_merge_cells' => 'Yhdistä solut',
            'table_split_cell' => 'Pilko solu',
            'table_toggle_header_row' => 'Vaihda otsikkorivi',
            'table_toggle_header_cell' => 'Vaihda otsikkosolu',
            'text_color' => 'Tekstin väri',
            'underline' => 'Alleviivaus',
            'undo' => 'Peruuta',
        ],

        'uploading_file_message' => 'Lähetetään tiedostoa...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Tyhjennä valinta',
            ],

            'create_option' => [

                'label' => 'Uusi',

                'modal' => [

                    'heading' => 'Uusi',

                    'actions' => [

                        'create' => [
                            'label' => 'Uusi',
                        ],

                        'create_another' => [
                            'label' => 'Luo & luo toinen',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Muokkaa',

                'modal' => [

                    'heading' => 'Muokkaa',

                    'actions' => [

                        'save' => [
                            'label' => 'Tallenna',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Poista :label',
            ],

        ],

        'boolean' => [
            'true' => 'Kyllä',
            'false' => 'Ei',
        ],

        'error_message' => 'Valintoja ei voitu ladata. Yritä uudelleen.',

        'loading_message' => 'Ladataan...',

        'max_items_message' => 'Voit valita enintään :count.',

        'no_options_message' => 'Ei vaihtoehtoja saatavilla.',

        'no_search_results_message' => 'Haku ei löytänyt tuloksia.',

        'placeholder' => 'Valitse vaihtoehto',

        'required_description' => 'Valitse vaihtoehto.',

        'searching_message' => 'Haetaan...',

        'search_label' => 'Haku',

        'search_prompt' => 'Kirjoita hakeaksesi...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Poista',
            ],

        ],

        'placeholder' => 'Uusi tunniste',

        'tag_added' => 'Lisätty: :tag',

        'tag_removed' => 'Poistettu: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Kopioi',
                'message' => 'Kopioitu',
            ],

            'hide_password' => [
                'label' => 'Piilota salasana',
            ],

            'show_password' => [
                'label' => 'Näytä salasana',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Valitse vähintään yksi vaihtoehto.',

        'boolean' => [
            'true' => 'Kyllä',
            'false' => 'Ei',
        ],

    ],

];
