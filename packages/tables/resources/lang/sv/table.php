<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Kolumner',

        'actions' => [

            'apply' => [
                'label' => 'Använd kolumner',
            ],

            'reorder' => [
                'label' => 'Ändra ordning på kolumn',
            ],

            'reset' => [
                'label' => 'Återställ',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Åtgärd|Åtgärder',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Ja',
                'false' => 'Nej',
            ],

        ],

        'select' => [

            'loading_message' => 'Laddar…',

            'no_options_message' => 'Inga alternativ tillgängliga.',

            'no_search_results_message' => 'Inga alternativ matchar din sökning.',

            'placeholder' => 'Välj ett alternativ',

            'searching_message' => 'Söker…',

            'search_prompt' => 'Börja skriva för att söka…',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Visa :count färre',
                'expand_list' => 'Visa :count till',
            ],

            'more_list_items' => 'och :count till',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Markera/avmarkera alla objekt för massåtgärder.',
        ],

        'bulk_select_record' => [
            'label' => 'Markera/avmarkera objekt :key för massåtgärder.',
        ],

        'bulk_select_group' => [
            'label' => 'Markera/avmarkera gruppen :title för massåtgärder.',
        ],

        'search' => [
            'label' => 'Sök',
            'placeholder' => 'Sök',
            'indicator' => 'Sök',
        ],

    ],

    'summary' => [

        'heading' => 'Sammanfattning',

        'subheadings' => [
            'all' => 'Alla :label',
            'group' => ':group sammanfattning',
            'page' => 'Denna sida',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Medelvärde',
            ],

            'count' => [
                'label' => 'Antal',
            ],

            'sum' => [
                'label' => 'Summa',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Sluta ändra ordning på objekt',
        ],

        'enable_reordering' => [
            'label' => 'Ändra ordning på objekt',
        ],

        'reorder_record' => [
            'label' => 'Ändra ordning på objekt :key',
        ],

        'filter' => [
            'label' => 'Filter',
        ],

        'group' => [
            'label' => 'Gruppera',
        ],

        'open_bulk_actions' => [
            'label' => 'Öppna åtgärder',
        ],

        'column_manager' => [
            'label' => 'Växla kolumner',
        ],

        'toggle_record_content' => [
            'label' => 'Expandera/komprimera objekt :key',
        ],

    ],

    'empty' => [

        'heading' => 'Inga :model',

        'description' => 'Skapa :model för att komma igång.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Använd filter',
            ],

            'remove' => [
                'label' => 'Ta bort filter',
            ],

            'remove_all' => [
                'label' => 'Ta bort alla filter',
                'tooltip' => 'Ta bort alla filter',
            ],

            'reset' => [
                'label' => 'Återställ',
            ],

        ],

        'heading' => 'Filter',

        'indicator' => 'Aktiva filter',

        'multi_select' => [
            'placeholder' => 'Alla',
        ],

        'select' => [

            'placeholder' => 'Alla',

            'relationship' => [
                'empty_option_label' => 'Ingen',
            ],

        ],

        'trashed' => [

            'label' => 'Raderade objekt',

            'only_trashed' => 'Endast raderade objekt',

            'with_trashed' => 'Med raderade objekt',

            'without_trashed' => 'Utan raderade objekt',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Gruppera',
            ],

            'direction' => [

                'label' => 'Riktning',

                'options' => [
                    'asc' => 'Stigande',
                    'desc' => 'Fallande',
                ],

            ],

        ],

    ],

    'loading' => 'Laddar…',

    'reorder_indicator' => 'Dra och släpp objekten i önskad ordning.',

    'result_count' => '{0} Inga resultat|{1} :count resultat|[2,*] :count resultat',

    'selection_indicator' => [

        'selected_count' => '1 objekt valt|:count objekt valda',

        'actions' => [

            'select_all' => [
                'label' => 'Markera alla :count',
            ],

            'deselect_all' => [
                'label' => 'Avmarkera alla',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Sortera efter',
            ],

            'direction' => [

                'label' => 'Sorteringsriktning',

                'options' => [
                    'asc' => 'Stigande',
                    'desc' => 'Fallande',
                ],

            ],

        ],

    ],

    'default_model_label' => 'post',

];
