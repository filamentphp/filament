<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Стовпці',

        'position' => 'Позиція :position з :count.',

        'position_in_group' => 'Позиція :position з :count у групі :group.',

        'reordered' => ':column переміщено на позицію :position з :count.',

        'reordered_deferred' => ':column переміщено на позицію :position з :count. Застосуйте стовпці, щоб зберегти зміни.',

        'reordered_in_group' => ':column переміщено на позицію :position з :count у групі :group.',

        'reordered_in_group_deferred' => ':column переміщено на позицію :position з :count у групі :group. Застосуйте стовпці, щоб зберегти зміни.',

        'actions' => [

            'apply' => [
                'label' => 'Застосувати стовпці',
            ],

            'move_up' => [
                'label' => 'Перемістити :column вгору',
            ],

            'move_down' => [
                'label' => 'Перемістити :column вниз',
            ],

            'reorder' => [
                'label' => 'Перевпорядкувати стовпець',
            ],

            'reset' => [
                'label' => 'Скинути',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Дія|Дії|Дій',
        ],

        'editable' => [
            'saving' => 'Збереження зміни...',
            'saved' => 'Зміну збережено.',
            'failure' => 'Не вдалося підтвердити збереження. Оновіть сторінку та спробуйте ще раз.',
            'unavailable' => 'Цей запис більше не можна редагувати.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Так',
                'false' => 'Ні',
            ],

        ],

        'select' => [

            'loading_message' => 'Завантаження...',

            'no_options_message' => 'Немає доступних опцій.',

            'no_search_results_message' => 'Немає відповідних опцій.',

            'placeholder' => 'Виберіть опцію',

            'searching_message' => 'Пошук...',

            'search_prompt' => 'Почніть вводити текст для пошуку...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Сховати :count',
                'expand_list' => 'Показати ще :count',
            ],

            'more_list_items' => 'ще :count',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Обрати/зняти всі елементи для масових дій.',
        ],

        'bulk_select_record' => [
            'label' => 'Обрати/зняти елемент :key для масових дій.',
        ],

        'bulk_select_group' => [
            'label' => 'Обрати/зняти виділення з групи :title для масових дій.',
        ],

        'search' => [
            'label' => 'Пошук',
            'placeholder' => 'Пошук',
            'indicator' => 'Пошук',
        ],

    ],

    'summary' => [

        'heading' => 'Підсумок',

        'subheadings' => [
            'all' => 'Всі :label',
            'group' => 'Підсумок :group',
            'page' => 'Ця сторінка',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Середнє',
            ],

            'count' => [
                'label' => 'К-ть',
            ],

            'sum' => [
                'label' => 'Сума',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Зберегти порядок',
        ],

        'enable_reordering' => [
            'label' => 'Перевпорядкувати',
        ],

        'reorder_record' => [
            'label' => 'Перевпорядкувати елемент :key',
        ],

        'move_record_up' => [
            'label' => 'Перемістити :label вгору',
        ],

        'move_record_down' => [
            'label' => 'Перемістити :label вниз',
        ],

        'filter' => [
            'label' => 'Фільтр',
        ],

        'group' => [
            'label' => 'Групувати',
        ],

        'open_bulk_actions' => [
            'label' => 'Масові дії',
        ],

        'column_manager' => [
            'label' => 'Керувати стовпцями',
        ],

        'toggle_record_content' => [
            'label' => 'Розгорнути/згорнути елемент :key',
        ],

    ],

    'empty' => [

        'heading' => 'Не знайдено :model',

        'description' => 'Створіть :model, щоб почати.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Застосувати фільтри',
            ],

            'remove' => [
                'label' => 'Видалити фільтр',
            ],

            'remove_all' => [
                'label' => 'Очистити фільтри',
                'tooltip' => 'Очистити фільтри',
            ],

            'reset' => [
                'label' => 'Скинути',
            ],

        ],

        'heading' => 'Фільтри',

        'indicator' => 'Активні фільтри',

        'multi_select' => [
            'placeholder' => 'Всі',
        ],

        'select' => [

            'placeholder' => 'Всі',

            'relationship' => [
                'empty_option_label' => 'Жоден',
            ],

        ],

        'trashed' => [

            'label' => 'Видалені записи',

            'only_trashed' => 'Тільки видалені записи',

            'with_trashed' => 'З видаленими записами',

            'without_trashed' => 'Без видалених записів',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Групувати за',
            ],

            'direction' => [

                'label' => 'Напрямок',

                'options' => [
                    'asc' => 'За зростанням',
                    'desc' => 'За спаданням',
                ],

            ],

        ],

    ],

    'loading' => 'Завантаження...',

    'reorder_indicator' => 'Перетягуйте елементи, щоб змінити порядок.',

    'reordering' => [
        'position' => ':label, позиція :position з :count.',
        'moved' => ':label переміщено на позицію :position з :count.',
    ],

    'result_count' => ':count результат|:count результати|:count результатів|{0} Нема результатів',

    'selection_indicator' => [

        'selected_count' => 'Обрано :count запис|Обрано :count записи|Обрано :count записів',

        'actions' => [

            'select_all' => [
                'label' => 'Обрати всі :count',
            ],

            'deselect_all' => [
                'label' => 'Прибрати виділення з усіх',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Сортувати за',
            ],

            'direction' => [

                'label' => 'Напрямок',

                'options' => [
                    'asc' => 'За зростанням',
                    'desc' => 'За спаданням',
                ],

            ],

        ],

    ],

    'default_model_label' => 'запис',

];
