<?php

declare(strict_types=1);

return [
    'callout' => [
        'danger' => 'Error:',
        'info' => 'Note:',
        'success' => 'Success:',
        'warning' => 'Warning:',
    ],
    'collaboration_center' => [
        'actions' => [
            'retry' => [
                'label' => 'Retry',
            ],
        ],
        'empty' => [
            'description' => 'Go back to the previous page.',
            'heading' => 'No more results',
        ],
        'label' => 'Collaboration center',
        'load_error' => 'Could not load discussions.',
        'loading' => 'Loading discussions…',
        'no_messages' => 'No messages yet',
        'pages' => ':label pages',
        'tabs' => [
            'following' => [
                'empty' => [
                    'description' => 'Follow a discussion to find it here, even before you reply.',
                    'heading' => 'You’re not following any discussions',
                ],
                'label' => 'Following',
            ],
            'joined' => [
                'empty' => [
                    'description' => 'Discussions you post in will appear here.',
                    'heading' => 'No discussions joined',
                ],
                'label' => 'Joined',
            ],
            'label' => 'Discussions',
            'mentions' => [
                'empty' => [
                    'description' => 'Messages that mention you will appear here.',
                    'heading' => 'No mentions yet',
                ],
                'label' => 'Mentions',
            ],
            'unread' => [
                'empty' => [
                    'description' => 'You’re all caught up.',
                    'heading' => 'No unread messages',
                ],
                'label' => 'Unread',
            ],
        ],
        'unread' => 'Unread:',
    ],
    'discussion' => [
        'actions' => [
            'copy_link' => [
                'label' => 'Copy link',
            ],
            'follow' => [
                'label' => 'Follow',
            ],
            'mark_as_read' => [
                'label' => 'Mark as read',
            ],
            'mention' => [
                'label' => '@ Mention',
            ],
            'post_message' => [
                'label' => 'Post message',
            ],
            'post_reply' => [
                'label' => 'Post reply',
            ],
            'reopen' => [
                'label' => 'Reopen',
            ],
            'reply' => [
                'label' => 'Reply',
            ],
            'resolve' => [
                'label' => 'Resolve',
            ],
            'unfollow' => [
                'label' => 'Unfollow',
            ],
        ],
        'agent' => [
            'address' => 'Address message to',
            'colleagues' => 'Colleagues',
            'question' => 'Everyone here can see your question and the assistant’s reply.',
            'reply' => 'The assistant also receives the message you’re replying to. Everyone here can see both your question and the answer.',
        ],
        'errors' => [
            'answer_failed' => 'Your question was posted, but the assistant couldn’t reply.',
            'check_discussion' => 'Check the discussion before trying again.',
            'check_message' => 'Check your message and any mentions, then try again.',
            'save_failed' => 'Could not save the change. Check your access and try again.',
            'unconfirmed' => 'Could not confirm the change. Check the discussion before trying again.',
        ],
        'former_participant' => 'Former participant',
        'in_reply_to' => 'In reply to an earlier message',
        'label' => 'Discussion',
        'mentions' => [
            'label' => 'Mention people',
            'placeholder' => 'Search by name',
        ],
        'message' => [
            'label' => 'Message',
            'placeholder' => 'Write a message…',
        ],
        'reply' => [
            'label' => 'Reply',
            'placeholder' => 'Write a reply…',
        ],
        'resolved' => 'Resolved',
        'unread' => 'Unread',
    ],
    'history' => [
        'actor' => [
            'agent' => 'Agent: :name',
            'guarded_user' => 'User #:name (:guard)',
            'process' => 'Process: :name',
            'unknown' => 'Unknown actor',
            'user' => 'User #:name',
        ],
        'after' => 'After:',
        'before' => 'Before:',
        'group' => 'Group: :group',
        'hidden' => 'Changed · Values hidden',
        'recovery' => [
            'actions' => [
                'keep' => 'Keep saved value',
                'original' => 'View original change',
                'previous' => 'Restore previous value',
                'restore' => [
                    'label' => 'Restore previous values',
                    'submit' => 'Restore values',
                ],
                'run' => 'Restore approved values',
            ],
            'approval' => [
                'apply' => 'Approving this request restores the selected values immediately.',
                'replacement_warning' => 'A new recovery request for this action replaces this approval.',
                'request' => 'This sends a recovery request for review without changing the record.',
                'request_again' => 'Open the original change to request recovery again.',
                'run' => 'This restores exactly the values approved by the reviewer.',
                'title' => 'Recovery request: :action',
            ],
            'notifications' => [
                'invalid' => 'Validation failed. Check the record history before trying again.',
                'load_failed' => 'Could not load previous values. Check your access and try again.',
                'requested' => 'Recovery requested',
                'restored' => 'Values restored',
                'stale_approval' => 'This approval is no longer valid. Request approval again to restore these values.',
                'unavailable' => 'These values are no longer available. Check your access and the latest changes.',
            ],
            'preview' => [
                'changed' => 'Record changed. Review again.',
                'choose' => 'Choose which value to keep for each field that changed later.',
                'conflict' => 'Changed since this entry',
                'current' => 'Current:',
                'description' => 'The current values will be replaced with the previous values shown.',
                'empty' => 'There is nothing to restore.',
                'kept_all' => 'You kept all saved values. There is nothing to restore.',
                'loading' => 'Loading previous values…',
                'previous' => 'Previous:',
            ],
            'validation' => [
                'unavailable' => 'These values can no longer be restored.',
            ],
        ],
        'requested_by' => 'Requested by :actor',
        'source' => [
            'approval' => 'Approval',
            'model' => 'Model change',
            'panel' => 'Panel',
            'recovery' => 'Restored',
        ],
    ],
    'inbox' => [
        'empty' => [
            'filtered_description' => 'Choose All work to see other items.',
            'filtered_heading' => 'No work matches this filter',
            'heading' => 'No outstanding work',
        ],
        'filter' => [
            'all' => 'All work',
            'label' => 'Filter by assignee',
            'mine' => 'Mine',
        ],
        'group' => 'Group: :label',
        'label' => 'Inbox',
        'outstanding' => ':count outstanding',
        'person' => 'Person: :label',
        'unassigned' => 'Unassigned',
    ],
    'presence' => [
        'also_here' => 'Also here: :names',
        'focused' => 'focused on this field',
        'unavailable' => 'Presence unavailable',
    ],
    'tabs' => [
        'actions' => [
            'more' => [
                'label' => 'More tabs',
            ],
        ],
        'label' => 'Tabs',
    ],
    'timeline' => [
        'actions' => [
            'retry' => [
                'label' => 'Retry',
            ],
            'show_older' => [
                'label' => 'Show older activity',
            ],
        ],
        'empty' => 'No activity yet',
        'label' => 'Activity',
        'load_error' => 'Could not load activity.',
        'values' => [
            'blank' => 'Blank',
            'not_set' => 'Not set',
            'unavailable' => 'Unavailable',
        ],
    ],
    'wizard' => [
        'actions' => [
            'next_step' => [
                'label' => 'Next',
            ],
            'previous_step' => [
                'label' => 'Previous',
            ],
        ],
        'header' => [
            'step' => [
                'statuses' => [
                    'completed' => 'Completed',
                    'upcoming' => 'Upcoming',
                ],
            ],
        ],
    ],
];
