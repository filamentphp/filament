<?php

declare(strict_types=1);

return [
    'actions' => [
        'approve' => [
            'label' => 'Approve',
            'modal' => [
                'heading' => 'Approve this request?',
            ],
        ],
        'reject' => [
            'label' => 'Reject',
            'modal' => [
                'heading' => 'Reject this request?',
            ],
        ],
        'request' => [
            'label' => 'Request approval',
        ],
        'request_changes' => [
            'label' => 'Request changes',
            'modal' => [
                'heading' => 'Request changes?',
            ],
        ],
        'review' => [
            'label' => 'Review and apply',
        ],
    ],
    'changed' => 'Changed',
    'decision' => ':label by :reviewer on :date',
    'decision_description' => ':action · Requested by :requester',
    'decision_description_agent' => ':action · Proposed by the assistant on behalf of :requester',
    'entry_label' => ':action, :date',
    'errors' => [
        'cannot_revise' => 'This request can no longer be revised.',
        'changed' => 'The request has changed. Request approval again.',
        'changes_requested' => 'The reviewer requested changes.',
        'decision_conflict' => 'This request changed. Check it before deciding again.',
        'decision_failed' => 'The decision could not be saved. Check your access and try again.',
        'not_awaiting_review' => 'This request is no longer awaiting review.',
        'pending' => 'This request is awaiting approval.',
        'rejected' => 'The reviewer rejected this request.',
        'required' => 'Request approval before running this action.',
        'review_and_apply' => 'Review and apply these changes together.',
        'self_review' => 'Someone else needs to review your request.',
        'superseded' => 'A newer request replaced this approval.',
        'unavailable' => 'This approval is no longer available.',
    ],
    'explanation' => [
        'label' => 'Explanation (optional)',
        'limit' => '2,000 character limit reached.',
    ],
    'former_user' => 'a former user',
    'hidden_fields' => 'Includes :count change you can’t view.|Includes :count changes you can’t view.',
    'inbox' => [
        'change' => ':original → :value',
        'open' => 'Open record',
        'reviewers' => 'Reviewers',
        'title' => 'Review :action on :target',
        'title_selection' => 'Review :action on selected records',
        'title_without_record' => 'Review :action',
    ],
    'modal' => [
        'actions' => [
            'apply' => [
                'label' => 'Approve and apply',
            ],
        ],
        'heading' => 'Review changes',
    ],
    'notifications' => [
        'applied' => [
            'title' => 'Changes applied',
        ],
        'requested' => [
            'title' => 'Approval requested',
        ],
    ],
    'original_value' => 'It was :value when requested.',
    'originally_requested' => 'Originally requested: :value',
    'outcomes' => [
        'accepted' => 'Running in the background.',
        'cancel' => 'The action was cancelled.',
        'failure' => 'Request approval again to retry.',
        'halt' => 'The action stopped before it completed.',
        'partial_success' => 'Completed in part.',
        'success' => 'Completed.',
    ],
    'replacement_warning' => 'Submitting a new request for this action replaces this approval.',
    'requested_by' => 'Requested by :requester',
    'requested_by_agent' => 'Proposed by the assistant on behalf of :requester',
    'requested_changes' => 'Requested changes',
    'run_failed' => 'Run failed',
    'status' => [
        'approved' => 'Approved',
        'changes_requested' => 'Changes requested',
        'pending' => 'Awaiting review',
        'rejected' => 'Rejected',
    ],
    'superseded' => 'Replaced by a newer request',
    'to' => 'to',
    'validation' => [
        'no_changes' => 'Change at least one value.',
        'no_records' => 'Select at least one record.',
    ],
];
