<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Bloc',
            'position' => ':label, position :position sur :count',
            'moved' => ':label déplacé en position :position sur :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Cloner',
            ],

            'add' => [

                'label' => 'Ajouter à :label',

                'modal' => [

                    'heading' => 'Ajouter à :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Ajouter',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Insérer entre les blocs',

                'modal' => [

                    'heading' => 'Ajouter à :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Ajouter',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Supprimer',
            ],

            'edit' => [

                'label' => 'Modifier',

                'modal' => [

                    'heading' => 'Modifier le bloc',

                    'actions' => [

                        'save' => [
                            'label' => 'Sauvegarder les modifications',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Déplacer',
            ],

            'move_down' => [
                'label' => 'Déplacer vers le bas',
            ],

            'move_up' => [
                'label' => 'Déplacer vers le haut',
            ],

            'collapse' => [
                'label' => 'Plier',
            ],

            'expand' => [
                'label' => 'Déplier',
            ],

            'collapse_all' => [
                'label' => 'Tout plier',
            ],

            'expand_all' => [
                'label' => 'Tout déplier',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Aucun bloc ne correspond à votre recherche.',

            'search_prompt' => 'Rechercher des blocs',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Sélectionnez au moins une option.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Désélectionner tout',
            ],

            'select_all' => [
                'label' => 'Sélectionner tout',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Sélecteur de couleur',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Mois',
        ],

        'year_input' => [
            'label' => 'Année',
        ],

        'hour_input' => [
            'label' => 'Heure',
        ],

        'minute_input' => [
            'label' => 'Minute',
        ],

        'second_input' => [
            'label' => 'Seconde',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Aucun fichier téléversé',

        'actions' => [

            'download' => [
                'label' => 'Télécharger',
            ],

            'open' => [
                'label' => 'Ouvrir dans un nouvel onglet',
            ],

        ],

        'editor' => [

            'label' => "Éditeur d'image",

            'actions' => [

                'cancel' => [
                    'label' => 'Annuler',
                ],

                'drag_crop' => [
                    'label' => 'Mode glisser "recadrer"',
                ],

                'drag_move' => [
                    'label' => 'Mode glisser "déplacer"',
                ],

                'flip_horizontal' => [
                    'label' => "Retourner l'image horizontalement",
                ],

                'flip_vertical' => [
                    'label' => "Retourner l'image verticalement",
                ],

                'move_down' => [
                    'label' => "Déplacer l'image vers le bas",
                ],

                'move_left' => [
                    'label' => "Déplacer l'image vers la gauche",
                ],

                'move_right' => [
                    'label' => "Déplacer l'image vers la droite",
                ],

                'move_up' => [
                    'label' => "Déplacer l'image vers le haut",
                ],

                'reset' => [
                    'label' => 'Réinitialiser',
                ],

                'rotate_left' => [
                    'label' => "Faire pivoter l'image vers la gauche",
                ],

                'rotate_right' => [
                    'label' => "Faire pivoter l'image vers la droite",
                ],

                'set_aspect_ratio' => [
                    'label' => 'Régler les proportions sur :ratio',
                ],

                'save' => [
                    'label' => 'Sauvegarder',
                ],

                'zoom_100' => [
                    'label' => "Agrandir l'image à 100%",
                ],

                'zoom_in' => [
                    'label' => 'Zoomer',
                ],

                'zoom_out' => [
                    'label' => 'Dézoomer',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Hauteur',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Rotation',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Largeur',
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

                'label' => 'Proportions',

                'no_fixed' => [
                    'label' => 'Libre',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => "La modification des fichiers SVG n'est pas recommandée car elle peut entraîner une perte de qualité lors de la mise à l'échelle.\n Êtes-vous sûr de vouloir continuer ?",
                    'disabled' => "La modification des fichiers SVG est désactivée car elle peut entraîner une perte de qualité lors de la mise à l'échelle.",
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Ajouter une ligne',
            ],

            'delete' => [
                'label' => 'Supprimer une ligne',
            ],

            'move_down' => [
                'label' => 'Déplacer vers le bas',
            ],

            'move_up' => [
                'label' => 'Déplacer vers le haut',
            ],

            'reorder' => [
                'label' => 'Réorganiser une ligne',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Actions',
            ],

            'reorder' => [
                'label' => 'Réorganiser',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Clé',
            ],

            'value' => [
                'label' => 'Valeur',
            ],

        ],

        'reordering' => [
            'row' => 'Ligne',
            'position' => ':label, position :position sur :count',
            'moved' => ':label déplacé en position :position sur :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Les fichiers joints doivent être de type : :values.',

        'file_attachments_max_size_message' => 'Les fichiers joints ne doivent pas dépasser :max kilobytes.',

        'tools' => [
            'attach_files' => 'Joindre des fichiers',
            'blockquote' => 'Citation',
            'bold' => 'Gras',
            'bullet_list' => 'Liste à puces',
            'code_block' => 'Bloc de code',
            'heading' => 'Titre',
            'italic' => 'Italique',
            'link' => 'Lien',
            'ordered_list' => 'Liste numérotée',
            'redo' => 'Refaire',
            'strike' => 'Barré',
            'table' => 'Table',
            'undo' => 'Annuler',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Sélectionner',

                'actions' => [

                    'select' => [
                        'label' => 'Sélectionner',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Oui',
            'false' => 'Non',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Élément',
            'position' => ':label, position :position sur :count',
            'moved' => ':label déplacé en position :position sur :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Actions',
            ],

            'reorder' => [
                'label' => 'Réorganiser',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Ajouter à :label',
            ],

            'add_between' => [
                'label' => 'Insérer entre',
            ],

            'delete' => [
                'label' => 'Supprimer',
            ],

            'clone' => [
                'label' => 'Cloner',
            ],

            'reorder' => [
                'label' => 'Déplacer',
            ],

            'move_down' => [
                'label' => 'Déplacer vers le bas',
            ],

            'move_up' => [
                'label' => 'Déplacer vers le haut',
            ],

            'collapse' => [
                'label' => 'Plier',
            ],

            'expand' => [
                'label' => 'Déplier',
            ],

            'collapse_all' => [
                'label' => 'Tout plier',
            ],

            'expand_all' => [
                'label' => 'Tout déplier',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Téléverser un fichier',

                'modal' => [

                    'heading' => 'Téléverser un fichier',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Fichier',
                                'existing' => 'Remplacer le fichier',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Texte alternatif',
                                'existing' => 'Modifier le texte alternatif',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Fermer le panneau',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Insérer',
                        ],

                        'save' => [
                            'label' => 'Sauvegarder',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Grille',

                'modal' => [

                    'heading' => 'Grille',

                    'form' => [

                        'preset' => [

                            'label' => 'Préréglage',

                            'placeholder' => 'Aucun',

                            'options' => [
                                'two' => 'Deux',
                                'three' => 'Trois',
                                'four' => 'Quatre',
                                'five' => 'Cinq',
                                'two_start_third' => 'Deux (un tiers au début)',
                                'two_end_third' => 'Deux (un tiers à la fin)',
                                'two_start_fourth' => 'Deux (un quart au début)',
                                'two_end_fourth' => 'Deux (un quart à la fin)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Colonnes',
                        ],

                        'from_breakpoint' => [

                            'label' => 'À partir du point de rupture',

                            'options' => [
                                'default' => 'Tous',
                                'sm' => 'Petit',
                                'md' => 'Moyen',
                                'lg' => 'Grand',
                                'xl' => 'Très grand',
                                '2xl' => 'Très très grand',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Deux colonnes asymétriques',
                        ],

                        'start_span' => [
                            'label' => 'Largeur de la colonne de début',
                        ],

                        'end_span' => [
                            'label' => 'Largeur de la colonne de fin',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Modifier',

                'modal' => [

                    'heading' => 'Lien',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Ouvrir dans un nouvel onglet',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Couleur du texte',

                'modal' => [

                    'heading' => 'Couleur du texte',

                    'form' => [

                        'color' => [
                            'label' => 'Couleur',

                            'options' => [
                                'slate' => 'Ardoise',
                                'gray' => 'Gris',
                                'zinc' => 'Zinc',
                                'neutral' => 'Neutre',
                                'stone' => 'Pierre',
                                'mauve' => 'Mauve',
                                'olive' => 'Olive',
                                'mist' => 'Brume',
                                'taupe' => 'Taupe',
                                'red' => 'Rouge',
                                'orange' => 'Orange',
                                'amber' => 'Ambre',
                                'yellow' => 'Jaune',
                                'lime' => 'Citron vert',
                                'green' => 'Vert',
                                'emerald' => 'Émeraude',
                                'teal' => 'Sarcelle',
                                'cyan' => 'Cyan',
                                'sky' => 'Ciel',
                                'blue' => 'Bleu',
                                'indigo' => 'Indigo',
                                'violet' => 'Violet',
                                'purple' => 'Pourpre',
                                'fuchsia' => 'Fuchsia',
                                'pink' => 'Rose',
                                'rose' => 'Rosé',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Couleur personnalisée',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Supprimer le bloc',
                ],

                'edit' => [
                    'label' => 'Modifier le bloc',
                ],

            ],

            'no_search_results_message' => 'Aucun bloc ne correspond à votre recherche.',

            'search_label' => 'Rechercher des blocs',

            'search_prompt' => 'Rechercher des blocs',

        ],

        'file_attachments_accepted_file_types_message' => 'Les fichiers joints doivent être de type : :values.',

        'file_attachments_max_size_message' => 'Les fichiers joints ne doivent pas dépasser :max kilobytes.',

        'no_merge_tag_search_results_message' => 'Aucun résultat de balise de fusion.',

        'mentions' => [
            'no_options_message' => 'Aucune option disponible.',
            'no_search_results_message' => 'Aucun résultat ne correspond à votre recherche.',
            'search_prompt' => 'Commencez à taper pour rechercher...',
            'searching_message' => 'En recherche...',
        ],

        'toolbar' => [
            'label' => "Barre d'outils de l'éditeur",
        ],

        'tools' => [
            'align_center' => 'Centrer',
            'align_end' => 'Aligner à la fin',
            'align_justify' => 'Justifier',
            'align_start' => 'Aligner au début',
            'attach_files' => 'Joindre des fichiers',
            'blockquote' => 'Citation',
            'bold' => 'Gras',
            'bullet_list' => 'Liste à puces',
            'clear_formatting' => 'Effacer la mise en forme',
            'code' => 'Code',
            'code_block' => 'Bloc de code',
            'custom_blocks' => 'Blocs',
            'details' => 'Détails',
            'h1' => 'Titre',
            'h2' => 'Titre 2',
            'h3' => 'Titre 3',
            'h4' => 'Titre 4',
            'h5' => 'Titre 5',
            'h6' => 'Titre 6',
            'grid' => 'Grille',
            'grid_delete' => 'Supprimer la grille',
            'highlight' => 'Surligner',
            'horizontal_rule' => 'Ligne horizontale',
            'italic' => 'Italique',
            'lead' => 'Texte principal',
            'link' => 'Lien',
            'merge_tags' => 'Balises de fusion',
            'ordered_list' => 'Liste numérotée',
            'paragraph' => 'Paragraphe',
            'redo' => 'Refaire',
            'small' => 'Petit texte',
            'strike' => 'Barré',
            'subscript' => 'Indice',
            'superscript' => 'Exposant',
            'table' => 'Tableau',
            'table_delete' => 'Supprimer le tableau',
            'table_add_column_before' => 'Ajouter une colonne avant',
            'table_add_column_after' => 'Ajouter une colonne après',
            'table_delete_column' => 'Supprimer la colonne',
            'table_add_row_before' => 'Ajouter une ligne au-dessus',
            'table_add_row_after' => 'Ajouter une ligne en dessous',
            'table_delete_row' => 'Supprimer la ligne',
            'table_merge_cells' => 'Fusionner les cellules',
            'table_split_cell' => 'Diviser la cellule',
            'table_toggle_header_row' => "Basculer la ligne d'en-tête",
            'table_toggle_header_cell' => "Basculer la cellule d'en-tête",
            'text_color' => 'Couleur du texte',
            'underline' => 'Souligné',
            'undo' => 'Annuler',
        ],

        'uploading_file_message' => 'Chargement du fichier...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Effacer la sélection',
            ],

            'create_option' => [

                'label' => 'Créer',

                'modal' => [

                    'heading' => 'Créer',

                    'actions' => [

                        'create' => [
                            'label' => 'Créer',
                        ],

                        'create_another' => [
                            'label' => 'Créer & créer un autre',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Modifier',

                'modal' => [

                    'heading' => 'Modifier',

                    'actions' => [

                        'save' => [
                            'label' => 'Sauvegarder',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Retirer :label',
            ],

        ],

        'boolean' => [
            'true' => 'Oui',
            'false' => 'Non',
        ],

        'error_message' => "Les options n'ont pas pu être chargées. Veuillez réessayer.",

        'loading_message' => 'En chargement...',

        'max_items_message' => 'Uniquement :count peuvent être sélectionnés.',

        'no_options_message' => 'Aucune option disponible.',

        'no_search_results_message' => 'Aucune option ne correspond à votre recherche.',

        'placeholder' => 'Sélectionnez une option',

        'required_description' => 'Sélectionnez une option.',

        'searching_message' => 'En recherche...',

        'search_label' => 'Rechercher',

        'search_prompt' => 'Commencez à taper pour rechercher...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Supprimer',
            ],

        ],

        'placeholder' => 'Nouveau tag',

        'tag_added' => 'Ajouté : :tag',

        'tag_removed' => 'Retiré : :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Copier',
                'message' => 'Copié',
            ],

            'hide_password' => [
                'label' => 'Masquer le mot de passe',
            ],

            'show_password' => [
                'label' => 'Montrer le mot de passe',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Sélectionnez au moins une option.',

        'boolean' => [
            'true' => 'Oui',
            'false' => 'Non',
        ],

    ],

];
