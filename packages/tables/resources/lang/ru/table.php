<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Столбцы',

        'position' => 'Позиция :position из :count.',

        'position_in_group' => 'Позиция :position из :count в группе :group.',

        'reordered' => ':column перемещен на позицию :position из :count.',

        'reordered_deferred' => ':column перемещен на позицию :position из :count. Примените столбцы, чтобы сохранить изменения.',

        'reordered_in_group' => ':column перемещен на позицию :position из :count в группе :group.',

        'reordered_in_group_deferred' => ':column перемещен на позицию :position из :count в группе :group. Примените столбцы, чтобы сохранить изменения.',

        'actions' => [

            'apply' => [
                'label' => 'Применить столбцы',
            ],

            'move_up' => [
                'label' => 'Переместить :column вверх',
            ],

            'move_down' => [
                'label' => 'Переместить :column вниз',
            ],

            'reorder' => [
                'label' => 'Переместить столбец',
            ],

            'reset' => [
                'label' => 'Сбросить',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Действие|Действия',
        ],

        'editable' => [
            'saving' => 'Сохранение изменения...',
            'saved' => 'Изменение сохранено.',
            'failure' => 'Не удалось подтвердить сохранение. Обновите страницу, прежде чем пробовать снова.',
            'unavailable' => 'Этот элемент больше нельзя изменить.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Да',
                'false' => 'Нет',
            ],

        ],

        'select' => [

            'loading_message' => 'Загрузка...',

            'no_options_message' => 'Нет доступных вариантов.',

            'no_search_results_message' => 'Нет вариантов, соответствующих вашему запросу.',

            'placeholder' => 'Выберите значение',

            'searching_message' => 'Поиск...',

            'search_prompt' => 'Введите текст для поиска...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Скрыть :count',
                'expand_list' => 'Показать еще :count',
            ],

            'more_list_items' => 'и :count еще',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Выбрать/снять все элементы для массовых действий.',
        ],

        'bulk_select_record' => [
            'label' => 'Выбрать/отменить :key для массовых действий.',
        ],

        'bulk_select_group' => [
            'label' => 'Выбрать/отменить сводку :title для массовых действий.',
        ],

        'search' => [
            'label' => 'Поиск',
            'placeholder' => 'Поиск',
            'indicator' => 'Поиск',
        ],

    ],

    'summary' => [

        'heading' => 'Сводка',

        'subheadings' => [
            'all' => 'Все :label',
            'group' => 'Сводка :group',
            'page' => 'Эта страница',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Среднее',
            ],

            'count' => [
                'label' => 'Кол.',
            ],

            'sum' => [
                'label' => 'Сумма',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Сохранить порядок',
        ],

        'enable_reordering' => [
            'label' => 'Изменить порядок',
        ],

        'reorder_record' => [
            'label' => 'Переместить элемент :key',
        ],

        'move_record_up' => [
            'label' => 'Переместить :label вверх',
        ],

        'move_record_down' => [
            'label' => 'Переместить :label вниз',
        ],

        'filter' => [
            'label' => 'Фильтр',
        ],

        'group' => [
            'label' => 'Группировать',
        ],

        'open_bulk_actions' => [
            'label' => 'Открыть действия',
        ],

        'column_manager' => [
            'label' => 'Переключить столбцы',
        ],

        'toggle_record_content' => [
            'label' => 'Развернуть/свернуть элемент :key',
        ],

    ],

    'empty' => [

        'heading' => 'Не найдено :model',

        'description' => 'Создать :model для старта.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Применить фильтры',
            ],

            'remove' => [
                'label' => 'Удалить фильтр',
            ],

            'remove_all' => [
                'label' => 'Очистить фильтры',
                'tooltip' => 'Очистить фильтры',
            ],

            'reset' => [
                'label' => 'Сбросить',
            ],

        ],

        'heading' => 'Фильтры',

        'indicator' => 'Активные фильтры',

        'multi_select' => [
            'placeholder' => 'Все',
        ],

        'select' => [

            'placeholder' => 'Все',

            'relationship' => [
                'empty_option_label' => 'Нет',
            ],

        ],

        'trashed' => [

            'label' => 'Удаленные записи',

            'only_trashed' => 'Только удаленные записи',

            'with_trashed' => 'С удаленными записями',

            'without_trashed' => 'Без удаленных записей',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Группировать по',
                'placeholder' => 'Группировать по',
            ],

            'direction' => [

                'label' => 'Направление',

                'options' => [
                    'asc' => 'По возрастанию',
                    'desc' => 'По убыванию',
                ],

            ],

        ],

    ],

    'loading' => 'Загрузка...',

    'reorder_indicator' => 'Перетягивайте записи, чтобы изменить порядок.',

    'reordering' => [
        'position' => ':label, позиция :position из :count.',
        'moved' => ':label перемещено на позицию :position из :count.',
    ],

    'result_count' => '{0} Нет результатов|{1} :count результат|[2,*] Результатов: :count',

    'selection_indicator' => [

        'selected_count' => 'Выбрана 1 запись|Выбрано :count записей',

        'actions' => [

            'select_all' => [
                'label' => 'Выбрать всё :count',
            ],

            'deselect_all' => [
                'label' => 'Убрать выделение со всех',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Сортировка',
            ],

            'direction' => [

                'label' => 'Направление',

                'options' => [
                    'asc' => 'По возрастанию',
                    'desc' => 'По убыванию',
                ],

            ],

        ],

    ],

    'default_model_label' => 'запись',

];
