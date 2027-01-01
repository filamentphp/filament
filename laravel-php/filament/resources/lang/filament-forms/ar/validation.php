<?php

declare(strict_types=1);

return [
    'builder' => [
        'invalid_block' => 'الوحدة غير صالحة.',
        'max_items' => 'الحد الأقصى لاستخدام وحدة :block هو :max.',
    ],
    'cannot_delete' => 'لا يمكن حذف العناصر.',
    'cannot_reorder' => 'لا يمكن إعادة ترتيب العناصر.',
    'distinct' => [
        'must_be_selected' => 'يجب تحديد حقل :attribute واحد على الأقل.',
        'only_one_must_be_selected' => 'يجب تحديد حقل :attribute واحد فقط.',
    ],
    'duplicate_record' => 'لا يمكن أن يظهر السجل إلا مرة واحدة.',
    'file_upload' => [
        'dimensions' => 'أبعاد الصورة في حقل :attribute غير صالحة.',
        'invalid' => 'حقل :attribute المحدد غير صالح.',
        'max' => 'يجب ألا يحتوي حقل :attribute على أكثر من :max ملفًا.',
        'min' => 'يجب أن يحتوي حقل :attribute على :min ملفًا على الأقل.',
    ],
    'form' => [
        'distinct_item_keys' => 'يجب أن تكون العلاقة قائمة بمفاتيح عناصر غير مكررة.',
        'item_limit_exceeded' => 'يتجاوز التغيير الحد الأقصى لعدد عناصر النموذج.',
        'max_items' => 'يجب ألا يحتوي النموذج على أكثر من :max عنصرًا.',
        'protected_values' => 'تعذر تحديد القيم المحمية للنموذج.',
        'too_many_changes' => 'تغيّر عدد كبير جدًا من الحقول دفعة واحدة.',
        'unauthorized' => 'هذا الإجراء غير مصرح به.',
    ],
    'invalid_identifier' => 'معرّف السجل غير صالح.',
    'items' => [
        'invalid_arguments' => 'المعاملات غير صالحة.',
        'max' => 'يجب ألا يحتوي حقل :attribute على أكثر من :max عنصرًا.',
        'stale_action' => 'تغيّر العنصر. افتح الإجراء مجددًا.',
        'stale_confirmation' => 'تغيّر العنصر. افتح التأكيد مجددًا.',
    ],
    'key_value' => [
        'value' => 'يجب أن يكون حقل :attribute نصًا أو رقمًا أو قيمة صحيحة أو خاطئة.',
    ],
    'loaded_schemas' => 'يجب أن تكون المخططات المحملة قائمة تحتوي على :max مفتاحًا على الأكثر.',
    'max_bytes' => 'يجب ألا يتجاوز حجم حقل :attribute عدد :max بايت.',
    'multiple_of_with_min' => 'يجب أن يكون حقل :attribute مساويًا لـ :min مضافًا إليه أحد مضاعفات :value.',
    'object' => 'يجب أن يكون حقل :attribute كائنًا.',
    'related_item' => 'يجب أن يكون العنصر المرتبط كائنًا.',
    'relationship_list' => 'يجب أن تكون العلاقة قائمة.',
    'relationship_object' => 'يجب أن تكون العلاقة كائنًا أو قيمة فارغة.',
    'rich_editor' => [
        'custom_block' => 'لا يمكنك إضافة هذه الكتلة أو تعديلها.',
        'document' => 'يجب أن تكون قيمة المحرر مستندًا.',
        'link' => 'أدخل رابطًا صالحًا.',
        'mention' => 'لا يمكنك إضافة هذه الإشارة.',
    ],
    'schema_key' => 'يجب أن يكون مفتاح المخطط نصًا لا يتجاوز 1024 بايت.',
    'select' => [
        'invalid_option' => 'الخيار المحدد غير صالح.',
        'invalid_page' => 'يجب أن تكون الصفحة عددًا صحيحًا موجبًا.',
        'not_searchable' => 'لا يمكن البحث في حقل الاختيار هذا.',
        'search_required' => 'حقل البحث مطلوب.',
    ],
    'significant_digits' => 'يجب ألا يحتوي حقل :attribute على أكثر من :max رقمًا معنويًا.',
    'tampered_file_path' => 'إحدى الصور غير متاحة. احذفها أو استبدلها ثم حاول مرة أخرى.',
    'tel' => 'يجب أن يكون حقل :attribute رقم هاتف صالحًا.',
];
