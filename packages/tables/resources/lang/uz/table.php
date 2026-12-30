<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Ustunlar',

        'position' => ':count tadan :position-örin.',

        'position_in_group' => ':group guruhida :count tadan :position-örin.',

        'reordered' => ':column ustuni :count tadan :position-öringa köçirildi.',

        'reordered_deferred' => ':column ustuni :count tadan :position-öringa köçirildi. Özgarişlarni saqlaş uçun ustunlarni qöllang.',

        'reordered_in_group' => ':column ustuni :group guruhida :count tadan :position-öringa köçirildi.',

        'reordered_in_group_deferred' => ':column ustuni :group guruhida :count tadan :position-öringa köçirildi. Özgarişlarni saqlaş uçun ustunlarni qöllang.',

        'actions' => [

            'apply' => [
                'label' => 'Ustunlarni qöllaş',
            ],

            'move_up' => [
                'label' => ':column ustunini yuqoriga köçiriş',
            ],

            'move_down' => [
                'label' => ':column ustunini pastga köçiriş',
            ],

            'reorder' => [
                'label' => 'Ustun tartibini özgartiriş',
            ],

            'reset' => [
                'label' => 'Qayta örnatiş',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => '{1} Amal|[2,*] Amallar',
        ],

        'editable' => [
            'saving' => 'Özgariş saqlanmoqda...',
            'saved' => 'Özgariş saqlandi.',
            'failure' => 'Saqlanganini tasdiqlab bölmadi. Qayta urinişdan oldin sahifani yangilang.',
            'unavailable' => 'Bu elementni endi tahrirlab bölmaydi.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Ha',
                'false' => 'Yöq',
            ],

        ],

        'select' => [

            'loading_message' => 'Yuklanmoqda...',

            'no_options_message' => 'Variantlar mavjud emas.',

            'no_search_results_message' => 'Sörovingizga mos keladigan natijalar yöq.',

            'placeholder' => 'Variant tanlaş',

            'searching_message' => 'Qidirilmoqda...',

            'search_prompt' => 'Qidiruv uçun matn kiriting...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => ':count ta kam körsatiş',
                'expand_list' => 'Yana :count tasini körsatiş',
            ],

            'more_list_items' => 'va yana :count ta',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Ommaviy amallar uçun tanlaş/bekor qiliş.',
        ],

        'bulk_select_record' => [
            'label' => ':key elementi ommaviy harakatlari uçun tanlaş/bekor qiliş.',
        ],

        'bulk_select_group' => [
            'label' => ':title guruhini ommaviy amallar uçun tanlaş/bekor qiliş.',
        ],

        'search' => [
            'label' => 'Qidiriş',
            'placeholder' => 'Qidiriş',
            'indicator' => 'Qidiriş',
        ],

    ],

    'summary' => [

        'heading' => 'Xulosa',

        'subheadings' => [
            'all' => 'Barça :labellar',
            'group' => ':group xulosa',
            'page' => 'Uşbu sahifa',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Örtaça',
            ],

            'count' => [
                'label' => 'Soni',
            ],

            'sum' => [
                'label' => 'Umumiy qiymat (SUM)',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Yozuvlarni qayta tartiblaşni tugatiş',
        ],

        'enable_reordering' => [
            'label' => 'Yozuvlarni qayta tartiblaş',
        ],

        'reorder_record' => [
            'label' => ':key elementining tartibini özgartiriş',
        ],

        'move_record_up' => [
            'label' => ':labelni yuqoriga köçiriş',
        ],

        'move_record_down' => [
            'label' => ':labelni pastga köçiriş',
        ],

        'filter' => [
            'label' => 'Filtrlaş',
        ],

        'group' => [
            'label' => 'Guruh',
        ],

        'open_bulk_actions' => [
            'label' => 'Ommaviy amallar',
        ],

        'column_manager' => [
            'label' => 'Ustunlarni almaştiriş',
        ],

        'toggle_record_content' => [
            'label' => ':key elementini yoyiş/yiğiş',
        ],

    ],

    'empty' => [

        'heading' => ':model mavjud emas',

        'description' => 'Boşlaş uçun :model yarating',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Filtrlarni qöllaş',
            ],

            'remove' => [
                'label' => 'Filtrni öçiriş',
            ],

            'remove_all' => [
                'label' => 'Barça filtrlarni olib taşlaş',
                'tooltip' => 'Barça filtrlarni olib taşlaş',
            ],

            'reset' => [
                'label' => 'Qayta örnatiş',
            ],

        ],

        'heading' => 'Filtrlar',

        'indicator' => 'Faol filtrlar',

        'multi_select' => [
            'placeholder' => 'Barçasi',
        ],

        'select' => [

            'placeholder' => 'Barçasi',

            'relationship' => [
                'empty_option_label' => 'Yöq',
            ],

        ],

        'trashed' => [

            'label' => "Öçirilgan ma'lumotlar",

            'only_trashed' => "Faqat öçirilgan ma'lumotlar",

            'with_trashed' => "Öçirilgan ma'lumotlar bilan",

            'without_trashed' => "Öçirilgan ma'lumotlarsiz",

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Guruhlaş',
            ],

            'direction' => [

                'label' => 'Guruh yönalişi',

                'options' => [
                    'asc' => 'Kötariliş (ASC)',
                    'desc' => 'Tuşiş (DESC)',
                ],

            ],

        ],

    ],

    'loading' => 'Yuklanmoqda...',

    'reorder_indicator' => 'Yozuvlarni sudrab, kerakli tartibda joylaştiring.',

    'reordering' => [
        'position' => ':label, :count tadan :position-örin.',
        'moved' => ':label :count tadan :position-öringa köçirildi.',
    ],

    'result_count' => '{0} Natijalar yöq|{1} :count ta natija|[2,*] :count ta natija',

    'selection_indicator' => [

        'selected_count' => "{1} 1ta ma'lumot tanlangan|[2,*] :countta ma'lumotlar tanlangan",

        'actions' => [

            'select_all' => [
                'label' => ':count - barçasini belgilaş',
            ],

            'deselect_all' => [
                'label' => 'Barçasini belgilamaslik',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Saralaş',
            ],

            'direction' => [

                'label' => 'Saralaş yönalişi',

                'options' => [
                    'asc' => 'Kötariliş (ASC)',
                    'desc' => 'Tuşiş (DESC)',
                ],

            ],

        ],

    ],

    'default_model_label' => 'yozuv',

];
