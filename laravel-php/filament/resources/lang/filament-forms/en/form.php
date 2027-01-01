<?php

declare(strict_types=1);

return [
    'draft' => [
        'actions' => [
            'discard' => [
                'label' => 'Discard draft',
            ],
        ],
        'saved' => [
            'description' => 'Your earlier changes were saved. This editor is no longer available. Copy your latest edits before discarding the draft.',
            'heading' => 'You made more changes while saving',
        ],
        'unsaved' => [
            'description' => 'Nothing was saved. This editor is no longer available. Copy your latest edits before discarding the draft.',
            'heading' => 'This record changed',
        ],
    ],
    'errors' => [
        'action_changed' => 'This action changed. Check the form and try again.',
        'action_unavailable' => 'The original action is no longer available. Choose an action on the form.',
        'connection' => "Your changes couldn't be sent. Check your connection and try again.",
        'direct_arguments' => 'Direct form submissions do not support action arguments.',
        'expired' => 'This page has expired. Reload it to continue.',
        'forbidden' => "You aren't allowed to make these changes.",
        'incompatible_choices' => 'These choices cannot be saved together. Choose another combination.',
        'list_changed' => 'The list changed. Check the items and try again.',
        'not_shown' => 'The form is no longer shown.',
        'refused' => "Your changes couldn't be applied. Check them and try again.",
        'saved_without_reload' => "Changes saved, but the form couldn't refresh. Reload the page before making more changes.",
        'unauthenticated' => "You're no longer signed in. Sign in again to continue.",
        'update_failed' => "The form couldn't be updated. Reload the page to continue.",
    ],
    'realtime' => [
        'actions' => [
            'refresh' => [
                'label' => 'Refresh now',
            ],
        ],
        'paused' => 'Live updates paused.',
        'stale' => 'This form may be out of date.',
    ],
    'submitting' => 'Submitting…',
    'unavailable' => [
        'description' => 'You can no longer view or save this record.',
        'heading' => 'Record unavailable',
    ],
];
