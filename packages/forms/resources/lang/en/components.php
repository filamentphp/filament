<?php

declare(strict_types=1);

return [

    'builder' => [

        'reordering' => [
            'item' => 'Block',
            'position' => ':label, position :position of :count',
            'moved' => ':label moved to position :position of :count',
        ],

        'actions' => [

            'clone' => [
                'label' => 'Clone',
            ],

            'add' => [

                'label' => 'Add to :label',

                'modal' => [

                    'heading' => 'Add to :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Add',
                        ],

                    ],

                ],

            ],

            'add_between' => [

                'label' => 'Insert between blocks',

                'modal' => [

                    'heading' => 'Add to :label',

                    'actions' => [

                        'add' => [
                            'label' => 'Add',
                        ],

                    ],

                ],

            ],

            'delete' => [
                'label' => 'Delete',
            ],

            'edit' => [

                'label' => 'Edit',

                'modal' => [

                    'heading' => 'Edit block',

                    'actions' => [

                        'save' => [
                            'label' => 'Save changes',
                        ],

                    ],

                ],

            ],

            'reorder' => [
                'label' => 'Move',
            ],

            'move_down' => [
                'label' => 'Move down',
            ],

            'move_up' => [
                'label' => 'Move up',
            ],

            'collapse' => [
                'label' => 'Collapse',
            ],

            'expand' => [
                'label' => 'Expand',
            ],

            'collapse_all' => [
                'label' => 'Collapse all',
            ],

            'expand_all' => [
                'label' => 'Expand all',
            ],

        ],

        'block_picker' => [

            'no_search_results_message' => 'No blocks match your search.',

            'search_prompt' => 'Search blocks',

        ],

    ],

    'checkbox_list' => [

        'required_description' => 'Select at least one option.',

        'actions' => [

            'deselect_all' => [
                'label' => 'Deselect all',
            ],

            'select_all' => [
                'label' => 'Select all',
            ],

        ],

    ],

    'color_picker' => [

        'panel_label' => 'Color picker',

    ],

    'date_range_picker' => [

        'month_select' => [
            'label' => 'Month',
        ],

        'year_input' => [
            'label' => 'Year',
        ],

        'previous_month_button' => [
            'label' => 'Previous month',
        ],

        'next_month_button' => [
            'label' => 'Next month',
        ],

        'presets' => [

            'label' => 'Presets',

            'today' => [
                'label' => 'Today',
            ],

            'yesterday' => [
                'label' => 'Yesterday',
            ],

            'week_to_date' => [
                'label' => 'This week',
            ],

            'past_7_days' => [
                'label' => 'Past 7 days',
            ],

            'past_30_days' => [
                'label' => 'Past 30 days',
            ],

            'month_to_date' => [
                'label' => 'This month',
            ],

            'previous_month' => [
                'label' => 'Previous month',
            ],

            'year_to_date' => [
                'label' => 'This year',
            ],

        ],

    ],

    'date_time_picker' => [

        'month_select' => [
            'label' => 'Month',
        ],

        'year_input' => [
            'label' => 'Year',
        ],

        'hour_input' => [
            'label' => 'Hour',
        ],

        'minute_input' => [
            'label' => 'Minute',
        ],

        'second_input' => [
            'label' => 'Second',
        ],

    ],

    'file_upload' => [

        'placeholder' => 'No files uploaded',

        'actions' => [

            'download' => [
                'label' => 'Download',
            ],

            'open' => [
                'label' => 'Open in new tab',
            ],

        ],

        'editor' => [

            'label' => 'Image editor',

            'actions' => [

                'cancel' => [
                    'label' => 'Cancel',
                ],

                'drag_crop' => [
                    'label' => 'Drag mode "crop"',
                ],

                'drag_move' => [
                    'label' => 'Drag mode "move"',
                ],

                'flip_horizontal' => [
                    'label' => 'Flip image horizontally',
                ],

                'flip_vertical' => [
                    'label' => 'Flip image vertically',
                ],

                'move_down' => [
                    'label' => 'Move image down',
                ],

                'move_left' => [
                    'label' => 'Move image to left',
                ],

                'move_right' => [
                    'label' => 'Move image to right',
                ],

                'move_up' => [
                    'label' => 'Move image up',
                ],

                'reset' => [
                    'label' => 'Reset',
                ],

                'rotate_left' => [
                    'label' => 'Rotate image to left',
                ],

                'rotate_right' => [
                    'label' => 'Rotate image to right',
                ],

                'set_aspect_ratio' => [
                    'label' => 'Set aspect ratio to :ratio',
                ],

                'save' => [
                    'label' => 'Save',
                ],

                'zoom_100' => [
                    'label' => 'Zoom image to 100%',
                ],

                'zoom_in' => [
                    'label' => 'Zoom in',
                ],

                'zoom_out' => [
                    'label' => 'Zoom out',
                ],

            ],

            'fields' => [

                'height' => [
                    'label' => 'Height',
                    'unit' => 'px',
                ],

                'rotation' => [
                    'label' => 'Rotation',
                    'unit' => 'deg',
                ],

                'width' => [
                    'label' => 'Width',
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

                'label' => 'Aspect ratios',

                'no_fixed' => [
                    'label' => 'Free',
                ],

            ],

            'svg' => [

                'messages' => [
                    'confirmation' => 'Editing SVG files is not recommended as it can result in quality loss when scaling.\n Are you sure you want to continue?',
                    'disabled' => 'Editing SVG files is disabled as it can result in quality loss when scaling.',
                ],

            ],

        ],

    ],

    'key_value' => [

        'actions' => [

            'add' => [
                'label' => 'Add row',
            ],

            'delete' => [
                'label' => 'Delete row',
            ],

            'move_down' => [
                'label' => 'Move down',
            ],

            'move_up' => [
                'label' => 'Move up',
            ],

            'reorder' => [
                'label' => 'Reorder row',
            ],

        ],

        'columns' => [

            'actions' => [
                'label' => 'Actions',
            ],

            'reorder' => [
                'label' => 'Reorder',
            ],

        ],

        'fields' => [

            'key' => [
                'label' => 'Key',
            ],

            'value' => [
                'label' => 'Value',
            ],

        ],

        'reordering' => [
            'row' => 'Row',
            'position' => ':label, position :position of :count',
            'moved' => ':label moved to position :position of :count',
        ],

    ],

    'markdown_editor' => [

        'file_attachments_accepted_file_types_message' => 'Uploaded files must be of type: :values.',

        'file_attachments_max_size_message' => 'Uploaded files must not be greater than :max kilobytes.',

        'tools' => [
            'attach_files' => 'Attach files',
            'blockquote' => 'Blockquote',
            'bold' => 'Bold',
            'bullet_list' => 'Bullet list',
            'code_block' => 'Code block',
            'heading' => 'Heading',
            'italic' => 'Italic',
            'link' => 'Link',
            'ordered_list' => 'Numbered list',
            'redo' => 'Redo',
            'strike' => 'Strikethrough',
            'table' => 'Table',
            'undo' => 'Undo',
        ],

    ],

    'modal_table_select' => [

        'actions' => [

            'select' => [

                'label' => 'Select',

                'actions' => [

                    'select' => [
                        'label' => 'Select',
                    ],

                ],

            ],

        ],

    ],

    'radio' => [

        'boolean' => [
            'true' => 'Yes',
            'false' => 'No',
        ],

    ],

    'repeater' => [

        'reordering' => [
            'item' => 'Item',
            'position' => ':label, position :position of :count',
            'moved' => ':label moved to position :position of :count',
        ],

        'columns' => [

            'actions' => [
                'label' => 'Actions',
            ],

            'reorder' => [
                'label' => 'Reorder',
            ],

        ],

        'actions' => [

            'add' => [
                'label' => 'Add to :label',
            ],

            'add_between' => [
                'label' => 'Insert between',
            ],

            'delete' => [
                'label' => 'Delete',
            ],

            'clone' => [
                'label' => 'Clone',
            ],

            'reorder' => [
                'label' => 'Move',
            ],

            'move_down' => [
                'label' => 'Move down',
            ],

            'move_up' => [
                'label' => 'Move up',
            ],

            'collapse' => [
                'label' => 'Collapse',
            ],

            'expand' => [
                'label' => 'Expand',
            ],

            'collapse_all' => [
                'label' => 'Collapse all',
            ],

            'expand_all' => [
                'label' => 'Expand all',
            ],

        ],

    ],

    'rich_editor' => [

        'actions' => [

            'attach_files' => [

                'label' => 'Upload file',

                'modal' => [

                    'heading' => 'Upload file',

                    'form' => [

                        'file' => [

                            'label' => [
                                'new' => 'File',
                                'existing' => 'Replace file',
                            ],

                        ],

                        'alt' => [

                            'label' => [
                                'new' => 'Alt text',
                                'existing' => 'Change alt text',
                            ],

                        ],

                    ],

                ],

            ],

            'close_panel' => [
                'label' => 'Close panel',
            ],

            'custom_block' => [

                'modal' => [

                    'actions' => [

                        'insert' => [
                            'label' => 'Insert',
                        ],

                        'save' => [
                            'label' => 'Save',
                        ],

                    ],

                ],

            ],

            'grid' => [

                'label' => 'Grid',

                'modal' => [

                    'heading' => 'Grid',

                    'form' => [

                        'preset' => [

                            'label' => 'Preset',

                            'placeholder' => 'None',

                            'options' => [
                                'two' => 'Two',
                                'three' => 'Three',
                                'four' => 'Four',
                                'five' => 'Five',
                                'two_start_third' => 'Two (Start Third)',
                                'two_end_third' => 'Two (End Third)',
                                'two_start_fourth' => 'Two (Start Fourth)',
                                'two_end_fourth' => 'Two (End Fourth)',
                            ],
                        ],

                        'columns' => [
                            'label' => 'Columns',
                        ],

                        'from_breakpoint' => [

                            'label' => 'From breakpoint',

                            'options' => [
                                'default' => 'All',
                                'sm' => 'Small',
                                'md' => 'Medium',
                                'lg' => 'Large',
                                'xl' => 'Extra large',
                                '2xl' => 'Two extra large',
                            ],

                        ],

                        'is_asymmetric' => [
                            'label' => 'Two asymmetric columns',
                        ],

                        'start_span' => [
                            'label' => 'Start span',
                        ],

                        'end_span' => [
                            'label' => 'End span',
                        ],

                    ],

                ],

            ],

            'link' => [

                'label' => 'Link',

                'modal' => [

                    'heading' => 'Link',

                    'form' => [

                        'url' => [
                            'label' => 'URL',
                        ],

                        'should_open_in_new_tab' => [
                            'label' => 'Open in new tab',
                        ],

                    ],

                ],

            ],

            'text_color' => [

                'label' => 'Text color',

                'modal' => [

                    'heading' => 'Text color',

                    'form' => [

                        'color' => [
                            'label' => 'Color',

                            'options' => [
                                'slate' => 'Slate',
                                'gray' => 'Gray',
                                'zinc' => 'Zinc',
                                'neutral' => 'Neutral',
                                'stone' => 'Stone',
                                'mauve' => 'Mauve',
                                'olive' => 'Olive',
                                'mist' => 'Mist',
                                'taupe' => 'Taupe',
                                'red' => 'Red',
                                'orange' => 'Orange',
                                'amber' => 'Amber',
                                'yellow' => 'Yellow',
                                'lime' => 'Lime',
                                'green' => 'Green',
                                'emerald' => 'Emerald',
                                'teal' => 'Teal',
                                'cyan' => 'Cyan',
                                'sky' => 'Sky',
                                'blue' => 'Blue',
                                'indigo' => 'Indigo',
                                'violet' => 'Violet',
                                'purple' => 'Purple',
                                'fuchsia' => 'Fuchsia',
                                'pink' => 'Pink',
                                'rose' => 'Rose',
                            ],
                        ],

                        'custom_color' => [
                            'label' => 'Custom color',
                        ],

                    ],

                ],

            ],

        ],

        'custom_blocks' => [

            'actions' => [

                'delete' => [
                    'label' => 'Delete block',
                ],

                'edit' => [
                    'label' => 'Edit block',
                ],

            ],

            'no_search_results_message' => 'No blocks match your search.',

            'search_label' => 'Search blocks',

            'search_prompt' => 'Search blocks',

        ],

        'file_attachments_accepted_file_types_message' => 'Uploaded files must be of type: :values.',

        'file_attachments_max_size_message' => 'Uploaded files must not be greater than :max kilobytes.',

        'no_merge_tag_search_results_message' => 'No merge tag results.',

        'mentions' => [
            'no_options_message' => 'No options available.',
            'no_search_results_message' => 'No results match your search.',
            'search_prompt' => 'Start typing to search',
            'searching_message' => 'Searching...',
        ],

        'toolbar' => [
            'label' => 'Editor toolbar',
        ],

        'tools' => [
            'align_center' => 'Align center',
            'align_end' => 'Align end',
            'align_justify' => 'Align justify',
            'align_start' => 'Align start',
            'attach_files' => 'Attach files',
            'blockquote' => 'Blockquote',
            'bold' => 'Bold',
            'bullet_list' => 'Bullet list',
            'clear_formatting' => 'Clear formatting',
            'code' => 'Code',
            'code_block' => 'Code block',
            'custom_blocks' => 'Blocks',
            'details' => 'Details',
            'h1' => 'Title',
            'h2' => 'Heading 2',
            'h3' => 'Heading 3',
            'h4' => 'Heading 4',
            'h5' => 'Heading 5',
            'h6' => 'Heading 6',
            'grid' => 'Grid',
            'grid_delete' => 'Delete grid',
            'highlight' => 'Highlight',
            'horizontal_rule' => 'Horizontal rule',
            'italic' => 'Italic',
            'lead' => 'Lead text',
            'link' => 'Link',
            'merge_tags' => 'Merge tags',
            'ordered_list' => 'Numbered list',
            'paragraph' => 'Paragraph',
            'redo' => 'Redo',
            'small' => 'Small text',
            'strike' => 'Strikethrough',
            'subscript' => 'Subscript',
            'superscript' => 'Superscript',
            'table' => 'Table',
            'table_delete' => 'Delete table',
            'table_add_column_before' => 'Add column before',
            'table_add_column_after' => 'Add column after',
            'table_delete_column' => 'Delete column',
            'table_add_row_before' => 'Add row above',
            'table_add_row_after' => 'Add row below',
            'table_delete_row' => 'Delete row',
            'table_merge_cells' => 'Merge cells',
            'table_split_cell' => 'Split cell',
            'table_toggle_header_row' => 'Toggle header row',
            'table_toggle_header_cell' => 'Toggle header cell',
            'text_color' => 'Text color',
            'underline' => 'Underline',
            'undo' => 'Undo',
        ],

        'uploading_file_message' => 'Uploading file...',

    ],

    'select' => [

        'actions' => [

            'clear' => [
                'label' => 'Clear selection',
            ],

            'create_option' => [

                'label' => 'Create',

                'modal' => [

                    'heading' => 'Create',

                    'actions' => [

                        'create' => [
                            'label' => 'Create',
                        ],

                        'create_another' => [
                            'label' => 'Create & create another',
                        ],

                    ],

                ],

            ],

            'edit_option' => [

                'label' => 'Edit',

                'modal' => [

                    'heading' => 'Edit',

                    'actions' => [

                        'save' => [
                            'label' => 'Save',
                        ],

                    ],

                ],

            ],

            'remove_option' => [
                'label' => 'Remove :label',
            ],

        ],

        'boolean' => [
            'true' => 'Yes',
            'false' => 'No',
        ],

        'error_message' => 'The options could not be loaded. Please try again.',

        'loading_message' => 'Loading...',

        'max_items_message' => 'Only :count can be selected.',

        'no_options_message' => 'No options available.',

        'no_search_results_message' => 'No options match your search.',

        'placeholder' => 'Select an option',

        'required_description' => 'Select an option.',

        'searching_message' => 'Searching...',

        'search_label' => 'Search',

        'search_prompt' => 'Start typing to search',

    ],

    'tags_input' => [

        'actions' => [

            'delete' => [
                'label' => 'Delete',
            ],

        ],

        'placeholder' => 'New tag',

        'tag_added' => 'Added: :tag',

        'tag_removed' => 'Removed: :tag',

    ],

    'text_input' => [

        'actions' => [

            'copy' => [
                'label' => 'Copy',
                'message' => 'Copied',
            ],

            'hide_password' => [
                'label' => 'Hide password',
            ],

            'show_password' => [
                'label' => 'Show password',
            ],

        ],

    ],

    'toggle_buttons' => [

        'required_description' => 'Select at least one option.',

        'boolean' => [
            'true' => 'Yes',
            'false' => 'No',
        ],

    ],

];
