<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Блок',
            'position' => ':label, позиція :position з :count',
            'moved' => ':label переміщено на позицію :position з :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Клонувати',
            ],

            'add' => [

                'label' => 'Додати до :label',

                'modal' => [

                    'heading' => 'Додати до :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Додати',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Вставити між блоками',

                'modal' => [

                    'heading' => 'Додати до :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Додати',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Видалити',
            ],

            'edit' => [

                'label' => 'Редагувати',

                'modal' => [

                    'heading' => 'Редагувати блок',

                    'actions' => [

                        'save' => [
                            'label' => 'Зберегти зміни',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Перемістити',
            ],

            'move_down' => [
                'label' => 'Перемістити вниз',
            ],

            'move_up' => [
                'label' => 'Перемістити вгору',
            ],

            'collapse' => [
                'label' => 'Згорнути',
            ],

            'expand' => [
                'label' => 'Розгорнути',
            ],

            'collapse_all' => [
                'label' => 'Згорнути все',
            ],

            'expand_all' => [
                'label' => 'Розгорнути все',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Жоден блок не відповідає пошуку.',

            'search_prompt' => 'Пошук блоків',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Виберіть принаймні одну опцію.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Зняти виділення',
            ],

            'select_all' => [
                'label' => 'Обрати всі',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Вибір кольору',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Місяць',
        ],

        'year_input' => [
            'label' => 'Рік',
        ],

        'hour_input' => [
            'label' => 'Година',
        ],

        'minute_input' => [
            'label' => 'Хвилина',
        ],

        'second_input' => [
            'label' => 'Секунда',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Файли не завантажено',

        'actions' => [

            'download' => [
                'label' => 'Завантажити',
            ],

            'open' => [
                'label' => 'Відкрити у новій вкладці',
            ],

        ],

        'editor' => [

            'label' => 'Редактор зображень',

            'actions' => [

                'cancel' => [
                    'label' => 'Скасувати',
                ],

                'drag_crop' => [
                    'label' => 'Режим обрізання',
                ],

                'drag_move' => [
                    'label' => 'Режим перетягування',
                ],

                'flip_horizontal' => [
                    'label' => 'Віддзеркалити горизонтально',
                ],

                'flip_vertical' => [
                    'label' => 'Віддзеркалити вертикально',
                ],

                'move_down' => [
                    'label' => 'Перемістити вниз',
                ],

                'move_left' => [
                    'label' => 'Перемістити вліво',
                ],

                'move_right' => [
                    'label' => 'Перемістити вправо',
                ],

                'move_up' => [
                    'label' => 'Перемістити вгору',
                ],

                'reset' => [
                    'label' => 'Скинути',
                ],

                'rotate_left' => [
                    'label' => 'Повернути вліво',
                ],

                'rotate_right' => [
                    'label' => 'Повернути вправо',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Встановити співвідношення сторін :ratio',
                ],

                'save' => [
                    'label' => 'Зберегти',
                ],

                'zoom_100' => [
                    'label' => 'Збільшити до 100%',
                ],

                'zoom_in' => [
                    'label' => 'Збільшити',
                ],

                'zoom_out' => [
                    'label' => 'Зменшити',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Висота',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Обертання',
                    'unit' => 'град',
                ],

                'width' => [
                    'label' => 'Ширина',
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

                'label' => 'Співвідношення сторін',

                'no_fixed' => [
                    'label' => 'Вільно',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'Редагування SVG не рекомендується, оскільки може призвести до втрати якості при масштабуванні.\\n Ви впевнені, що хочете продовжити?',
                    'disabled' => 'Редагування SVG вимкнено, оскільки може призвести до втрати якості при масштабуванні.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Додати рядок',
            ],

            'delete' => [
                'label' => 'Видалити рядок',
            ],

            'move_down' => [
                'label' => 'Перемістити вниз',
            ],

            'move_up' => [
                'label' => 'Перемістити вгору',
            ],

            'reorder' => [
                'label' => 'Перевпорядкувати рядок',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Дії',
            ],

            'reorder' => [
                'label' => 'Перевпорядкувати',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Ключ',
            ],

            'value' => [
                'label' => 'Значення',
            ],

        ],

        'reordering' => [
            'row' => 'Рядок',
            'position' => ':label, позиція :position з :count',
            'moved' => ':label переміщено на позицію :position з :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Допустимі типи файлів: :values.',

        'file_attachments_max_size_message' => 'Розмір завантажених файлів не повинен перевищувати :max кілобайт.',

        'tools' => [
            'attach_files' => 'Прикріпити файли',
            'blockquote' => 'Цитата',
            'bold' => 'Жирний',
            'bullet_list' => 'Маркований список',
            'code_block' => 'Блок коду',
            'heading' => 'Заголовок',
            'italic' => 'Курсив',
            'link' => 'Посилання',
            'ordered_list' => 'Нумерований список',
            'redo' => 'Повторити',
            'strike' => 'Закреслений',
            'table' => 'Таблиця',
            'undo' => 'Скасувати',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Вибрати',

                'actions' => [

                    'select' => [
                        'label' => 'Вибрати',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Так',
            'false' => 'Ні',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Елемент',
            'position' => ':label, позиція :position з :count',
            'moved' => ':label переміщено на позицію :position з :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Дії',
            ],

            'reorder' => [
                'label' => 'Перевпорядкувати',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Додати до :label',
            ],

            'add_between' => [
                'label' => 'Вставити між',
            ],

            'delete' => [
                'label' => 'Видалити',
            ],

            'clone' => [
                'label' => 'Клонувати',
            ],

            'reorder' => [
                'label' => 'Перемістити',
            ],

            'move_down' => [
                'label' => 'Перемістити вниз',
            ],

            'move_up' => [
                'label' => 'Перемістити вгору',
            ],

            'collapse' => [
                'label' => 'Згорнути',
            ],

            'expand' => [
                'label' => 'Розгорнути',
            ],

            'collapse_all' => [
                'label' => 'Згорнути все',
            ],

            'expand_all' => [
                'label' => 'Розгорнути все',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Завантажити файл',

                'modal' => [

                    'heading' => 'Завантажити файл',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Файл',
                                'existing' => 'Замінити файл',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Альтернативний текст',
                                'existing' => 'Змінити альтернативний текст',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Закрити панель',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Вставити',
                        ],

                        'save' => [
                            'label' => 'Зберегти',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Сітка',

                'modal' => [

                    'heading' => 'Сітка',

                    'form' => [

                        'preset' => [

                            'label' => 'Шаблон',

                            'placeholder' => 'Жоден',

                            'options' => [
                                'two' => 'Два',
                                'three' => 'Три',
                                'four' => 'Чотири',
                                'five' => 'П\'ять',
                                'two_start_third' => 'Два (1/3 + 2/3)',
                                'two_end_third' => 'Два (2/3 + 1/3)',
                                'two_start_fourth' => 'Два (1/4 + 3/4)',
                                'two_end_fourth' => 'Два (3/4 + 1/4)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Стовпці',
                        ],

                        'from_breakpoint' => [

                            'label' => 'Починаючи з розміру екрана',

                            'options' => [
                                'default' => 'Всі',
                                'sm' => 'Маленький',
                                'md' => 'Середній',
                                'lg' => 'Великий',
                                'xl' => 'Дуже великий',
                                '2xl' => 'Величезний',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Два асиметричні стовпці',
                        ],

                        'start_span' => [
                            'label' => 'Початковий проміжок',
                        ],

                        'end_span' => [
                            'label' => 'Кінцевий проміжок',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Посилання',

                'modal' => [

                    'heading' => 'Посилання',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Відкрити у новій вкладці',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Колір тексту',

                'modal' => [

                    'heading' => 'Колір тексту',

                    'form' => [

                        'color' => [
                            'label' => 'Колір',

                            'options' => [
                                'slate' => 'Сланцевий',
                                'gray' => 'Сірий',
                                'zinc' => 'Цинковий',
                                'neutral' => 'Нейтральний',
                                'stone' => 'Кам\'яний',
                                'mauve' => 'Бузковий',
                                'olive' => 'Оливковий',
                                'mist' => 'Туманний',
                                'taupe' => 'Сірувато-коричневий',
                                'red' => 'Червоний',
                                'orange' => 'Помаранчевий',
                                'amber' => 'Бурштиновий',
                                'yellow' => 'Жовтий',
                                'lime' => 'Лаймовий',
                                'green' => 'Зелений',
                                'emerald' => 'Смарагдовий',
                                'teal' => 'Бірюзовий',
                                'cyan' => 'Блакитний',
                                'sky' => 'Небесний',
                                'blue' => 'Синій',
                                'indigo' => 'Індиго',
                                'violet' => 'Фіолетовий',
                                'purple' => 'Пурпуровий',
                                'fuchsia' => 'Фуксія',
                                'pink' => 'Рожевий',
                                'rose' => 'Трояндовий',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Власний колір',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Видалити блок',
                ],

                'edit' => [
                    'label' => 'Редагувати блок',
                ],

            ],

            'no_search_results_message' => 'Жоден блок не відповідає пошуку.',

            'search_label' => 'Пошук блоків',

            'search_prompt' => 'Пошук блоків',

        ],

        'file_attachments_accepted_file_types_message' => 'Допустимі типи файлів: :values.',

        'file_attachments_max_size_message' => 'Розмір завантажених файлів не повинен перевищувати :max кілобайт.',

        'no_merge_tag_search_results_message' => 'Немає результатів для тегів злиття.',

        'mentions' => [
            'no_options_message' => 'Немає доступних опцій.',
            'no_search_results_message' => 'Немає результатів для вашого пошуку.',
            'search_prompt' => 'Почніть вводити текст для пошуку...',
            'searching_message' => 'Пошук...',
        ],

        'toolbar' => [
            'label' => 'Панель інструментів редактора',
        ],

        'tools' => [
            'align_center' => 'Вирівняти за центром',
            'align_end' => 'Вирівняти праворуч',
            'align_justify' => 'Вирівняти за шириною',
            'align_start' => 'Вирівняти ліворуч',
            'attach_files' => 'Прикріпити файли',
            'blockquote' => 'Цитата',
            'bold' => 'Жирний',
            'bullet_list' => 'Маркований список',
            'clear_formatting' => 'Очистити форматування',
            'code' => 'Код',
            'code_block' => 'Блок коду',
            'custom_blocks' => 'Блоки',
            'details' => 'Деталі',
            'h1' => 'Заголовок',
            'h2' => 'Заголовок 2',
            'h3' => 'Заголовок 3',
            'h4' => 'Заголовок 4',
            'h5' => 'Заголовок 5',
            'h6' => 'Заголовок 6',
            'grid' => 'Сітка',
            'grid_delete' => 'Видалити сітку',
            'highlight' => 'Виділити',
            'horizontal_rule' => 'Горизонтальна лінія',
            'italic' => 'Курсив',
            'lead' => 'Вступний текст',
            'link' => 'Посилання',
            'merge_tags' => 'Теги злиття',
            'ordered_list' => 'Нумерований список',
            'paragraph' => 'Абзац',
            'redo' => 'Повторити',
            'small' => 'Малий текст',
            'strike' => 'Закреслений',
            'subscript' => 'Нижній індекс',
            'superscript' => 'Верхній індекс',
            'table' => 'Таблиця',
            'table_delete' => 'Видалити таблицю',
            'table_add_column_before' => 'Додати стовпець перед',
            'table_add_column_after' => 'Додати стовпець після',
            'table_delete_column' => 'Видалити стовпець',
            'table_add_row_before' => 'Додати рядок вище',
            'table_add_row_after' => 'Додати рядок нижче',
            'table_delete_row' => 'Видалити рядок',
            'table_merge_cells' => 'Обʼєднати клітинки',
            'table_split_cell' => 'Розділити клітинку',
            'table_toggle_header_row' => 'Перемкнути рядок заголовка',
            'table_toggle_header_cell' => 'Перемкнути клітинку заголовка',
            'text_color' => 'Колір тексту',
            'underline' => 'Підкреслений',
            'undo' => 'Скасувати',
        ],

        'uploading_file_message' => 'Завантаження файлу...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Очистити вибір',
            ],

            'create_option' => [

                'label' => 'Створити',

                'modal' => [

                    'heading' => 'Створити',

                    'actions' => [

                        'create' => [
                            'label' => 'Створити',
                        ],

                        'create_another' => [
                            'label' => 'Створити та створити наступне',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Редагувати',

                'modal' => [

                    'heading' => 'Редагувати',

                    'actions' => [

                        'save' => [
                            'label' => 'Зберегти',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Видалити :label',
            ],

        ],

        'boolean' => [
            'true' => 'Так',
            'false' => 'Ні',
        ],

        'error_message' => 'Не вдалося завантажити опції. Спробуйте ще раз.',

        'loading_message' => 'Завантаження...',

        'max_items_message' => 'Можна вибрати лише :count.',

        'no_options_message' => 'Немає доступних опцій.',

        'no_search_results_message' => 'Немає відповідних опцій.',

        'placeholder' => 'Виберіть опцію',

        'required_description' => 'Виберіть опцію.',

        'searching_message' => 'Пошук...',

        'search_label' => 'Пошук',

        'search_prompt' => 'Почніть вводити текст для пошуку...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Видалити',
            ],

        ],

        'placeholder' => 'Новий тег',

        'tag_added' => 'Додано: :tag',

        'tag_removed' => 'Видалено: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Скопіювати',
                'message' => 'Скопійовано',
            ],

            'hide_password' => [
                'label' => 'Приховати пароль',
            ],

            'show_password' => [
                'label' => 'Показати пароль',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Виберіть принаймні одну опцію.',

        'boolean' => [
            'true' => 'Так',
            'false' => 'Ні',
        ],

    ],

];
