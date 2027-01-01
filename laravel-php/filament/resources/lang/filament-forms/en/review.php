<?php

declare(strict_types=1);

return [
    'actions' => [
        'back' => [
            'label' => 'Back to form',
        ],
        'review' => [
            'label' => 'Review changes',
        ],
    ],
    'changed' => [
        'description' => 'Nothing was saved. Choose a value for each field. Your other edits will be kept.',
        'heading' => 'This record changed while you were editing',
    ],
    'changed_again' => [
        'description' => 'Nothing was saved. Review the latest changes. We kept the choices that still apply.',
        'heading' => 'This record changed again',
    ],
    'changed_field' => 'Changed field',
    'check_edits' => 'Save again to check your latest edits.',
    'chosen' => [
        'description' => 'Your choices will apply when you save. Editing a field resets its choice.',
        'heading' => 'Choices made',
    ],
    'compare' => [
        'description' => 'Open the latest version in a new tab and compare it with this draft. Reapply the changes you want to keep there.',
        'heading' => 'Compare your draft with the latest version',
    ],
    'item' => 'Item :position',
    'not_saved' => 'Nothing was saved. :guidance',
    'options' => [
        'draft' => 'Your draft',
        'saved' => 'Saved version',
    ],
    'original' => 'Originally: :value',
    'progress' => [
        'ready' => 'Ready to save',
        'remaining' => ':count to review',
    ],
    'refilled' => [
        'heading' => 'You made more changes while saving',
        'save_again' => 'Save again to keep your latest edits.',
        'saved' => 'Your earlier changes were saved. Your latest edits are still here. :guidance',
        'select_value' => 'Select a value to see it in the form before saving again.',
    ],
    'reload' => [
        'heading' => 'This form needs to be reloaded',
    ],
    'remaining' => [
        'description' => 'Your draft and choices are still here.',
        'heading' => ':count field left to review|:count fields left to review',
    ],
    'values' => [
        'empty_text' => 'Empty text',
        'no_value' => 'No value',
        'not_set' => 'Not set',
    ],
];
