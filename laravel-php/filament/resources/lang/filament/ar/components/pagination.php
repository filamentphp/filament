<?php

declare(strict_types=1);

return [
    'actions' => [
        'go_to_page' => [
            'label' => 'الانتقال إلى الصفحة :page',
        ],
        'next' => [
            'label' => 'التالي',
        ],
        'previous' => [
            'label' => 'السابق',
        ],
    ],
    'fields' => [
        'records_per_page' => [
            'label' => 'لكل صفحة',
        ],
    ],
    'label' => 'ترقيم الصفحات',
    'overview' => '{1} عرض نتيجة واحدة|{2} عرض :first إلى :last من نتيجتين|[3,10] عرض :first إلى :last من :total نتائج|[11,*] عرض :first إلى :last من :total نتيجة',
    'page_count' => 'الصفحة :page من :pageCount',
    'total' => 'لا نتائج|نتيجة واحدة|نتيجتان|:total نتائج|:total نتيجة|:total نتيجة',
];
