<?php

declare(strict_types=1);

return [
    'builder' => [
        'invalid_block' => 'The block is invalid.',
        'max_items' => 'The maximum number of :block blocks is :max.',
    ],
    'cannot_delete' => 'The items cannot be deleted.',
    'cannot_reorder' => 'The items cannot be reordered.',
    'distinct' => [
        'must_be_selected' => 'At least one :attribute field must be selected.',
        'only_one_must_be_selected' => 'Only one :attribute field must be selected.',
    ],
    'duplicate_record' => 'A record may only appear once.',
    'file_upload' => [
        'dimensions' => 'The :attribute field has invalid image dimensions.',
        'invalid' => 'The selected :attribute is invalid.',
        'max' => 'The :attribute field must not have more than :max files.',
        'min' => 'The :attribute field must have at least :min files.',
    ],
    'form' => [
        'distinct_item_keys' => 'The relationship must be a list of distinct item keys.',
        'item_limit_exceeded' => 'The change exceeds the form item limit.',
        'max_items' => 'The form may not have more than :max items.',
        'protected_values' => "The form's protected values could not be resolved.",
        'too_many_changes' => 'Too many fields changed at once.',
        'unauthorized' => 'This action is unauthorized.',
    ],
    'invalid_identifier' => 'The record identifier is invalid.',
    'items' => [
        'invalid_arguments' => 'The arguments are invalid.',
        'max' => 'The :attribute field may not have more than :max items.',
        'stale_action' => 'The item has changed. Open the action again.',
        'stale_confirmation' => 'The item has changed. Open the confirmation again.',
    ],
    'key_value' => [
        'value' => 'The :attribute field must be text, a number, true or false.',
    ],
    'loaded_schemas' => 'The loaded schemas must be a list of at most :max keys.',
    'max_bytes' => 'The :attribute field must not be greater than :max bytes.',
    'multiple_of_with_min' => 'The :attribute field must be :min plus a multiple of :value.',
    'object' => 'The :attribute field must be an object.',
    'related_item' => 'The related item must be an object.',
    'relationship_list' => 'The relationship must be a list.',
    'relationship_object' => 'The relationship must be an object or null.',
    'rich_editor' => [
        'custom_block' => "You can't add or change this block.",
        'document' => 'The editor value must be a document.',
        'link' => 'Enter a valid link.',
        'mention' => "You can't add this mention.",
    ],
    'schema_key' => 'The schema key must be a string of at most 1024 bytes.',
    'select' => [
        'invalid_option' => 'The selected option is invalid.',
        'invalid_page' => 'The page must be a positive integer.',
        'not_searchable' => 'This select is not searchable.',
        'search_required' => 'The search field is required.',
    ],
    'significant_digits' => 'The :attribute field must not have more than :max significant digits.',
    'tampered_file_path' => 'An image is unavailable. Remove or replace it and try again.',
    'tel' => 'The :attribute field must be a valid phone number.',
];
