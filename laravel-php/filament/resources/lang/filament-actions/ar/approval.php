<?php

declare(strict_types=1);

return [
    'actions' => [
        'approve' => [
            'label' => 'الموافقة',
            'modal' => [
                'heading' => 'هل توافق على هذا الطلب؟',
            ],
        ],
        'reject' => [
            'label' => 'رفض',
            'modal' => [
                'heading' => 'هل ترفض هذا الطلب؟',
            ],
        ],
        'request' => [
            'label' => 'طلب الموافقة',
        ],
        'request_changes' => [
            'label' => 'طلب تغييرات',
            'modal' => [
                'heading' => 'هل تريد طلب تغييرات؟',
            ],
        ],
        'review' => [
            'label' => 'مراجعة وتطبيق',
        ],
    ],
    'changed' => 'تغيّرت القيمة',
    'decision' => ':label من قِبل :reviewer في :date',
    'decision_description' => ':action · مقدّم الطلب: :requester',
    'decision_description_agent' => ':action · اقترحه المساعد نيابةً عن :requester',
    'entry_label' => ':action، :date',
    'errors' => [
        'cannot_revise' => 'لم يعد بالإمكان تعديل هذا الطلب.',
        'changed' => 'تغيّر الطلب. اطلب الموافقة مجددًا.',
        'changes_requested' => 'طلب المراجع إجراء تغييرات.',
        'decision_conflict' => 'تغيّر هذا الطلب. راجعه قبل اتخاذ القرار مجددًا.',
        'decision_failed' => 'تعذّر حفظ القرار. تحقق من صلاحياتك وحاول مرة أخرى.',
        'not_awaiting_review' => 'لم يعد هذا الطلب بانتظار المراجعة.',
        'pending' => 'هذا الطلب بانتظار الموافقة.',
        'rejected' => 'رفض المراجع هذا الطلب.',
        'required' => 'اطلب الموافقة قبل تنفيذ هذا الإجراء.',
        'review_and_apply' => 'راجع هذه التغييرات وطبّقها معًا.',
        'self_review' => 'يجب أن يراجع شخص آخر طلبك.',
        'superseded' => 'حلّ طلب أحدث محل هذه الموافقة.',
        'unavailable' => 'لم تعد هذه الموافقة متاحة.',
    ],
    'explanation' => [
        'label' => 'التوضيح (اختياري)',
        'limit' => 'بلغت الحد الأقصى البالغ 2,000 حرف.',
    ],
    'former_user' => 'مستخدم سابق',
    'hidden_fields' => 'يتضمن الطلب :count تغييرًا لا يمكنك عرضها.|يتضمن الطلب تغييرًا واحدًا لا يمكنك عرضه.|يتضمن الطلب تغييرين لا يمكنك عرضهما.|يتضمن الطلب :count تغييرات لا يمكنك عرضها.|يتضمن الطلب :count تغييرًا لا يمكنك عرضها.|يتضمن الطلب :count تغييرًا لا يمكنك عرضها.',
    'inbox' => [
        'change' => ':original ← :value',
        'open' => 'فتح السجل',
        'reviewers' => 'المراجعون',
        'title' => 'مراجعة :action على :target',
        'title_selection' => 'مراجعة :action على السجلات المحددة',
        'title_without_record' => 'مراجعة :action',
    ],
    'modal' => [
        'actions' => [
            'apply' => [
                'label' => 'الموافقة والتطبيق',
            ],
        ],
        'heading' => 'مراجعة التغييرات',
    ],
    'notifications' => [
        'applied' => [
            'title' => 'تم تطبيق التغييرات',
        ],
        'requested' => [
            'title' => 'تم طلب الموافقة',
        ],
    ],
    'original_value' => 'كانت القيمة :value عند تقديم الطلب.',
    'originally_requested' => 'القيمة المطلوبة أصلًا: :value',
    'outcomes' => [
        'accepted' => 'جارٍ التنفيذ في الخلفية.',
        'cancel' => 'تم إلغاء الإجراء.',
        'failure' => 'اطلب الموافقة مجددًا لإعادة المحاولة.',
        'halt' => 'توقّف الإجراء قبل اكتماله.',
        'partial_success' => 'اكتمل الإجراء جزئيًا.',
        'success' => 'اكتمل الإجراء.',
    ],
    'replacement_warning' => 'سيحلّ تقديم طلب جديد لهذا الإجراء محلّ هذه الموافقة.',
    'requested_by' => 'مقدّم الطلب: :requester',
    'requested_by_agent' => 'اقترحه المساعد نيابةً عن :requester',
    'requested_changes' => 'التغييرات المطلوبة',
    'run_failed' => 'فشل التنفيذ',
    'status' => [
        'approved' => 'تمت الموافقة',
        'changes_requested' => 'طُلبت تغييرات',
        'pending' => 'بانتظار المراجعة',
        'rejected' => 'تم الرفض',
    ],
    'superseded' => 'حلّ محلّه طلب أحدث',
    'to' => 'إلى',
    'validation' => [
        'no_changes' => 'غيّر قيمة واحدة على الأقل.',
        'no_records' => 'حدّد سجلًا واحدًا على الأقل.',
    ],
];
