<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Block',
            'position' => ':label, Position :position von :count',
            'moved' => ':label an Position :position von :count verschoben',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Kopieren',
            ],

            'add' => [

                'label' => 'Zu :label hinzufügen',

                'modal' => [

                    'heading' => 'Hinzufügen zu :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Hinzufügen',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Dazwischen einfügen',

                'modal' => [

                    'heading' => 'Hinzufügen zu :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Hinzufügen',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Löschen',
            ],

            'edit' => [

                'label' => 'Bearbeiten',

                'modal' => [

                    'heading' => 'Block bearbeiten',

                    'actions' => [

                        'save' => [
                            'label' => 'Änderungen speichern',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Verschieben',
            ],

            'move_down' => [
                'label' => 'Nach unten verschieben',
            ],

            'move_up' => [
                'label' => 'Nach oben verschieben',
            ],

            'collapse' => [
                'label' => 'Einklappen',
            ],

            'expand' => [
                'label' => 'Ausklappen',
            ],

            'collapse_all' => [
                'label' => 'Alle einklappen',
            ],

            'expand_all' => [
                'label' => 'Alle ausklappen',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Keine Blöcke entsprechen Ihrer Suche.',

            'search_prompt' => 'Blöcke durchsuchen',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Wählen Sie mindestens eine Option aus.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Alle abwählen',
            ],

            'select_all' => [
                'label' => 'Alle auswählen',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Farbauswahl',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Monat',
        ],

        'year_input' => [
            'label' => 'Jahr',
        ],

        'hour_input' => [
            'label' => 'Stunde',
        ],

        'minute_input' => [
            'label' => 'Minute',
        ],

        'second_input' => [
            'label' => 'Sekunde',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Keine Dateien hochgeladen',

        'actions' => [

            'download' => [
                'label' => 'Herunterladen',
            ],

            'open' => [
                'label' => 'In neuem Tab öffnen',
            ],

        ],

        'editor' => [

            'label' => 'Bildeditor',

            'actions' => [

                'cancel' => [
                    'label' => 'Abbrechen',
                ],

                'drag_crop' => [
                    'label' => 'Drag Modus "zuschneiden"',
                ],

                'drag_move' => [
                    'label' => 'Drag Modus "verschieben"',
                ],

                'flip_horizontal' => [
                    'label' => 'Bild horizontal spiegeln',
                ],

                'flip_vertical' => [
                    'label' => 'Bild vertikal spiegeln',
                ],

                'move_down' => [
                    'label' => 'Bild nach unten',
                ],

                'move_left' => [
                    'label' => 'Bild nach links',
                ],

                'move_right' => [
                    'label' => 'Bild nach rechts',
                ],

                'move_up' => [
                    'label' => 'Bild nach oben',
                ],

                'reset' => [
                    'label' => 'Zurücksetzen',
                ],

                'rotate_left' => [
                    'label' => 'Bild nach links drehen',
                ],

                'rotate_right' => [
                    'label' => 'Bild nach rechts drehen',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Seitenverhältnis auf :ratio setzen',
                ],

                'save' => [
                    'label' => 'Speichern',
                ],

                'zoom_100' => [
                    'label' => 'Bild Zoom 100%',
                ],

                'zoom_in' => [
                    'label' => 'Hereinzoomen',
                ],

                'zoom_out' => [
                    'label' => 'Herauszoomen',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Höhe',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Drehung',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Breite',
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

                'label' => 'Seitenverhältnisse',

                'no_fixed' => [
                    'label' => 'Frei',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'Das Bearbeiten von SVG Dateien ist nicht empfohlen, da es Qualitätsverluste beim Verändern der Größe geben kann.\n Wirklich fortfahren?',
                    'disabled' => 'Das Bearbeiten von SVG Dateien ist deaktiviert, da es Qualitätsverluste beim Verändern der Größe geben kann.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Zeile hinzufügen',
            ],

            'delete' => [
                'label' => 'Zeile löschen',
            ],

            'move_down' => [
                'label' => 'Nach unten verschieben',
            ],

            'move_up' => [
                'label' => 'Nach oben verschieben',
            ],

            'reorder' => [
                'label' => 'Zeile neu ordnen',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Aktionen',
            ],

            'reorder' => [
                'label' => 'Verschieben',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Schlüssel',
            ],

            'value' => [
                'label' => 'Wert',
            ],

        ],

        'reordering' => [
            'row' => 'Zeile',
            'position' => ':label, Position :position von :count',
            'moved' => ':label an Position :position von :count verschoben',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Hochgeladene Dateien müssen vom Typ :values sein.',

        'file_attachments_max_size_message' => 'Hochgeladene Dateien dürfen nicht größer als :max Kilobytes sein.',

        'tools' => [
            'attach_files' => 'Dateien beifügen',
            'blockquote' => 'Zitat',
            'bold' => 'Fett',
            'bullet_list' => 'Aufzählungsliste',
            'code_block' => 'Code Block',
            'heading' => 'Überschrift',
            'italic' => 'Kursiv',
            'link' => 'Link',
            'ordered_list' => 'Nummerierte Liste',
            'redo' => 'Wiederherstellen',
            'strike' => 'Durchgestrichen',
            'table' => 'Tabelle',
            'undo' => 'Rückgängig',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Auswählen',

                'actions' => [

                    'select' => [
                        'label' => 'Auswählen',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Ja',
            'false' => 'Nein',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Eintrag',
            'position' => ':label, Position :position von :count',
            'moved' => ':label an Position :position von :count verschoben',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Aktionen',
            ],

            'reorder' => [
                'label' => 'Verschieben',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Zu :label hinzufügen',
            ],

            'add_between' => [
                'label' => 'Dazwischen einfügen',
            ],

            'delete' => [
                'label' => 'Löschen',
            ],

            'clone' => [
                'label' => 'Duplizieren',
            ],

            'reorder' => [
                'label' => 'Verschieben',
            ],

            'move_down' => [
                'label' => 'Runter verschieben',
            ],

            'move_up' => [
                'label' => 'Hoch verschieben',
            ],

            'collapse' => [
                'label' => 'Einklappen',
            ],

            'expand' => [
                'label' => 'Ausklappen',
            ],

            'collapse_all' => [
                'label' => 'Alle einklappen',
            ],

            'expand_all' => [
                'label' => 'Alle ausklappen',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Datei hochladen',

                'modal' => [

                    'heading' => 'Datei hochladen',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Datei',
                                'existing' => 'Datei ersetzen',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Alt-Text',
                                'existing' => 'Alt-Text ändern',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Panel schließen',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Einfügen',
                        ],

                        'save' => [
                            'label' => 'Speichern',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Raster',

                'modal' => [

                    'heading' => 'Raster',

                    'form' => [

                        'preset' => [

                            'label' => 'Voreinstellung',

                            'placeholder' => 'Keine',

                            'options' => [
                                'two' => 'Zwei',
                                'three' => 'Drei',
                                'four' => 'Vier',
                                'five' => 'Fünf',
                                'two_start_third' => 'Zwei (Anfang Drittel)',
                                'two_end_third' => 'Zwei (Ende Drittel)',
                                'two_start_fourth' => 'Zwei (Anfang Viertel)',
                                'two_end_fourth' => 'Zwei (Ende Viertel)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Spalten',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Ab Breakpoint',

                            'options' => [
                                'default' => 'Alle',
                                'sm' => 'Klein (sm)',
                                'md' => 'Mittel (md)',
                                'lg' => 'Groß (lg)',
                                'xl' => 'Extra groß (xl)',
                                '2xl' => 'Zweifach extra groß (2xl)',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Zwei asymmetrische Spalten',
                        ],

                        'start_span' => [
                            'label' => 'Spannweite am Anfang',
                        ],

                        'end_span' => [
                            'label' => 'Spannweite am Ende',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Bearbeiten',

                'modal' => [

                    'heading' => 'Link',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'In neuem Tab öffnen',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Textfarbe',

                'modal' => [

                    'heading' => 'Textfarbe',

                    'form' => [

                        'color' => [
                            'label' => 'Farbe',

                            'options' => [
                                'slate' => 'Schiefer',
                                'gray' => 'Grau',
                                'zinc' => 'Zink',
                                'neutral' => 'Neutral',
                                'stone' => 'Stein',
                                'mauve' => 'Mauve',
                                'olive' => 'Olive',
                                'mist' => 'Nebel',
                                'taupe' => 'Taupe',
                                'red' => 'Rot',
                                'orange' => 'Orange',
                                'amber' => 'Bernstein',
                                'yellow' => 'Gelb',
                                'lime' => 'Limette',
                                'green' => 'Grün',
                                'emerald' => 'Smaragd',
                                'teal' => 'Blaugrün',
                                'cyan' => 'Cyan',
                                'sky' => 'Himmel',
                                'blue' => 'Blau',
                                'indigo' => 'Indigo',
                                'violet' => 'Violett',
                                'purple' => 'Lila',
                                'fuchsia' => 'Fuchsia',
                                'pink' => 'Pink',
                                'rose' => 'Rose',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Benutzerdefinierte Farbe',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Block löschen',
                ],

                'edit' => [
                    'label' => 'Block bearbeiten',
                ],

            ],

            'no_search_results_message' => 'Keine Blöcke entsprechen Ihrer Suche.',

            'search_label' => 'Blöcke durchsuchen',

            'search_prompt' => 'Blöcke durchsuchen',

        ],

        'file_attachments_accepted_file_types_message' => 'Hochgeladene Dateien müssen vom Typ :values sein.',

        'file_attachments_max_size_message' => 'Hochgeladene Dateien dürfen nicht größer als :max Kilobytes sein.',

        'no_merge_tag_search_results_message' => 'Keine Ergebnisse für Merge-Tags.',

        'mentions' => [
            'no_options_message' => 'Keine Optionen verfügbar.',
            'no_search_results_message' => 'Keine Ergebnisse gefunden.',
            'search_prompt' => 'Beginnen Sie mit der Eingabe, um zu suchen...',
            'searching_message' => 'Sucht...',
        ],

        'toolbar' => [
            'label' => 'Editor-Werkzeugleiste',
        ],

        'tools' => [
            'align_center' => 'Zentriert ausrichten',
            'align_end' => 'Rechts ausrichten',
            'align_justify' => 'Blocksatz',
            'align_start' => 'Links ausrichten',
            'attach_files' => 'Dateien anhängen',
            'blockquote' => 'Zitat',
            'bold' => 'Fett',
            'bullet_list' => 'Aufzählungsliste',
            'clear_formatting' => 'Formatierung löschen',
            'code' => 'Code',
            'code_block' => 'Code Block',
            'custom_blocks' => 'Blöcke',
            'details' => 'Details',
            'h1' => 'Titel',
            'h2' => 'Überschrift',
            'h3' => 'Unterüberschrift',
            'h4' => 'Überschrift 4',
            'h5' => 'Überschrift 5',
            'h6' => 'Überschrift 6',
            'grid' => 'Raster',
            'grid_delete' => 'Raster löschen',
            'highlight' => 'Hervorheben',
            'horizontal_rule' => 'Horizontale Linie',
            'italic' => 'Kursiv',
            'lead' => 'Einleitungstext',
            'link' => 'Link',
            'merge_tags' => 'Merge-Tags',
            'ordered_list' => 'Nummerierte Aufzählung',
            'paragraph' => 'Absatz',
            'redo' => 'Wiederherstellen',
            'small' => 'Kleiner Text',
            'strike' => 'Durchgestrichen',
            'subscript' => 'Tiefgestellt',
            'superscript' => 'Hochgestellt',
            'table' => 'Tabelle',
            'table_delete' => 'Tabelle löschen',
            'table_add_column_before' => 'Spalte davor einfügen',
            'table_add_column_after' => 'Spalte danach einfügen',
            'table_delete_column' => 'Spalte löschen',
            'table_add_row_before' => 'Zeile davor einfügen',
            'table_add_row_after' => 'Zeile danach einfügen',
            'table_delete_row' => 'Zeile löschen',
            'table_merge_cells' => 'Zellen verbinden',
            'table_split_cell' => 'Zelle teilen',
            'table_toggle_header_row' => 'Kopfzeile umschalten',
            'table_toggle_header_cell' => 'Kopfzelle umschalten',
            'text_color' => 'Textfarbe',
            'underline' => 'Unterstreichen',
            'undo' => 'Rückgängig',
        ],

        'uploading_file_message' => 'Datei wird hochgeladen...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Auswahl löschen',
            ],

            'create_option' => [

                'label' => 'Erstellen',

                'modal' => [

                    'heading' => 'Erstellen',

                    'actions' => [

                        'create' => [
                            'label' => 'Erstellen',
                        ],

                        'create_another' => [
                            'label' => 'Erstellen & weiteres erstellen',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Bearbeiten',

                'modal' => [

                    'heading' => 'Bearbeiten',

                    'actions' => [

                        'save' => [
                            'label' => 'Speichern',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => ':label entfernen',
            ],

        ],

        'boolean' => [
            'true' => 'Ja',
            'false' => 'Nein',
        ],

        'error_message' => 'Die Optionen konnten nicht geladen werden. Bitte versuchen Sie es erneut.',

        'loading_message' => 'Lädt...',

        'max_items_message' => 'Es können nur :count ausgewählt werden.',

        'no_options_message' => 'Keine Optionen verfügbar.',

        'no_search_results_message' => 'Die Suche ergab keine Treffer.',

        'placeholder' => 'Wählen Sie eine Option',

        'required_description' => 'Wählen Sie eine Option aus.',

        'searching_message' => 'Sucht...',

        'search_label' => 'Suchen',

        'search_prompt' => 'Beginnen Sie mit der Eingabe, um zu suchen...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Löschen',
            ],

        ],

        'placeholder' => 'Neue Kennzeichnung',

        'tag_added' => 'Hinzugefügt: :tag',

        'tag_removed' => 'Entfernt: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Kopieren',
                'message' => 'Kopiert',
            ],

            'hide_password' => [
                'label' => 'Passwort verbergen',
            ],

            'show_password' => [
                'label' => 'Passwort anzeigen',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Wählen Sie mindestens eine Option aus.',

        'boolean' => [
            'true' => 'Ja',
            'false' => 'Nein',
        ],

    ],

];
