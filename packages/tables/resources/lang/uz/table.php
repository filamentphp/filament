<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Ustunlar',

        'position' => ":count tadan :position-o'rin.",

        'position_in_group' => ":group guruhida :count tadan :position-o'rin.",

        'reordered' => ":column ustuni :count tadan :position-o'ringa ko'chirildi.",

        'reordered_deferred' => ":column ustuni :count tadan :position-o'ringa ko'chirildi. O'zgarishlarni saqlash uchun ustunlarni qo'llang.",

        'reordered_in_group' => ":column ustuni :group guruhida :count tadan :position-o'ringa ko'chirildi.",

        'reordered_in_group_deferred' => ":column ustuni :group guruhida :count tadan :position-o'ringa ko'chirildi. O'zgarishlarni saqlash uchun ustunlarni qo'llang.",

        'actions' => [

            'apply' => [
                'label' => "Ustunlarni qo'llash",
            ],

            'move_up' => [
                'label' => ":column ustunini yuqoriga ko'chirish",
            ],

            'move_down' => [
                'label' => ":column ustunini pastga ko'chirish",
            ],

            'reorder' => [
                'label' => "Ustun tartibini o'zgartirish",
            ],

            'reset' => [
                'label' => "Qayta o'rnatish",
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => '{1} Amal|[2,*] Amallar',
        ],

        'editable' => [
            'saving' => "O'zgarish saqlanmoqda...",
            'saved' => "O'zgarish saqlandi.",
            'failure' => "Saqlanganini tasdiqlab bo'lmadi. Qayta urinishdan oldin sahifani yangilang.",
            'unavailable' => "Bu elementni endi tahrirlab bo'lmaydi.",
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Ha',
                'false' => "Yo'q",
            ],

        ],

        'select' => [

            'loading_message' => 'Yuklanmoqda...',

            'no_options_message' => 'Variantlar mavjud emas.',

            'no_search_results_message' => "So'rovingizga mos keladigan natijalar yo'q.",

            'placeholder' => 'Variant tanlash',

            'searching_message' => 'Qidirilmoqda...',

            'search_prompt' => 'Qidiruv uchun matn kiriting...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => ":count ta kam ko'rsatish",
                'expand_list' => "Yana :count tasini ko'rsatish",
            ],

            'more_list_items' => 'va yana :count ta',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Ommaviy amallar uchun tanlash/bekor qilish.',
        ],

        'bulk_select_record' => [
            'label' => ':key elementi ommaviy harakatlari uchun tanlash/bekor qilish.',
        ],

        'bulk_select_group' => [
            'label' => ':title guruhini ommaviy amallar uchun tanlash/bekor qilish.',
        ],

        'search' => [
            'label' => 'Qidirish',
            'placeholder' => 'Qidirish',
            'indicator' => 'Qidirish',
        ],

    ],

    'summary' => [

        'heading' => 'Xulosa',

        'subheadings' => [
            'all' => 'Barcha :labellar',
            'group' => ':group xulosa',
            'page' => 'Ushbu sahifa',
        ],

        'summarizers' => [

            'average' => [
                'label' => "O'rtacha",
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
            'label' => 'Yozuvlarni qayta tartiblashni tugatish',
        ],

        'enable_reordering' => [
            'label' => 'Yozuvlarni qayta tartiblash',
        ],

        'reorder_record' => [
            'label' => ":key elementining tartibini o'zgartirish",
        ],

        'move_record_up' => [
            'label' => ":labelni yuqoriga ko'chirish",
        ],

        'move_record_down' => [
            'label' => ":labelni pastga ko'chirish",
        ],

        'filter' => [
            'label' => 'Filtrlash',
        ],

        'group' => [
            'label' => 'Guruh',
        ],

        'open_bulk_actions' => [
            'label' => 'Ommaviy amallar',
        ],

        'column_manager' => [
            'label' => 'Ustunlarni almashtirish',
        ],

        'toggle_record_content' => [
            'label' => ":key elementini yoyish/yig'ish",
        ],

    ],

    'empty' => [

        'heading' => ':model mavjud emas',

        'description' => 'Boshlash uchun :model yarating',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => "Filtrlarni qo'llash",
            ],

            'remove' => [
                'label' => "Filtrni o'chirish",
            ],

            'remove_all' => [
                'label' => 'Barcha filtrlarni olib tashlash',
                'tooltip' => 'Barcha filtrlarni olib tashlash',
            ],

            'reset' => [
                'label' => "Qayta o'rnatish",
            ],

        ],

        'heading' => 'Filtrlar',

        'indicator' => 'Faol filtrlar',

        'multi_select' => [
            'placeholder' => 'Barchasi',
        ],

        'select' => [

            'placeholder' => 'Barchasi',

            'relationship' => [
                'empty_option_label' => "Yo'q",
            ],

        ],

        'trashed' => [

            'label' => "O'chirilgan ma'lumotlar",

            'only_trashed' => "Faqat o'chirilgan ma'lumotlar",

            'with_trashed' => "O'chirilgan ma'lumotlar bilan",

            'without_trashed' => "O'chirilgan ma'lumotlarsiz",

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Guruhlash',
            ],

            'direction' => [

                'label' => "Guruh yo'nalishi",

                'options' => [
                    'asc' => "Ko'tarilish (ASC)",
                    'desc' => 'Tushish (DESC)',
                ],

            ],

        ],

    ],

    'loading' => 'Yuklanmoqda...',

    'reorder_indicator' => 'Yozuvlarni sudrab, kerakli tartibda joylashtiring.',

    'reordering' => [
        'position' => ":label, :count tadan :position-o'rin.",
        'moved' => ":label :count tadan :position-o'ringa ko'chirildi.",
    ],

    'result_count' => "{0} Natijalar yo'q|{1} :count ta natija|[2,*] :count ta natija",

    'selection_indicator' => [

        'selected_count' => "{1} 1ta ma'lumot tanlangan|[2,*] :countta ma'lumotlar tanlangan",

        'actions' => [

            'select_all' => [
                'label' => ':count - barchasini belgilash',
            ],

            'deselect_all' => [
                'label' => 'Barchasini belgilamaslik',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Saralash',
            ],

            'direction' => [

                'label' => "Saralash yo'nalishi",

                'options' => [
                    'asc' => "Ko'tarilish (ASC)",
                    'desc' => 'Tushish (DESC)',
                ],

            ],

        ],

    ],

    'default_model_label' => 'yozuv',

];
