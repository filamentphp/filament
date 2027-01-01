<?php

declare(strict_types=1);

return [
    'label' => 'Regenerate recovery codes',
    'modal' => [
        'description' => 'If you lose your recovery codes, you can regenerate them here. Your old recovery codes will be invalidated immediately.',
    ],
    'show_new_recovery_codes' => [
        'modal' => [
            'description' => "Please save the following recovery codes in a safe place. They will only be shown once, but you'll need them if you lose access to your authenticator app:",
            'heading' => 'New recovery codes',
        ],
    ],
];
