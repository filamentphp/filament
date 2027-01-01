<?php

declare(strict_types=1);

return [
    'label' => 'استيراد',
    'modal' => [
        'heading' => 'استيراد :label',
        'form' => [
            'file' => ['label' => 'ملف CSV', 'placeholder' => 'ارفع ملف CSV'],
            'columns' => ['label' => 'مطابقة الأعمدة', 'placeholder' => 'اختر عمودًا'],
        ],
        'actions' => [
            'download_example' => ['label' => 'تنزيل نموذج CSV'],
            'import' => ['label' => 'استيراد'],
        ],
    ],
    'validation' => [
        'file' => 'ارفع ملف CSV بترميز UTF-8 مع عناوين أعمدة فريدة وصف بيانات واحد على الأقل.',
        'columns' => 'طابق عمودًا واحدًا على الأقل من الملف المرفوع.',
        'mapping' => 'اختر عمودًا من الملف المرفوع.',
    ],
    'notifications' => [
        'started' => ['title' => 'بدأ الاستيراد'],
        'completed' => [
            'title' => 'اكتمل الاستيراد',
            'body' => 'عدد الصفوف المستوردة: :count.',
            'failed' => 'الصفوف الفاشلة: :count.',
            'skipped' => 'الصفوف المتخطاة: :count.',
            'actions' => ['download_failed_rows_csv' => ['label' => 'تنزيل الصفوف الفاشلة (CSV)']],
        ],
    ],
    'example_csv' => ['file_name' => 'نموذج.csv'],
    'failure_csv' => [
        'file_name' => 'الصفوف-الفاشلة.csv',
        'error_header' => 'الخطأ',
        'system_error' => 'تعذر حفظ الصف.',
        'denied' => 'ليس لديك إذن باستيراد هذا الصف.',
        'invalid_value' => 'قيمة :attribute غير صالحة.',
        'relationship' => 'لم يُعثر على سجل مطابق للحقل :attribute.',
        'column_mapping_required_for_new_record' => 'طابق عمود :attribute لإنشاء سجل جديد.',
    ],
];
