<?php

return [
    'actions' => [
        'column_manager' => [
            'label' => 'الأعمدة',
        ],
        'disable_reordering' => [
            'label' => 'إنهاء إعادة ترتيب السجلات',
        ],
        'enable_reordering' => [
            'label' => 'إعادة ترتيب السجلات',
        ],
        'filter' => [
            'label' => 'عوامل التصفية',
        ],
        'group' => [
            'label' => 'مجموعة',
        ],
        'move_record_down' => [
            'label' => 'تحريك :label لأسفل',
        ],
        'move_record_up' => [
            'label' => 'تحريك :label لأعلى',
        ],
        'open' => [
            'label' => 'فتح السجل',
        ],
        'reorder_record' => [
            'label' => 'إعادة ترتيب العنصر :key',
        ],
        'toggle_record_content' => [
            'label' => 'توسيع/طي العنصر :key',
        ],
    ],
    'reorder_indicator' => 'قم بسحب وإسقاط السجلات بالترتيب.',
    'reordering' => [
        'conflict' => 'تغيّر الترتيب. حدّث الصفحة وحاول مرة أخرى.',
        'failure' => 'تعذّر حفظ الترتيب.',
        'instructions' => 'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
        'position' => ':label، الموضع :position من :count.',
        'saving' => 'جارٍ حفظ الترتيب...',
        'unavailable' => 'لا يمكن إعادة ترتيب هذه السجلات.',
    ],
    'bulk_actions' => [
        'counts' => [
            'completed' => 'المكتملة: :count',
            'failed' => 'الفاشلة: :count',
            'rejected' => 'المرفوضة: :count',
            'unattempted' => 'التي لم تُجرّب: :count',
            'unknown' => 'مجهولة النتيجة: :count',
        ],
        'feedback' => [
            'incomplete' => 'اكتمل الإجراء على :completed من أصل :count. راجع نتيجة كل سجل قبل المتابعة.',
            'unknown' => 'تعذّر تأكيد نتيجة الإجراء لكل سجل. راجع النتائج قبل إجراء المزيد من التغييرات.',
        ],
        'finished' => 'انتهى الإجراء الجماعي: :summary.',
        'finished_and_cleared' => 'انتهى الإجراء الجماعي: :summary. أُلغي التحديد.',
        'heading' => 'نتائج الإجراء الجماعي: :summary',
        'pagination' => [
            'label' => 'نتائج الإجراء الجماعي لجدول :table',
        ],
        'record' => 'السجل :key',
        'separator' => '، ',
        'statuses' => [
            'completed' => 'مكتمل',
            'failed' => 'فشل',
            'rejected' => 'مرفوض',
            'unattempted' => 'لم يُجرّب',
            'unknown' => 'مجهول النتيجة',
        ],
    ],
    'column_manager' => [
        'actions' => [
            'apply' => [
                'label' => 'تطبيق الأعمدة',
            ],
            'move_down' => [
                'label' => 'تحريك :column لأسفل',
            ],
            'move_up' => [
                'label' => 'تحريك :column لأعلى',
            ],
            'reset' => [
                'label' => 'إعادة تعيين',
            ],
        ],
        'heading' => 'الأعمدة',
        'position' => 'الموضع :position من :count.',
        'position_in_group' => 'الموضع :position من :count في :group.',
        'reordered' => 'تم نقل :column إلى الموضع :position من :count.',
        'reordered_deferred' => 'تم نقل :column إلى الموضع :position من :count. طبّق الأعمدة لحفظ تغييراتك.',
        'reordered_in_group' => 'تم نقل :column إلى الموضع :position من :count في :group.',
        'reordered_in_group_deferred' => 'تم نقل :column إلى الموضع :position من :count في :group. طبّق الأعمدة لحفظ تغييراتك.',
    ],
    'columns' => [
        'editable' => [
            'failure' => 'تعذّر تأكيد الحفظ. حدّث الصفحة للتحقق من النتيجة قبل إجراء تغييرات أخرى.',
            'label' => ':column :record',
            'saved' => 'تم الحفظ',
            'saved_for' => 'تم حفظ :label',
            'saving' => 'جارٍ الحفظ…',
            'unavailable' => 'تغيّر هذا السجل أو لم يعد متاحًا. حدّث الصفحة للمتابعة.',
        ],
        'icon' => [
            'boolean' => [
                'false' => 'لا',
                'true' => 'نعم',
            ],
        ],
        'image' => [
            'remaining_images' => '{1} صورة أخرى|{2} صورتان أخريان|[3,10] :count صور أخرى|[11,*] :count صورة أخرى',
        ],
        'text' => [
            'actions' => [
                'collapse_list' => '{1} عرض أقل بعنصر واحد|{2} عرض أقل بعنصرين|[3,10] عرض أقل بـ :count عناصر|[11,*] عرض أقل بـ :count عنصراً',
                'expand_list' => '{1} عرض عنصر إضافي واحد|{2} عرض عنصرين إضافيين|[3,10] عرض :count عناصر إضافية|[11,*] عرض :count عنصراً إضافياً',
            ],
            'more_list_items' => '{1} وعنصر آخر|{2} وعنصرين آخرين|[3,10] و:count عناصر أخرى|[11,*] و:count عنصراً آخر',
            'remaining_list_items' => ':count أخرى',
        ],
    ],
    'default_model_label' => 'سجل',
    'default_plural_model_label' => 'سجلات',
    'empty' => [
        'heading' => 'لا توجد :model',
    ],
    'fields' => [
        'bulk_select_page' => [
            'label' => 'تحديد الصفحة الحالية',
        ],
        'bulk_select_record' => [
            'label' => 'تحديد السجل :key',
        ],
        'search' => [
            'column_label' => 'بحث في :column',
            'indicator' => 'البحث: :search',
            'label' => 'بحث',
            'placeholder' => 'بحث',
            'remove_label' => 'إزالة البحث: :indicator',
        ],
    ],
    'filters' => [
        'actions' => [
            'apply' => [
                'label' => 'تطبيق عوامل التصفية',
            ],
            'remove' => [
                'indicator_label' => 'إزالة عامل التصفية :indicator',
            ],
            'reset' => [
                'label' => 'إعادة تعيين',
            ],
        ],
        'heading' => 'عوامل التصفية',
        'multi_select' => [
            'placeholder' => 'الكل',
        ],
        'select' => [
            'placeholder' => 'الكل',
            'relationship' => [
                'empty_option_label' => 'لا يوجد اختيار',
            ],
        ],
        'trashed' => [
            'label' => 'السجلات المحذوفة',
            'only_trashed' => 'السجلات المحذوفة فقط',
            'with_trashed' => 'مع السجلات المحذوفة',
            'without_trashed' => 'بدون السجلات المحذوفة',
        ],
    ],
    'grouping' => [
        'fields' => [
            'direction' => [
                'label' => 'اتجاه التجميع',
                'options' => [
                    'asc' => 'تصاعدي',
                    'desc' => 'تنازلي',
                ],
            ],
            'group' => [
                'label' => 'تجميع حسب',
                'options' => [
                    'none' => 'بدون تجميع',
                ],
            ],
        ],
    ],
    'load_failed' => 'تعذّر تحميل السجلات. حاول مرة أخرى.',
    'loading' => 'جارٍ تحميل السجلات…',
    'open_failed' => 'تعذّر فتح هذا السجل. حاول مرة أخرى.',
    'opening' => 'جارٍ فتح السجل…',
    'pagination' => [
        'label' => 'ترقيم صفحات :table',
    ],
    'record_actions' => [
        'for_record' => 'للسجل :key',
        'for_title' => 'للسجل :title (:key)',
        'label' => 'الإجراءات',
        'unavailable' => 'لم يعد هذا السجل أو الإجراء متاحًا. حدّث الجدول وحاول مرة أخرى.',
    ],
    'selection_indicator' => [
        'actions' => [
            'deselect_all' => [
                'label' => 'إلغاء التحديد',
            ],
            'select_all' => [
                'label' => 'تحديد جميع السجلات المطابقة',
            ],
        ],
        'announcements' => [
            'changed' => ':change :summary',
            'cleared' => 'أُلغي التحديد.',
            'deselected_page' => 'أُلغي تحديد سجلات هذه الصفحة.',
            'deselected_record' => 'أُلغي تحديد السجل :key.',
            'selected_all' => 'تم تحديد جميع السجلات المطابقة.',
            'selected_count_all_except' => 'عدد السجلات المحددة في جميع النتائج المطابقة: :count، وعدد السجلات المستبعدة: :excluded.',
            'selected_page' => 'تم تحديد سجلات هذه الصفحة.',
            'selected_record' => 'تم تحديد السجل :key.',
        ],
        'errors' => [
            'changed' => 'تغيّر تحديد السجلات في الجدول. أغلق مربع الحوار وحاول مرة أخرى.',
            'conflict' => 'تغيّرت السجلات المحددة أو حالة الإجراء. راجع التحديد المحدّث قبل المتابعة.',
            'modal_conflict' => 'تغيّرت السجلات المحددة أو حالة الإجراء. أغلق مربع الحوار هذا وراجع التحديد المحدّث قبل المتابعة.',
        ],
        'maximum' => ':summary الحد الأقصى: :count.',
        'selected_count' => 'لم يتم تحديد أي سجلات.|تم تحديد سجل واحد.|تم تحديد سجلين.|تم تحديد :count سجلات.|تم تحديد :count سجلًا.|تم تحديد :count سجل.',
        'selected_count_across_pages' => 'لم يتم تحديد أي سجلات.|تم تحديد سجل واحد عبر الصفحات.|تم تحديد سجلين عبر الصفحات.|تم تحديد :count سجلات عبر الصفحات.|تم تحديد :count سجلًا عبر الصفحات.|تم تحديد :count سجل عبر الصفحات.',
        'selected_count_all' => 'لم يتم تحديد أي سجلات.|تم تحديد سجل واحد من جميع النتائج المطابقة.|تم تحديد سجلين من جميع النتائج المطابقة.|تم تحديد :count سجلات من جميع النتائج المطابقة.|تم تحديد :count سجلًا من جميع النتائج المطابقة.|تم تحديد :count سجل من جميع النتائج المطابقة.',
        'selected_count_all_except' => 'عدد السجلات المحددة في جميع النتائج المطابقة: :count (عدد السجلات المستبعدة: :excluded).',
        'selected_count_on_page' => 'لم يتم تحديد أي سجلات.|تم تحديد سجل واحد في هذه الصفحة.|تم تحديد سجلين في هذه الصفحة.|تم تحديد :count سجلات في هذه الصفحة.|تم تحديد :count سجلًا في هذه الصفحة.|تم تحديد :count سجل في هذه الصفحة.',
    ],
    'sorting' => [
        'fields' => [
            'column' => [
                'default' => 'الافتراضي',
                'label' => 'ترتيب حسب',
            ],
            'direction' => [
                'label' => 'اتجاه الترتيب',
                'options' => [
                    'asc' => 'تصاعدي',
                    'desc' => 'تنازلي',
                ],
            ],
        ],
    ],
    'summary' => [
        'heading' => 'الملخص',
        'subheadings' => [
            'all' => 'كافة :label',
            'group' => 'ملخص :group',
            'page' => 'هذه الصفحة',
        ],
        'summarizers' => [
            'average' => [
                'label' => 'المتوسط',
            ],
            'count' => [
                'label' => 'العدد',
            ],
            'sum' => [
                'label' => 'المجموع',
            ],
        ],
    ],
    'tabs' => [
        'label' => 'تصفية السجلات',
    ],
];
