<?php

return [
    'actions' => [
        'column_manager' => [
            'label' => 'Columns',
        ],
        'disable_reordering' => [
            'label' => 'Finish reordering records',
        ],
        'enable_reordering' => [
            'label' => 'Reorder records',
        ],
        'filter' => [
            'label' => 'Filters',
        ],
        'group' => [
            'label' => 'Group',
        ],
        'move_record_down' => [
            'label' => 'Move :label down',
        ],
        'move_record_up' => [
            'label' => 'Move :label up',
        ],
        'open' => [
            'label' => 'Open record',
        ],
        'reorder_record' => [
            'label' => 'Reorder item :key',
        ],
        'toggle_record_content' => [
            'label' => 'Expand/collapse item :key',
        ],
    ],
    'reorder_indicator' => 'Drag and drop the records into order.',
    'reordering' => [
        'conflict' => 'The order has changed. Refresh and try again.',
        'failure' => "Couldn't save the order.",
        'instructions' => 'Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel.',
        'position' => ':label, position :position of :count.',
        'saving' => 'Saving order...',
        'unavailable' => "These records can't be reordered.",
    ],
    'bulk_actions' => [
        'counts' => [
            'completed' => ':count completed',
            'failed' => ':count failed',
            'rejected' => ':count rejected',
            'unattempted' => ':count unattempted',
            'unknown' => ':count unknown',
        ],
        'feedback' => [
            'incomplete' => ':completed of :count records completed. Review the results by record before continuing.',
            'unknown' => "We couldn't confirm the outcome for every record. Check the results before making more changes.",
        ],
        'finished' => 'Bulk action finished: :summary.',
        'finished_and_cleared' => 'Bulk action finished: :summary. Selection cleared.',
        'heading' => 'Bulk action results: :summary',
        'pagination' => [
            'label' => 'Bulk action results for :table',
        ],
        'record' => 'Record :key',
        'separator' => ', ',
        'statuses' => [
            'completed' => 'Completed',
            'failed' => 'Failed',
            'rejected' => 'Rejected',
            'unattempted' => 'Unattempted',
            'unknown' => 'Unknown',
        ],
    ],
    'column_manager' => [
        'actions' => [
            'apply' => [
                'label' => 'Apply columns',
            ],
            'move_down' => [
                'label' => 'Move :column down',
            ],
            'move_up' => [
                'label' => 'Move :column up',
            ],
            'reset' => [
                'label' => 'Reset',
            ],
        ],
        'heading' => 'Columns',
        'position' => 'Position :position of :count.',
        'position_in_group' => 'Position :position of :count in :group.',
        'reordered' => ':column moved to position :position of :count.',
        'reordered_deferred' => ':column moved to position :position of :count. Apply columns to save your changes.',
        'reordered_in_group' => ':column moved to position :position of :count in :group.',
        'reordered_in_group_deferred' => ':column moved to position :position of :count in :group. Apply columns to save your changes.',
    ],
    'columns' => [
        'editable' => [
            'failure' => 'Could not confirm the save. Refresh the page to check the result before making more changes.',
            'label' => ':column :record',
            'saved' => 'Saved',
            'saved_for' => ':label: Saved',
            'saving' => 'Saving…',
            'unavailable' => 'This record has changed or is no longer available. Refresh the page to continue.',
        ],
        'icon' => [
            'boolean' => [
                'false' => 'No',
                'true' => 'Yes',
            ],
        ],
        'image' => [
            'remaining_images' => ':count more image|:count more images',
        ],
        'text' => [
            'actions' => [
                'collapse_list' => 'Show :count less',
                'expand_list' => 'Show :count more',
            ],
            'more_list_items' => 'and :count more',
            'remaining_list_items' => ':count more',
        ],
    ],
    'default_model_label' => 'record',
    'default_plural_model_label' => 'records',
    'empty' => [
        'heading' => 'No :model',
    ],
    'fields' => [
        'bulk_select_page' => [
            'label' => 'Select current page',
        ],
        'bulk_select_record' => [
            'label' => 'Select record :key',
        ],
        'search' => [
            'column_label' => 'Search :column',
            'indicator' => 'Search: :search',
            'label' => 'Search',
            'placeholder' => 'Search',
            'remove_label' => 'Remove search: :indicator',
        ],
    ],
    'filters' => [
        'actions' => [
            'apply' => [
                'label' => 'Apply filters',
            ],
            'remove' => [
                'indicator_label' => 'Remove filter :indicator',
            ],
            'reset' => [
                'label' => 'Reset',
            ],
        ],
        'heading' => 'Filters',
        'multi_select' => [
            'placeholder' => 'All',
        ],
        'select' => [
            'placeholder' => 'All',
            'relationship' => [
                'empty_option_label' => 'None',
            ],
        ],
        'trashed' => [
            'label' => 'Deleted records',
            'only_trashed' => 'Only deleted records',
            'with_trashed' => 'With deleted records',
            'without_trashed' => 'Without deleted records',
        ],
    ],
    'grouping' => [
        'fields' => [
            'direction' => [
                'label' => 'Group direction',
                'options' => [
                    'asc' => 'Ascending',
                    'desc' => 'Descending',
                ],
            ],
            'group' => [
                'label' => 'Group by',
                'options' => [
                    'none' => 'No grouping',
                ],
            ],
        ],
    ],
    'load_failed' => 'Could not load records. Try again.',
    'loading' => 'Loading records…',
    'open_failed' => 'Could not open this record. Try again.',
    'opening' => 'Opening record…',
    'pagination' => [
        'label' => 'Pagination for :table',
    ],
    'record_actions' => [
        'for_record' => 'for record :key',
        'for_title' => 'for :title (:key)',
        'label' => 'Actions',
        'unavailable' => 'This record or action is no longer available. Refresh the table and try again.',
    ],
    'selection_indicator' => [
        'actions' => [
            'deselect_all' => [
                'label' => 'Clear selection',
            ],
            'select_all' => [
                'label' => 'Select all matching',
            ],
        ],
        'announcements' => [
            'changed' => ':change :summary',
            'cleared' => 'Selection cleared.',
            'deselected_page' => 'Deselected records on this page.',
            'deselected_record' => 'Deselected record :key.',
            'selected_all' => 'Selected all matching records.',
            'selected_count_all_except' => ':count record selected across all matching results, :excluded excluded.|:count records selected across all matching results, :excluded excluded.',
            'selected_page' => 'Selected records on this page.',
            'selected_record' => 'Selected record :key.',
        ],
        'errors' => [
            'changed' => 'The table selection changed. Close the dialog and try again.',
            'conflict' => 'The selected records or action state changed. Review the refreshed selection before continuing.',
            'modal_conflict' => 'The selected records or action state changed. Close this dialog and review the refreshed selection before continuing.',
        ],
        'maximum' => ':summary Maximum :count.',
        'selected_count' => '{0} No records selected.|{1} :count record selected.|[2,*] :count records selected.',
        'selected_count_across_pages' => ':count record selected across pages.|:count records selected across pages.',
        'selected_count_all' => ':count record selected across all matching results.|:count records selected across all matching results.',
        'selected_count_all_except' => ':count record selected across all matching results (:excluded excluded).|:count records selected across all matching results (:excluded excluded).',
        'selected_count_on_page' => ':count record selected on this page.|:count records selected on this page.',
    ],
    'sorting' => [
        'fields' => [
            'column' => [
                'default' => 'Default',
                'label' => 'Sort by',
            ],
            'direction' => [
                'label' => 'Sort direction',
                'options' => [
                    'asc' => 'Ascending',
                    'desc' => 'Descending',
                ],
            ],
        ],
    ],
    'summary' => [
        'heading' => 'Summary',
        'subheadings' => [
            'all' => 'All :label',
            'group' => ':group summary',
            'page' => 'This page',
        ],
        'summarizers' => [
            'average' => [
                'label' => 'Average',
            ],
            'count' => [
                'label' => 'Count',
            ],
            'sum' => [
                'label' => 'Sum',
            ],
        ],
    ],
    'tabs' => [
        'label' => 'Filter records',
    ],
];
