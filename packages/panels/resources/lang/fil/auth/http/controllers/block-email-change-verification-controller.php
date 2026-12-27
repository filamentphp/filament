<?php

declare(strict_types=1);

return [
    'notifications' => [
        'blocked' => [
            'title' => 'Na-block ang pagpapalit ng email address',
            'body' => 'Matagumpay mong na-block ang pagtatangkang palitan ang email address ng :email. Kung hindi ikaw ang gumawa ng orihinal na request, makipag-ugnayan agad sa amin.',
        ],
        'failed' => [
            'title' => 'Hindi na-block ang pagpapalit ng email address',
            'body' => 'Hindi na napigilan ang pagpapalit ng email address sa :email dahil na-verify na ito bago mo na-block. Kung hindi ikaw ang gumawa ng orihinal na request, makipag-ugnayan agad sa amin.',
        ],
    ],
];
