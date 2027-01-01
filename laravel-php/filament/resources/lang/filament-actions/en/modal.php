<?php

declare(strict_types=1);

return [
    'actions' => [
        'cancel' => [
            'label' => 'Cancel',
        ],
        'confirm' => [
            'label' => 'Confirm',
        ],
        'submit' => [
            'label' => 'Submit',
        ],
    ],
    'confirmation' => 'Are you sure you would like to do this?',
    'discard' => [
        'actions' => [
            'cancel' => [
                'label' => 'Keep editing',
            ],
            'confirm' => [
                'label' => 'Discard changes',
            ],
        ],
        'confirmation' => 'Discard unsaved changes?',
        'description' => 'Your changes in this surface will be lost.',
        'heading' => 'Discard changes?',
    ],
    'errors' => [
        'fill_not_editable' => 'Surface fill target `:path` must remain editable.',
        'fill_unavailable' => 'Surface fill target `:path` is unavailable.',
        'no_operation' => 'This surface has no opening operation.',
        'no_surfaces' => 'This component has no registered surfaces.',
        'not_registered' => 'The surface `:name` is not registered.',
        'owner_changed' => 'The surface owner changed.',
    ],
];
