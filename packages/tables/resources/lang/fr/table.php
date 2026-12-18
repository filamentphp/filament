<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Colonnes',

        'position' => 'Position :position sur :count.',

        'position_in_group' => 'Position :position sur :count dans :group.',

        'reordered' => ':column déplacée en position :position sur :count.',

        'reordered_deferred' => ':column déplacée en position :position sur :count. Appliquez les colonnes pour enregistrer vos modifications.',

        'reordered_in_group' => ':column déplacée en position :position sur :count dans :group.',

        'reordered_in_group_deferred' => ':column déplacée en position :position sur :count dans :group. Appliquez les colonnes pour enregistrer vos modifications.',

        'actions' => [

            'apply' => [
                'label' => 'Appliquer les colonnes',
            ],

            'move_up' => [
                'label' => 'Déplacer :column vers le haut',
            ],

            'move_down' => [
                'label' => 'Déplacer :column vers le bas',
            ],

            'reorder' => [
                'label' => 'Réorganiser la colonne',
            ],

            'reset' => [
                'label' => 'Réinitialiser',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Action|Actions',
        ],

        'editable' => [
            'saving' => 'Enregistrement de la modification...',
            'saved' => 'Modification enregistrée.',
            'failure' => 'L\'enregistrement n\'a pas pu être confirmé. Actualisez la page avant de réessayer.',
            'unavailable' => 'Cet élément ne peut plus être modifié.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Oui',
                'false' => 'Non',
            ],

        ],

        'select' => [

            'loading_message' => 'Chargement...',

            'no_options_message' => 'Aucune option disponible.',

            'no_search_results_message' => 'Aucune option ne correspond à votre recherche.',

            'placeholder' => 'Sélectionnez une option',

            'searching_message' => 'Recherche en cours...',

            'search_prompt' => 'Commencez à taper pour rechercher',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Afficher :count de moins',
                'expand_list' => 'Afficher :count de plus',
            ],

            'more_list_items' => ':count de plus',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Sélectionner/déselectionner tous les éléments pour les actions groupées.',
        ],

        'bulk_select_record' => [
            'label' => "Sélectionner/désélectionner l'élément :key pour les actions groupées.",
        ],

        'bulk_select_group' => [
            'label' => 'Sélectionner/désélectionner le groupe :title pour les actions groupées.',
        ],

        'search' => [
            'label' => 'Rechercher',
            'placeholder' => 'Rechercher',
            'indicator' => 'Recherche',
        ],

    ],

    'summary' => [

        'heading' => 'Résumé',

        'subheadings' => [
            'all' => 'Tous :label',
            'group' => 'résumé de :group',
            'page' => 'Cette page',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Moyenne',
            ],

            'count' => [
                'label' => 'Compteur',
            ],

            'sum' => [
                'label' => 'Somme',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Fin du classement des enregistrements',
        ],

        'enable_reordering' => [
            'label' => 'Classer les enregistrements',
        ],

        'reorder_record' => [
            'label' => 'Réorganiser l\'élément :key',
        ],

        'move_record_up' => [
            'label' => 'Déplacer :label vers le haut',
        ],

        'move_record_down' => [
            'label' => 'Déplacer :label vers le bas',
        ],

        'filter' => [
            'label' => 'Filtre',
        ],

        'group' => [
            'label' => 'Groupe',
        ],

        'open_bulk_actions' => [
            'label' => 'Ouvrir les actions',
        ],

        'column_manager' => [
            'label' => 'Basculer les colonnes',
        ],

        'toggle_record_content' => [
            'label' => 'Déplier/plier l\'élément :key',
        ],

    ],

    'empty' => [

        'heading' => 'Aucun(e) :model',

        'description' => 'Créer un(e) :model pour commencer.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Appliquer les filtres',
            ],

            'remove' => [
                'label' => 'Supprimer le filtre',
            ],

            'remove_all' => [
                'label' => 'Supprimer tous les filtres',
                'tooltip' => 'Supprimer tous les filtres',
            ],

            'reset' => [
                'label' => 'Réinitialiser les filtres',
            ],

        ],

        'heading' => 'Filtres',

        'indicator' => 'Filtres actifs',

        'multi_select' => [
            'placeholder' => 'Tout',
        ],

        'select' => [

            'placeholder' => 'Tout',

            'relationship' => [
                'empty_option_label' => 'Aucun',
            ],

        ],

        'trashed' => [

            'label' => 'Enregistrements supprimés',

            'only_trashed' => 'Enregistrements supprimés uniquement',

            'with_trashed' => 'Avec les enregistrements supprimés',

            'without_trashed' => 'Sans les enregistrements supprimés',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Grouper par',
                'placeholder' => 'Grouper par',
            ],

            'direction' => [

                'label' => 'Groupe',

                'options' => [
                    'asc' => 'Croissant',
                    'desc' => 'Décroissant',
                ],

            ],

        ],

    ],

    'loading' => 'Chargement...',

    'reorder_indicator' => "Faites glisser et déposez les enregistrements dans l'ordre.",

    'reordering' => [
        'position' => ':label, position :position sur :count.',
        'moved' => ':label déplacé en position :position sur :count.',
    ],

    'result_count' => '{0} Aucun résultat|{1} :count résultat|[2,*] :count résultats',

    'selection_indicator' => [

        'selected_count' => '1 élément sélectionné|:count éléments sélectionnés',

        'actions' => [

            'select_all' => [
                'label' => 'Sélectionner tout (:count)',
            ],

            'deselect_all' => [
                'label' => 'Désélectionner tout',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Trier par',
            ],

            'direction' => [

                'label' => 'Ordre',

                'options' => [
                    'asc' => 'Croissant',
                    'desc' => 'Décroissant',
                ],

            ],

        ],

    ],

    'default_model_label' => 'enregistrement',

];
