<?php

declare(strict_types=1);

return [
    'errors' => [
        'failure' => 'لم يكتمل الإجراء.',
        'partial_success' => 'اكتمل الإجراء جزئيًا.',
        'record_unavailable' => 'لم يعد هذا السجل متاحًا.',
        'request_id_conflict' => 'معرّف الطلب هذا يخص إجراءً آخر أو بيانات إدخال مختلفة.',
        'stale_record' => 'حدّث السجل وراجع تغييراتك قبل المتابعة.',
        'uncommitted' => 'لم يتم تثبيت المعاملة بعد. تحقق من النتيجة قبل المتابعة.',
        'unknown' => 'تحقق من النتيجة قبل المتابعة.',
    ],
    'validation' => [
        'invalid_request_id' => 'معرّف الطلب غير صالح.',
        'unexpected_input' => 'بيانات إدخال الإجراء غير متوقعة.',
    ],
];
