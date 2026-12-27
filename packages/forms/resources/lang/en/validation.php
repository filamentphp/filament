<?php

declare(strict_types=1);

return [

    'distinct' => [
        'must_be_selected' => 'At least one :attribute field must be selected.',
        'only_one_must_be_selected' => 'Only one :attribute field must be selected.',
    ],

    'date_range' => [
        'max_days' => 'The :attribute field must not be longer than :days day.|The :attribute field must not be longer than :days days.',
    ],

    'tampered_file_path' => 'The :attribute field contains a file path that is not permitted.',

];
