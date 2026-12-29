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
            'rejected' => 'The server didn\'t accept this file.',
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
        'search_failed' => 'The search failed.',
        'search_label' => 'Search :label',
        'search_placeholder' => 'Search…',
        'search_prompt' => 'Start typing to search',
        'searching_message' => 'Searching...',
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
];
