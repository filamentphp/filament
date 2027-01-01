<?php

declare(strict_types=1);

return [
    'errors' => [
        'failure' => 'The action did not complete.',
        'partial_success' => 'The action completed in part.',
        'record_unavailable' => 'This record is no longer available.',
        'request_id_conflict' => 'This request ID belongs to a different action or input.',
        'stale_record' => 'Refresh the record and review your changes before continuing.',
        'uncommitted' => 'The transaction has not committed yet. Check the result before continuing.',
        'unknown' => 'Check the result before continuing.',
    ],
    'validation' => [
        'invalid_request_id' => 'Invalid request ID.',
        'unexpected_input' => 'Unexpected action input.',
    ],
];
