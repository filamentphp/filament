<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Блок',
            'position' => ':label, позиција :position од :count',
            'moved' => ':label: нова позиција :position од :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Клонирај',
            ],

            'add' => [

                'label' => 'Додај на :label',

                'modal' => [

                    'heading' => 'Додај на :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Додај',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Уметни између блокова',

                'modal' => [

                    'heading' => 'Додај на :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Додај',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Избриши',
            ],

            'edit' => [

                'label' => 'Уреди',

                'modal' => [

                    'heading' => 'Уреди блок',

                    'actions' => [

                        'save' => [
                            'label' => 'Сачувај измене',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Помакни',
            ],

            'move_down' => [
                'label' => 'Помакни доле',
            ],

            'move_up' => [
                'label' => 'Помакни горе',
            ],

            'collapse' => [
                'label' => 'Скупи',
            ],

            'expand' => [
                'label' => 'Прошири',
            ],

            'collapse_all' => [
                'label' => 'Скупи све',
            ],

            'expand_all' => [
                'label' => 'Прошири све',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'Ниједан блок не одговара претрази.',

            'search_prompt' => 'Претражи блокове',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Изаберите бар једну опцију.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Означи све',
            ],

            'select_all' => [
                'label' => 'Означи све',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Бирач боје',

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Месец',
        ],

        'year_input' => [
            'label' => 'Година',
        ],

        'hour_input' => [
            'label' => 'Сат',
        ],

        'minute_input' => [
            'label' => 'Минут',
        ],

        'second_input' => [
            'label' => 'Секунда',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'Нема отпремљених датотека',

        'actions' => [

            'download' => [
                'label' => 'Преузми',
            ],

            'open' => [
                'label' => 'Отвори у новој картици',
            ],

        ],

        'editor' => [

            'label' => 'Уређивач слике',

            'actions' => [

                'cancel' => [
                    'label' => 'Одустани',
                ],

                'drag_crop' => [
                    'label' => 'Повлачење за обрезивање',
                ],

                'drag_move' => [
                    'label' => 'Повлачење за премештање',
                ],

                'flip_horizontal' => [
                    'label' => 'Обрни слику хоризонтално',
                ],

                'flip_vertical' => [
                    'label' => 'Обрни слику вертикално',
                ],

                'move_down' => [
                    'label' => 'Помакни слику доле',
                ],

                'move_left' => [
                    'label' => 'Помакни слику лево',
                ],

                'move_right' => [
                    'label' => 'Помакни слику десно',
                ],

                'move_up' => [
                    'label' => 'Помакни слику горе',
                ],

                'reset' => [
                    'label' => 'Поништи',
                ],

                'rotate_left' => [
                    'label' => 'Окрени слику улево',
                ],

                'rotate_right' => [
                    'label' => 'Окрени слику удесно',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Постави однос ширине и висине на :ratio',
                ],

                'save' => [
                    'label' => 'Сачувај',
                ],

                'zoom_100' => [
                    'label' => 'Увећај слику на 100%',
                ],

                'zoom_in' => [
                    'label' => 'Повећај',
                ],

                'zoom_out' => [
                    'label' => 'Смањи',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Висина',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Ротација',
                    'unit' => 'deg',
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

                'label' => 'Однос ширине и висине',

                'no_fixed' => [
                    'label' => 'Слободно',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'Обрађивање SVG датотека није препоручљиво и може довести до губитка квалитета када се скалира.\nЈесте ли сигурни да желите наставити?',
                    'disabled' => 'Обрађивање SVG датотека је онемогућено јер може довести до губитка квалитета када се скалира.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Додај ред',
            ],

            'delete' => [
                'label' => 'Избриши ред',
            ],

            'move_down' => [
                'label' => 'Помакни доле',
            ],

            'move_up' => [
                'label' => 'Помакни горе',
            ],

            'reorder' => [
                'label' => 'Промени редослед реда',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Радње',
            ],

            'reorder' => [
                'label' => 'Промени редослед',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Кључ',
            ],

            'value' => [
                'label' => 'Вредност',
            ],

        ],

        'reordering' => [
            'row' => 'Ред',
            'position' => ':label, позиција :position од :count',
            'moved' => ':label: нова позиција :position од :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Датотеке морају бити типа: :values.',

        'file_attachments_max_size_message' => 'Датотека не сме бити већа од :max kb.',

        'tools' => [
            'attach_files' => 'Додај датотеке',
            'blockquote' => 'Цитат',
            'bold' => 'Подебљано',
            'bullet_list' => 'Листа',
            'code_block' => 'Блок кода',
            'heading' => 'Заглавље',
            'italic' => 'Накошено',
            'link' => 'Веза',
            'ordered_list' => 'Нумерисана листа',
            'redo' => 'Понови',
            'strike' => 'Прецртано',
            'table' => 'Таблица',
            'undo' => 'Поништи',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Изборник',

                'actions' => [

                    'select' => [
                        'label' => 'Изборник',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Да',
            'false' => 'Не',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Ставка',
            'position' => ':label, позиција :position од :count',
            'moved' => ':label: нова позиција :position од :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Радње',
            ],

            'reorder' => [
                'label' => 'Промени редослед',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Додај на :label',
            ],

            'add_between' => [
                'label' => 'Уметни између',
            ],

            'delete' => [
                'label' => 'Избриши',
            ],

            'clone' => [
                'label' => 'Клонирај',
            ],

            'reorder' => [
                'label' => 'Помакни',
            ],

            'move_down' => [
                'label' => 'Помакни доле',
            ],

            'move_up' => [
                'label' => 'Помакни горе',
            ],

            'collapse' => [
                'label' => 'Скупи',
            ],

            'expand' => [
                'label' => 'Прошири',
            ],

            'collapse_all' => [
                'label' => 'Скупи све',
            ],

            'expand_all' => [
                'label' => 'Прошири све',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Пошаљи датотеку',

                'modal' => [

                    'heading' => 'Слање датотеке',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'Датотека',
                                'existing' => 'Замени датотеку',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Алтернативни текст',
                                'existing' => 'Измена алтернативног текста',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Затвори панел',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Уметни',
                        ],

                        'save' => [
                            'label' => 'Сачувај',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Мрежа',

                'modal' => [

                    'heading' => 'Мрежа',

                    'form' => [

                        'preset' => [

                            'label' => 'Предефинисано',

                            'placeholder' => 'Ништа',

                            'options' => [
                                'two' => 'Један',
                                'three' => 'Три',
                                'four' => 'Четири',
                                'five' => 'Пет',
                                'two_start_third' => 'Два (почетак трећина)',
                                'two_end_third' => 'Два (крај трећина)',
                                'two_start_fourth' => 'Два (почетак четвртина)',
                                'two_end_fourth' => 'Два (крај четвртина)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Колоне',
                        ],

                        'from_breakpoint' => [

                            'label' => 'За величине екрана',

                            'options' => [
                                'default' => 'Све',
                                'sm' => 'Мале',
                                'md' => 'Средње',
                                'lg' => 'Велике',
                                'xl' => 'Екстра велике',
                                '2xl' => '2x екстра велике',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Две асиметричне колоне',
                        ],

                        'start_span' => [
                            'label' => 'Почетак распона',
                        ],

                        'end_span' => [
                            'label' => 'Крај распона',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Измени',

                'modal' => [

                    'heading' => 'Веза',

                    'form' => [

                        'url' => [
                            'label' => 'Интернет адреса',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Отвори у новом табу',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Боја текста',

                'modal' => [

                    'heading' => 'Боја текста',

                    'form' => [

                        'color' => [
                            'label' => 'Боја',

                            'options' => [
                                'slate' => 'Шкриљац',
                                'gray' => 'Сива',
                                'zinc' => 'Цинк',
                                'neutral' => 'Неутрална',
                                'stone' => 'Камена',
                                'mauve' => 'Лила',
                                'olive' => 'Маслинаста',
                                'mist' => 'Магла',
                                'taupe' => 'Тамнобеж',
                                'red' => 'Црвена',
                                'orange' => 'Наранџаста',
                                'amber' => 'Ћилибар',
                                'yellow' => 'Жута',
                                'lime' => 'Лимета',
                                'green' => 'Зелена',
                                'emerald' => 'Смарагдна',
                                'teal' => 'Плавозелена',
                                'cyan' => 'Цијан',
                                'sky' => 'Небескоплава',
                                'blue' => 'Плава',
                                'indigo' => 'Индиго',
                                'violet' => 'Љубичаста',
                                'purple' => 'Пурпурна',
                                'fuchsia' => 'Фуксија',
                                'pink' => 'Розе',
                                'rose' => 'Ружичаста',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Произвољна боја',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Избриши блок',
                ],

                'edit' => [
                    'label' => 'Уреди блок',
                ],

            ],

            'no_search_results_message' => 'Ниједан блок не одговара претрази.',

            'search_label' => 'Претражи блокове',

            'search_prompt' => 'Претражи блокове',

        ],

        'file_attachments_accepted_file_types_message' => 'Датотеке морају бити типа: :values.',

        'file_attachments_max_size_message' => 'Датотека не сме бити већа од :max kb.',

        'no_merge_tag_search_results_message' => 'Без резултата спојених ознака.',

        'mentions' => [
            'no_options_message' => 'Нема доступних опција.',
            'no_search_results_message' => 'Ниједан резултат не одговара претрази.',
            'search_prompt' => 'Почните да куцате за претрагу',
            'searching_message' => 'Претрага...',
        ],

        'toolbar' => [
            'label' => 'Трака с алатима уређивача',
        ],

        'tools' => [
            'align_center' => 'Центрирано',
            'align_end' => 'Десно поравнање',
            'align_justify' => 'Обострано поравнање',
            'align_start' => 'Лево поравнање',
            'attach_files' => 'Додај датотеке',
            'blockquote' => 'Цитат',
            'bold' => 'Подебљано',
            'bullet_list' => 'Листа',
            'clear_formatting' => 'Уклони форматирање',
            'code' => 'Код',
            'code_block' => 'Блок кода',
            'custom_blocks' => 'Прилагођен блок',
            'details' => 'Детаљи',
            'h1' => 'Наслов',
            'h2' => 'Заглавље',
            'h3' => 'Поднаслов',
            'h4' => 'Наслов 4',
            'h5' => 'Наслов 5',
            'h6' => 'Наслов 6',
            'grid' => 'Мрежа',
            'grid_delete' => 'Избриши мрежу',
            'highlight' => 'Означи',
            'horizontal_rule' => 'Хоризонтална линија',
            'italic' => 'Накошено',
            'lead' => 'Уводни текст',
            'link' => 'Веза',
            'merge_tags' => 'Спојене ознаке',
            'ordered_list' => 'Нумерисана листа',
            'paragraph' => 'Пасус',
            'redo' => 'Понови',
            'small' => 'Мали текст',
            'strike' => 'Прецртано',
            'subscript' => 'Индекс',
            'superscript' => 'Експонент',
            'table' => 'Табела',
            'table_delete' => 'Избриши табелу',
            'table_add_column_before' => 'Додај колону испред',
            'table_add_column_after' => 'Додај колону после',
            'table_delete_column' => 'Избриши колону',
            'table_add_row_before' => 'Додај ред изнад',
            'table_add_row_after' => 'Додај ред испод',
            'table_delete_row' => 'Избриши ред',
            'table_merge_cells' => 'Споји ћелије',
            'table_split_cell' => 'Раздели ћелију',
            'table_toggle_header_row' => 'Прикажи/скриј ред заглавља',
            'table_toggle_header_cell' => 'Укључи/искључи ћелију заглавља',
            'text_color' => 'Боја текста',
            'underline' => 'Подвучено',
            'undo' => 'Поништи',
        ],

        'uploading_file_message' => 'Отпремање датотеке...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Поништи избор',
            ],

            'create_option' => [

                'label' => 'Направи',

                'modal' => [

                    'heading' => 'Направи',

                    'actions' => [

                        'create' => [
                            'label' => 'Направи',
                        ],

                        'create_another' => [
                            'label' => 'Направи и додај још један',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Уреди',

                'modal' => [

                    'heading' => 'Уреди',

                    'actions' => [

                        'save' => [
                            'label' => 'Сачувај',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Уклони :label',
            ],

        ],

        'boolean' => [
            'true' => 'Да',
            'false' => 'Не',
        ],

        'error_message' => 'Опције није могуће учитати. Покушајте поново.',

        'loading_message' => 'Учитавање...',

        'max_items_message' => 'Само :count може бити изабрано.',

        'no_options_message' => 'Нема доступних опција.',

        'no_search_results_message' => 'Нема опција које одговарају претрази.',

        'placeholder' => 'Изабери опцију',

        'required_description' => 'Изаберите опцију.',

        'searching_message' => 'Претраживање...',

        'search_label' => 'Претрага',

        'search_prompt' => 'Почни куцати за претрагу...',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Избриши',
            ],

        ],

        'placeholder' => 'Нова ознака',

        'tag_added' => 'Додато: :tag',

        'tag_removed' => 'Уклоњено: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Копирај',
                'message' => 'Копирано',
            ],

            'hide_password' => [
                'label' => 'Сакриј лозинку',
            ],

            'show_password' => [
                'label' => 'Прикажи лозинку',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Изаберите бар једну опцију.',

        'boolean' => [
            'true' => 'Да',
            'false' => 'Не',
        ],

    ],

];
