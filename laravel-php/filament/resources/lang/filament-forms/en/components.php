<?php

return [
    'builder' => [
        'between_items' => 'blocks :first and :second of :label',
        'item_actions' => 'Actions for :position',
        'item_position' => 'block :position of :label',
        'messages' => [
            'busy' => 'Wait for the current change to finish.',
            'unavailable' => 'This change could not be applied. It may no longer be available.',
        ],
        'reordering' => [
            'drag' => 'Drag to reorder',
            'instructions' => 'Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel.',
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
                'label' => 'Insert between',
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
        'actions' => [
            'deselect_all' => [
                'label' => 'Deselect all',
            ],
            'select_all' => [
                'label' => 'Select all',
            ],
        ],
        'relationship_limit_message' => 'This list has more than :limit options, so you can’t change it here. Saving other changes leaves its links unchanged.',
    ],
    'color_picker' => [
        'actions' => [
            'eye_dropper' => [
                'label' => 'Pick a color from the screen',
            ],
            'open' => [
                'label' => 'Open the color picker for :label',
            ],
        ],
        'alpha' => [
            'label' => 'Opacity',
        ],
        'area' => [
            'label' => 'Saturation and brightness',
            'value' => 'Saturation :saturation%, brightness :brightness%',
        ],
        'hue' => [
            'label' => 'Hue',
            'value' => ':count degree|:count degrees',
        ],
        'panel_label' => 'Color picker',
        'preset_colors' => [
            'label' => 'Preset colors',
        ],
    ],
    'date_range_picker' => [
        'placeholder' => 'Select a date range',
        'validation' => [
            'min_days' => 'The minimum number of days is :min.',
            'max_days' => 'The maximum number of days is :max.',
        ],
        'presets' => [
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'week_to_date' => 'Week to date',
            'past_seven_days' => 'Past seven days',
            'past_thirty_days' => 'Past thirty days',
            'month_to_date' => 'Month to date',
            'previous_month' => 'Previous month',
            'year_to_date' => 'Year to date',
        ],
    ],
    'date_time_picker' => [
        'actions' => [
            'previous_month' => [
                'label' => 'Previous month',
            ],
            'next_month' => [
                'label' => 'Next month',
            ],
            'clear' => [
                'label' => 'Clear :label',
            ],
        ],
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
        'placeholder' => 'Select a date',
        'time_placeholder' => 'Select a time',
        'date_time_placeholder' => 'Select a date and time',
    ],
    'file_upload' => [
        'actions' => [
            'cancel' => [
                'label' => 'Cancel',
            ],
            'dismiss' => [
                'label' => 'Dismiss',
            ],
            'download' => [
                'aria_label' => 'Download :name',
                'label' => 'Download',
            ],
            'download_file' => [
                'label' => 'Download file',
            ],
            'edit' => [
                'aria_label' => 'Edit :name',
                'label' => 'Edit image',
            ],
            'edit_again' => [
                'label' => 'Edit again',
            ],
            'move_earlier' => [
                'label' => 'Move earlier',
            ],
            'move_later' => [
                'label' => 'Move later',
            ],
            'open' => [
                'aria_label' => 'Open :name',
                'label' => 'Open in a new tab',
            ],
            'open_file' => [
                'label' => 'Open file',
            ],
            'remove' => [
                'aria_label' => 'Remove :name',
                'label' => 'Remove',
            ],
            'reorder' => [
                'description' => 'Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel. Enter opens the menu.',
                'label' => 'Reorder :name',
                'tooltip' => 'Drag to reorder or click for options',
            ],
            'retry' => [
                'label' => 'Retry',
            ],
            'retry_details' => [
                'label' => 'Retry file details',
            ],
            'retry_preview' => [
                'label' => 'Retry preview',
            ],
        ],
        'announcements' => [
            'accepted' => ':count file accepted.|:count files accepted.',
            'rejected' => ':count file rejected.|:count files rejected.',
            'removed' => ':count file removed.|:count files removed.',
        ],
        'attachment' => 'Attachment',
        'count' => ':count of :max',
        'drop_hint' => 'or drag and drop',
        'editor' => [
            'actions' => [
                'apply' => [
                    'label' => 'Apply',
                ],
                'cancel' => [
                    'label' => 'Cancel',
                ],
                'flip_horizontal' => [
                    'label' => 'Flip horizontally',
                ],
                'flip_vertical' => [
                    'label' => 'Flip vertically',
                ],
                'move_down' => [
                    'label' => 'Move down',
                ],
                'move_left' => [
                    'label' => 'Move left',
                ],
                'move_right' => [
                    'label' => 'Move right',
                ],
                'move_up' => [
                    'label' => 'Move up',
                ],
                'reset' => [
                    'label' => 'Reset',
                ],
                'rotate_left' => [
                    'label' => 'Rotate left',
                ],
                'rotate_right' => [
                    'label' => 'Rotate right',
                ],
                'zoom_in' => [
                    'label' => 'Zoom in',
                ],
                'zoom_out' => [
                    'label' => 'Zoom out',
                ],
                'zoom_reset' => [
                    'aria_label' => ':zoom%, zoom to 100%',
                    'label' => 'Zoom to 100%',
                ],
            ],
            'adjustments' => 'Image adjustments',
            'aspect_ratio' => 'Aspect ratio',
            'crop_description' => ':width by :height pixels, at :x, :y',
            'drag_mode' => 'Drag mode',
            'drag_modes' => [
                'box' => 'Crop box',
                'frame' => 'Pan image',
            ],
            'errors' => [
                'apply' => 'Unable to apply this crop. Try a smaller selection.',
                'draw' => 'Unable to draw the image.',
                'export' => 'This browser cannot save this image format. Choose another format or use a different browser.',
                'invalid' => 'Choose a valid image.',
                'load' => 'Unable to load this image.',
                'rotate' => 'Unable to rotate this image.',
            ],
            'fields' => [
                'height' => 'Height',
                'rotation' => 'Rotation',
                'width' => 'Width',
                'x' => 'X',
                'y' => 'Y',
            ],
            'free' => 'Free',
            'handle_role' => 'resize handle',
            'handles' => [
                'e' => 'Right edge',
                'n' => 'Top edge',
                'ne' => 'Top right corner',
                'nw' => 'Top left corner',
                's' => 'Bottom edge',
                'se' => 'Bottom right corner',
                'sw' => 'Bottom left corner',
                'w' => 'Left edge',
            ],
            'heading' => [
                'crop' => 'Crop image',
                'edit' => 'Edit image',
            ],
            'instructions' => [
                'box' => 'Drag the box or its handles, or use the arrow keys to adjust them.',
                'frame' => 'Drag the image or use the arrow keys to position it in the frame.',
            ],
            'move_image' => 'Move image',
            'move_selection' => 'Move selection',
            'output_size' => ':width × :height px',
            'pixels' => 'px',
            'precision' => 'Precision',
            'selection' => 'Crop selection',
            'selection_role' => 'crop area',
            'status' => [
                'applying' => 'Applying changes',
                'loading' => 'Loading image…',
                'rotating' => 'Rotating image…',
            ],
            'svg_conversion' => 'Applying this edit converts the SVG to a PNG.',
            'transform_image' => 'Transform image',
            'zoom' => 'Zoom',
        ],
        'errors' => [
            'connection' => 'Check your connection and try again.',
            'expired' => 'Your session expired. Refresh the page and try again.',
            'invalid' => 'Choose a :types file up to :limit.',
            'name' => 'Choose a shorter file name without slashes or control characters.',
            'preview' => 'Preview unavailable.',
            'rejected' => "The server didn't accept this file.",
            'retry_after' => 'Try again in :delay.',
            'too_large' => 'File exceeds :size.',
            'too_many_files' => 'Choose up to :count files.',
            'too_many_requests' => 'Too many requests.',
            'too_many_uploads' => 'Too many uploads at once.',
            'too_small' => 'Choose a file of at least :size.',
            'unavailable' => 'File unavailable.',
        ],
        'file_position' => 'file :position',
        'image' => 'Image',
        'limit_reached' => 'File limit reached',
        'multiple_placeholder' => 'Choose files',
        'or' => 'or',
        'per_file' => ':limit per file',
        'placeholder' => 'Choose file',
        'status' => [
            'editing' => 'Editing…',
            'link_ready' => 'Link ready.',
            'loading' => 'Loading file…',
            'preparing' => 'Preparing…',
            'queued' => 'Waiting…',
            'ready' => 'Waiting to edit…',
        ],
        'svg_to_png' => 'SVG to PNG',
        'upload_failed_message' => 'Upload failed.',
        'uploading_message' => 'Uploading file...',
    ],
    'form' => [
        'actions' => [
            'save' => [
                'label' => 'Save',
            ],
        ],
        'notifications' => [
            'saved' => [
                'title' => 'Saved',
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
            'reorder' => [
                'label' => 'Reorder row',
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
    ],
    'radio' => [
        'boolean' => [
            'false' => 'No',
            'true' => 'Yes',
        ],
    ],
    'repeater' => [
        'actions' => [
            'add' => [
                'label' => 'Add to :label',
            ],
            'add_between' => [
                'label' => 'Insert between',
            ],
            'clone' => [
                'label' => 'Clone',
            ],
            'collapse' => [
                'label' => 'Collapse',
            ],
            'collapse_all' => [
                'label' => 'Collapse all',
            ],
            'delete' => [
                'label' => 'Delete',
            ],
            'expand' => [
                'label' => 'Expand',
            ],
            'expand_all' => [
                'label' => 'Expand all',
            ],
            'move_down' => [
                'label' => 'Move down',
            ],
            'move_up' => [
                'label' => 'Move up',
            ],
            'reorder' => [
                'label' => 'Move',
            ],
        ],
        'between_items' => 'items :first and :second of :label',
        'columns' => [
            'actions' => [
                'label' => 'Actions',
            ],
        ],
        'empty' => 'No items',
        'item_actions' => 'Actions for :position',
        'item_position' => 'item :position of :label',
        'messages' => [
            'busy' => 'Wait for the current change to finish.',
            'unavailable' => 'This change could not be applied. It may no longer be available.',
        ],
        'reordering' => [
            'drag' => 'Drag to reorder',
            'instructions' => 'Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel.',
            'item' => 'item :position',
        ],
    ],
    'rich_editor' => [
        'actions' => [
            'apply' => [
                'label' => 'Apply',
            ],
            'attach_files' => [
                'modal' => [
                    'form' => [
                        'alt' => [
                            'label' => 'Alternative text',
                        ],
                        'width' => [
                            'label' => 'Width (pixels)',
                        ],
                    ],
                    'heading' => 'Edit image',
                ],
            ],
            'close_panel' => ['label' => 'Close panel'],
            'custom_block' => [
                'modal' => [
                    'actions' => [
                        'insert' => ['label' => 'Insert'],
                        'save' => ['label' => 'Save'],
                    ],
                ],
            ],
            'grid' => [
                'modal' => [
                    'form' => [
                        'columns' => [
                            'label' => 'Columns',
                        ],
                        'end_span' => [
                            'label' => 'End span',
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
                        'preset' => [
                            'label' => 'Preset',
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
                            'placeholder' => 'None',
                        ],
                        'start_span' => [
                            'label' => 'Start span',
                        ],
                    ],
                    'heading' => 'Grid',
                ],
            ],
            'link' => [
                'modal' => [
                    'form' => [
                        'should_open_in_new_tab' => [
                            'label' => 'Open in a new tab',
                        ],
                        'url' => [
                            'label' => 'URL',
                        ],
                    ],
                    'heading' => 'Link',
                ],
            ],
            'text_color' => [
                'modal' => [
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
                    'heading' => 'Text color',
                ],
            ],
        ],
        'custom_blocks' => [
            'actions' => [
                'clear_search' => ['label' => 'Clear search'],
                'delete' => ['label' => 'Delete block'],
                'edit' => ['label' => 'Edit block'],
                'move_down' => ['label' => 'Move block down'],
                'move_up' => ['label' => 'Move block up'],
            ],
            'no_search_results_message' => 'No blocks match your search.',
            'preview_failed' => 'Could not load the block preview.',
            'search_label' => 'Search blocks',
            'search_prompt' => 'Search blocks',
            'unavailable' => 'Block unavailable',
        ],
        'details' => [
            'collapse' => 'Collapse details content',
            'expand' => 'Expand details content',
        ],
        'image_unavailable' => 'Image unavailable',
        'mentions' => [
            'label' => 'Mentions',
            'no_options_message' => 'No options available.',
            'no_search_results_message' => 'No results match your search.',
            'search_failed' => 'Could not load mentions. Try again.',
            'search_prompt' => 'Start typing to search',
            'searching_message' => 'Searching…',
        ],
        'no_merge_tag_search_results_message' => 'No merge tags match your search.',
        'toolbar' => [
            'contextual_label' => 'Contextual formatting',
            'label' => 'Formatting',
        ],
        'tools' => [
            'align_center' => 'Align center',
            'align_end' => 'Align end',
            'align_justify' => 'Justify',
            'align_start' => 'Align start',
            'attach_files' => 'Attach files',
            'blockquote' => 'Blockquote',
            'bold' => 'Bold',
            'bullet_list' => 'Bullet list',
            'clear_formatting' => 'Clear formatting',
            'code' => 'Inline code',
            'code_block' => 'Code block',
            'custom_blocks' => 'Blocks',
            'details' => 'Details',
            'edit_image' => 'Edit image',
            'grid' => 'Insert grid',
            'grid_add_column_after' => 'Add column after',
            'grid_add_column_before' => 'Add column before',
            'grid_delete' => 'Delete grid',
            'grid_delete_column' => 'Delete column',
            'h1' => 'Heading 1',
            'h2' => 'Heading 2',
            'h3' => 'Heading 3',
            'h4' => 'Heading 4',
            'h5' => 'Heading 5',
            'h6' => 'Heading 6',
            'highlight' => 'Highlight',
            'horizontal_rule' => 'Horizontal rule',
            'italic' => 'Italic',
            'lead' => 'Lead',
            'link' => 'Link',
            'merge_tags' => 'Merge tags',
            'ordered_list' => 'Numbered list',
            'paragraph' => 'Paragraph',
            'redo' => 'Redo',
            'replace_image' => 'Replace image',
            'small' => 'Small text',
            'strike' => 'Strikethrough',
            'subscript' => 'Subscript',
            'superscript' => 'Superscript',
            'table' => 'Insert table',
            'table_add_column_after' => 'Add column after',
            'table_add_column_before' => 'Add column before',
            'table_add_row_after' => 'Add row after',
            'table_add_row_before' => 'Add row before',
            'table_delete' => 'Delete table',
            'table_delete_column' => 'Delete column',
            'table_delete_row' => 'Delete row',
            'table_merge_cells' => 'Merge cells',
            'table_split_cell' => 'Split cell',
            'table_toggle_header_cell' => 'Toggle header cell',
            'table_toggle_header_row' => 'Toggle header row',
            'text_color' => 'Text color',
            'underline' => 'Underline',
            'undo' => 'Undo',
        ],
        'uploading_file_message' => 'Uploading file...',
    ],
    'modal_table_select' => [
        'actions' => [
            'select' => [
                'label' => 'Select',
                'actions' => [
                    'select' => ['label' => 'Select'],
                ],
            ],
        ],
    ],
    'select' => [
        'actions' => [
            'clear' => [
                'label' => 'Clear :label',
            ],
            'continue' => [
                'description' => 'Press Page Down to continue.',
                'label' => 'Continue',
            ],
            'create_option' => [
                'label' => 'Create',
                'modal' => [
                    'actions' => [
                        'create' => [
                            'label' => 'Create',
                        ],
                        'create_another' => [
                            'label' => 'Create & create another',
                        ],
                    ],
                    'heading' => 'Create',
                ],
            ],
            'edit_option' => [
                'label' => 'Edit',
                'modal' => [
                    'actions' => [
                        'save' => [
                            'label' => 'Save',
                        ],
                    ],
                    'heading' => 'Edit',
                ],
            ],
            'remove_option' => [
                'label' => 'Remove :label',
            ],
            'retry' => [
                'description' => 'Press Page Down to retry.',
                'label' => 'Retry',
            ],
        ],
        'announcements' => [
            'end_of_results' => ':total result. End of results.|:total results. End of results.',
            'loaded' => ':total result|:total results',
            'loading' => 'Loading',
            'more_available' => ':total result loaded. More available.|:total results loaded. More available.',
            'no_results' => 'No results',
            'removed' => ':label removed',
            'results' => ':count result|:count results',
        ],
        'boolean' => [
            'false' => 'No',
            'true' => 'Yes',
        ],
        'error_message' => 'The search failed. Try again.',
        'load_failed' => 'Could not load options.',
        'loading_options' => 'Loading options...',
        'max_items_message' => 'Only :count can be selected.',
        'no_new_matches' => 'No new matches.',
        'no_options_message' => 'No options available.',
        'no_search_results_message' => 'No options match your search.',
        'page_down' => 'Page Down',
        'placeholder' => 'Select an option',
        'relationship_limit_message' => 'You can’t edit more than :limit links here. Saving other changes leaves these links unchanged.',
        'search_failed' => 'The search failed.',
        'search_label' => 'Search :label',
        'search_placeholder' => 'Search…',
        'search_prompt' => 'Start typing to search',
        'searching_message' => 'Searching...',
    ],
    'tags_input' => [
        'actions' => [
            'delete' => [
                'label' => 'Delete :tag',
            ],
        ],
        'placeholder' => 'New tag',
        'reordering' => [
            'drag' => 'Drag to reorder',
            'instructions' => 'Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel.',
            'position' => ':label, position :position of :count',
        ],
        'suggestions' => ':count suggestion|:count suggestions',
        'tag_added' => 'Added: :tag',
        'tag_removed' => 'Removed: :tag',
    ],
    'text_input' => [
        'actions' => [
            'copy' => [
                'message' => 'Copied',
            ],
            'decrease' => [
                'label' => 'Decrease :label',
            ],
            'increase' => [
                'label' => 'Increase :label',
            ],
            'show_password' => [
                'label' => 'Show password',
            ],
        ],
        'max_length' => 'Use at most :count characters.',
        'min_length' => 'Use at least :count characters.',
    ],
    'toggle_buttons' => [
        'boolean' => [
            'false' => 'No',
            'true' => 'Yes',
        ],
    ],
];
