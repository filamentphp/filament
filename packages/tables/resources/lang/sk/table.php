<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Stĺpce',

        'position' => 'Pozícia :position z :count.',

        'position_in_group' => 'Pozícia :position z :count v skupine :group.',

        'reordered' => ':column je teraz na pozícii :position z :count.',

        'reordered_deferred' => ':column je teraz na pozícii :position z :count. Zmeny uložíte tlačidlom Použiť stĺpce.',

        'reordered_in_group' => ':column je teraz na pozícii :position z :count v skupine :group.',

        'reordered_in_group_deferred' => ':column je teraz na pozícii :position z :count v skupine :group. Zmeny uložíte tlačidlom Použiť stĺpce.',

        'actions' => [

            'apply' => [
                'label' => 'Použiť stĺpce',
            ],

            'move_up' => [
                'label' => 'Presunúť :column nahor',
            ],

            'move_down' => [
                'label' => 'Presunúť :column nadol',
            ],

            'reorder' => [
                'label' => 'Presunúť stĺpec',
            ],

            'reset' => [
                'label' => 'Resetovať stĺpce',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Akcia|Akcie|Akcie',
        ],

        'editable' => [
            'saving' => 'Ukladá sa zmena...',
            'saved' => 'Zmena uložená.',
            'failure' => 'Uloženie sa nepodarilo potvrdiť. Pred ďalším pokusom obnovte stránku.',
            'unavailable' => 'Túto položku už nie je možné upraviť.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Áno',
                'false' => 'Nie',
            ],

        ],

        'select' => [

            'loading_message' => 'Načítava sa...',

            'no_options_message' => 'Nie sú dostupné žiadne možnosti.',

            'no_search_results_message' => 'Žiadne možnosti nezodpovedajú Vášmu vyhľadávaniu.',

            'placeholder' => 'Vyberte možnosť',

            'searching_message' => 'Vyhľadáva sa...',

            'search_prompt' => 'Začnite písať pre vyhľadávanie...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Zobraziť o :count menej',
                'expand_list' => 'Zobraziť o :count viac',
            ],

            'more_list_items' => 'a 1 ďalší|a :count ďalšie|a :count ďalších',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Označiť/odznačiť všetky položky pre hromadné akcie.',
        ],

        'bulk_select_record' => [
            'label' => 'Označiť/odznačiť položku :key pre hromadné akcie.',
        ],

        'bulk_select_group' => [
            'label' => 'Označiť/odznačiť skupinu :title pre hromadné akcie.',
        ],

        'search' => [
            'label' => 'Hľadať',
            'placeholder' => 'Hľadať',
            'indicator' => 'Hľadať',
        ],

    ],

    'summary' => [

        'heading' => 'Sumár',

        'subheadings' => [
            'all' => 'Všetko',
            'group' => 'Sumár (:group)',
            'page' => 'Táto strana',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Priemer',
            ],

            'count' => [
                'label' => 'Počet',
            ],

            'sum' => [
                'label' => 'Súčet',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Dokončiť zoraďovanie záznamov',
        ],

        'enable_reordering' => [
            'label' => 'Zoradiť záznamy',
        ],

        'reorder_record' => [
            'label' => 'Presunúť položku :key',
        ],

        'move_record_up' => [
            'label' => 'Presunúť :label nahor',
        ],

        'move_record_down' => [
            'label' => 'Presunúť :label nadol',
        ],

        'filter' => [
            'label' => 'Filter',
        ],

        'group' => [
            'label' => 'Skupina',
        ],

        'open_bulk_actions' => [
            'label' => 'Hromadné akcie',
        ],

        'column_manager' => [
            'label' => 'Skryť/zobraziť stĺpce',
        ],

        'toggle_record_content' => [
            'label' => 'Rozbaliť/zbaliť položku :key',
        ],

    ],

    'empty' => [

        'heading' => 'Nenašli sa žiadne záznamy',

        'description' => 'Pre pokračovanie vytvorte :model.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Použiť filtre',
            ],

            'remove' => [
                'label' => 'Odstrániť filter',
            ],

            'remove_all' => [
                'label' => 'Odstrániť všetky filtre',
                'tooltip' => 'Odstrániť všetky filtre',
            ],

            'reset' => [
                'label' => 'Resetovať filtre',
            ],

        ],

        'heading' => 'Filtre',

        'indicator' => 'Aktívne filtre',

        'multi_select' => [
            'placeholder' => 'Všetko',
        ],

        'select' => [

            'placeholder' => 'Všetko',

            'relationship' => [
                'empty_option_label' => 'Žiadna',
            ],

        ],

        'trashed' => [

            'label' => 'Odstránené záznamy',

            'only_trashed' => 'Iba odstránené záznamy',

            'with_trashed' => 'Vrátane odstránených záznamov',

            'without_trashed' => 'Bez odstránených záznamov',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Zoskupiť podľa',
            ],

            'direction' => [

                'label' => 'Smer zoskupenia',

                'options' => [
                    'asc' => 'Vzostupne',
                    'desc' => 'Zostupne',
                ],

            ],

        ],

    ],

    'loading' => 'Načítava sa...',

    'reorder_indicator' => 'Ťahaním presuňte záznamy do požadovaného poradia.',

    'reordering' => [
        'position' => ':label, pozícia :position z :count.',
        'moved' => ':label je teraz na pozícii :position z :count.',
    ],

    'result_count' => '{0} Žiadne výsledky|{1} :count výsledok|[2,4] :count výsledky|[5,*] :count výsledkov',

    'selection_indicator' => [

        'selected_count' => '1 vybraná položka|:count vybrané položky|:count vybraných položiek',

        'actions' => [

            'select_all' => [
                'label' => 'Vybrať všetko (:count)',
            ],

            'deselect_all' => [
                'label' => 'Zrušiť výber',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Zoradiť podľa',
            ],

            'direction' => [

                'label' => 'Smer zoradenia',

                'options' => [
                    'asc' => 'Vzostupne',
                    'desc' => 'Zostupne',
                ],

            ],

        ],

    ],

    'default_model_label' => 'záznam',

];
