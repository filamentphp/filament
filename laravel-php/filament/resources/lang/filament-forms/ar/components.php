<?php

return [
    'builder' => [
        'between_items' => 'الوحدتين :first و:second من :label',
        'item_actions' => 'إجراءات :position',
        'item_position' => 'الوحدة :position من :label',
        'messages' => [
            'busy' => 'انتظر حتى يكتمل التغيير الحالي.',
            'unavailable' => 'تعذّر تطبيق هذا التغيير. قد لا يكون متاحًا بعد الآن.',
        ],
        'reordering' => [
            'drag' => 'اسحب لإعادة الترتيب',
            'instructions' => 'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
            'item' => 'وحدة',
            'position' => ':label، الموضع :position من :count',
            'moved' => 'تم نقل :label إلى الموضع :position من :count',
        ],
        'actions' => [
            'clone' => [
                'label' => 'نسخ',
            ],
            'add' => [
                'label' => 'إضافة إلى :label',
                'modal' => [
                    'heading' => 'إضافة إلى :label',
                    'actions' => [
                        'add' => [
                            'label' => 'إضافة',
                        ],
                    ],
                ],
            ],
            'add_between' => [
                'label' => 'إدراج بين',
                'modal' => [
                    'heading' => 'إضافة إلى :label',
                    'actions' => [
                        'add' => [
                            'label' => 'إضافة',
                        ],
                    ],
                ],
            ],
            'delete' => [
                'label' => 'حذف',
            ],
            'edit' => [
                'label' => 'تعديل',
                'modal' => [
                    'heading' => 'تعديل القسم',
                    'actions' => [
                        'save' => [
                            'label' => 'حفظ التغييرات',
                        ],
                    ],
                ],
            ],
            'reorder' => [
                'label' => 'نقل',
            ],
            'move_down' => [
                'label' => 'تحريك لأسفل',
            ],
            'move_up' => [
                'label' => 'تحريك لأعلى',
            ],
            'collapse' => [
                'label' => 'طيّ',
            ],
            'expand' => [
                'label' => 'توسيع',
            ],
            'collapse_all' => [
                'label' => 'طيّ الكل',
            ],
            'expand_all' => [
                'label' => 'توسيع الكل',
            ],
        ],
        'block_picker' => [
            'no_search_results_message' => 'لا توجد عناصر تطابق بحثك.',
            'search_prompt' => 'البحث في العناصر',
        ],
    ],
    'checkbox_list' => [
        'actions' => [
            'deselect_all' => [
                'label' => 'إلغاء تحديد الكل',
            ],
            'select_all' => [
                'label' => 'تحديد الكل',
            ],
        ],
        'relationship_limit_message' => 'تحتوي هذه القائمة على أكثر من :limit خيار، لذا لا يمكنك تغييرها هنا. حفظ التغييرات الأخرى يترك روابطها دون تغيير.',
    ],
    'color_picker' => [
        'actions' => [
            'eye_dropper' => [
                'label' => 'اختيار لون من الشاشة',
            ],
            'open' => [
                'label' => 'فتح أداة اختيار اللون لـ :label',
            ],
        ],
        'alpha' => [
            'label' => 'العتامة',
        ],
        'area' => [
            'label' => 'التشبع والسطوع',
            'value' => 'التشبع :saturation%، السطوع :brightness%',
        ],
        'hue' => [
            'label' => 'درجة اللون',
            'value' => ':count درجة|درجة واحدة|درجتان|:count درجات|:count درجة|:count درجة',
        ],
        'panel_label' => 'أداة اختيار اللون',
        'preset_colors' => [
            'label' => 'الألوان المحددة مسبقًا',
        ],
    ],
    'date_range_picker' => [
        'placeholder' => 'اختر نطاقًا زمنيًا',
        'validation' => [
            'min_days' => 'الحد الأدنى لعدد الأيام هو :min.',
            'max_days' => 'الحد الأقصى لعدد الأيام هو :max.',
        ],
        'presets' => [
            'today' => 'اليوم',
            'yesterday' => 'أمس',
            'week_to_date' => 'من بداية الأسبوع حتى اليوم',
            'past_seven_days' => 'الأيام السبعة الماضية',
            'past_thirty_days' => 'الأيام الثلاثون الماضية',
            'month_to_date' => 'من بداية الشهر حتى اليوم',
            'previous_month' => 'الشهر السابق',
            'year_to_date' => 'من بداية السنة حتى اليوم',
        ],
    ],
    'date_time_picker' => [
        'actions' => [
            'previous_month' => [
                'label' => 'الشهر السابق',
            ],
            'next_month' => [
                'label' => 'الشهر التالي',
            ],
            'clear' => [
                'label' => 'مسح :label',
            ],
        ],
        'month_select' => [
            'label' => 'الشهر',
        ],
        'year_input' => [
            'label' => 'السنة',
        ],
        'hour_input' => [
            'label' => 'الساعة',
        ],
        'minute_input' => [
            'label' => 'الدقيقة',
        ],
        'second_input' => [
            'label' => 'الثانية',
        ],
        'placeholder' => 'اختر تاريخًا',
        'time_placeholder' => 'اختر وقتًا',
        'date_time_placeholder' => 'اختر تاريخًا ووقتًا',
    ],
    'file_upload' => [
        'actions' => [
            'cancel' => [
                'label' => 'إلغاء',
            ],
            'dismiss' => [
                'label' => 'تجاهل',
            ],
            'download' => [
                'aria_label' => 'تنزيل :name',
                'label' => 'تنزيل',
            ],
            'download_file' => [
                'label' => 'تنزيل الملف',
            ],
            'edit' => [
                'aria_label' => 'تحرير :name',
                'label' => 'تحرير الصورة',
            ],
            'edit_again' => [
                'label' => 'تحرير مرة أخرى',
            ],
            'move_earlier' => [
                'label' => 'تحريك إلى السابق',
            ],
            'move_later' => [
                'label' => 'تحريك إلى التالي',
            ],
            'open' => [
                'aria_label' => 'فتح :name',
                'label' => 'فتح في علامة تبويب جديدة',
            ],
            'open_file' => [
                'label' => 'فتح الملف',
            ],
            'remove' => [
                'aria_label' => 'إزالة :name',
                'label' => 'إزالة',
            ],
            'reorder' => [
                'description' => 'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء. يفتح Enter القائمة.',
                'label' => 'إعادة ترتيب :name',
                'tooltip' => 'اسحب لإعادة الترتيب أو انقر لعرض الخيارات',
            ],
            'retry' => [
                'label' => 'إعادة المحاولة',
            ],
            'retry_details' => [
                'label' => 'إعادة تحميل تفاصيل الملف',
            ],
            'retry_preview' => [
                'label' => 'إعادة تحميل المعاينة',
            ],
        ],
        'announcements' => [
            'accepted' => 'تم قبول :count ملفًا.|تم قبول ملف واحد.|تم قبول ملفين.|تم قبول :count ملفات.|تم قبول :count ملفًا.|تم قبول :count ملفًا.',
            'rejected' => 'تم رفض :count ملفًا.|تم رفض ملف واحد.|تم رفض ملفين.|تم رفض :count ملفات.|تم رفض :count ملفًا.|تم رفض :count ملفًا.',
            'removed' => 'تمت إزالة :count ملفًا.|تمت إزالة ملف واحد.|تمت إزالة ملفين.|تمت إزالة :count ملفات.|تمت إزالة :count ملفًا.|تمت إزالة :count ملفًا.',
        ],
        'attachment' => 'مرفق',
        'count' => ':count من :max',
        'drop_hint' => 'أو اسحب وأفلت',
        'editor' => [
            'actions' => [
                'apply' => [
                    'label' => 'تطبيق',
                ],
                'cancel' => [
                    'label' => 'إلغاء',
                ],
                'flip_horizontal' => [
                    'label' => 'قلب أفقيًا',
                ],
                'flip_vertical' => [
                    'label' => 'قلب عموديًا',
                ],
                'move_down' => [
                    'label' => 'تحريك لأسفل',
                ],
                'move_left' => [
                    'label' => 'تحريك لليسار',
                ],
                'move_right' => [
                    'label' => 'تحريك لليمين',
                ],
                'move_up' => [
                    'label' => 'تحريك لأعلى',
                ],
                'reset' => [
                    'label' => 'إعادة تعيين',
                ],
                'rotate_left' => [
                    'label' => 'تدوير لليسار',
                ],
                'rotate_right' => [
                    'label' => 'تدوير لليمين',
                ],
                'zoom_in' => [
                    'label' => 'تكبير',
                ],
                'zoom_out' => [
                    'label' => 'تصغير',
                ],
                'zoom_reset' => [
                    'aria_label' => ':zoom%، تكبير إلى 100%',
                    'label' => 'تكبير إلى 100%',
                ],
            ],
            'adjustments' => 'تعديلات الصورة',
            'aspect_ratio' => 'نسبة العرض إلى الارتفاع',
            'crop_description' => ':width في :height بكسل، عند :x، :y',
            'drag_mode' => 'وضع السحب',
            'drag_modes' => [
                'box' => 'مربع الاقتصاص',
                'frame' => 'تحريك الصورة',
            ],
            'errors' => [
                'apply' => 'تعذّر تطبيق هذا الاقتصاص. جرّب تحديدًا أصغر.',
                'draw' => 'تعذّر رسم الصورة.',
                'export' => 'لا يمكن لهذا المتصفح حفظ هذه الصيغة من الصور. اختر صيغة أخرى أو استخدم متصفحًا مختلفًا.',
                'invalid' => 'اختر صورة صالحة.',
                'load' => 'تعذّر تحميل هذه الصورة.',
                'rotate' => 'تعذّر تدوير هذه الصورة.',
            ],
            'fields' => [
                'height' => 'الارتفاع',
                'rotation' => 'التدوير',
                'width' => 'العرض',
                'x' => 'س',
                'y' => 'ص',
            ],
            'free' => 'حر',
            'handle_role' => 'مقبض تغيير الحجم',
            'handles' => [
                'e' => 'الحافة اليمنى',
                'n' => 'الحافة العلوية',
                'ne' => 'الزاوية العلوية اليمنى',
                'nw' => 'الزاوية العلوية اليسرى',
                's' => 'الحافة السفلية',
                'se' => 'الزاوية السفلية اليمنى',
                'sw' => 'الزاوية السفلية اليسرى',
                'w' => 'الحافة اليسرى',
            ],
            'heading' => [
                'crop' => 'اقتصاص الصورة',
                'edit' => 'تحرير الصورة',
            ],
            'instructions' => [
                'box' => 'اسحب المربع أو مقابضه، أو استخدم مفاتيح الأسهم لضبطها.',
                'frame' => 'اسحب الصورة أو استخدم مفاتيح الأسهم لتحديد موضعها داخل الإطار.',
            ],
            'move_image' => 'تحريك الصورة',
            'move_selection' => 'تحريك التحديد',
            'output_size' => ':width × :height بكسل',
            'pixels' => 'بكسل',
            'precision' => 'الدقة',
            'selection' => 'تحديد الاقتصاص',
            'selection_role' => 'منطقة الاقتصاص',
            'status' => [
                'applying' => 'جارٍ تطبيق التغييرات',
                'loading' => 'جارٍ تحميل الصورة…',
                'rotating' => 'جارٍ تدوير الصورة…',
            ],
            'svg_conversion' => 'يؤدي تطبيق هذا التعديل إلى تحويل SVG إلى PNG.',
            'transform_image' => 'تحويل الصورة',
            'zoom' => 'التكبير',
        ],
        'errors' => [
            'connection' => 'تحقّق من اتصالك وحاول مرة أخرى.',
            'expired' => 'انتهت صلاحية جلستك. حدّث الصفحة وحاول مرة أخرى.',
            'invalid' => 'اختر ملفًا بصيغة :types بحجم يصل إلى :limit.',
            'name' => 'اختر اسم ملف أقصر دون شرطات مائلة أو محارف تحكّم.',
            'preview' => 'المعاينة غير متاحة.',
            'rejected' => 'لم يقبل الخادم هذا الملف.',
            'retry_after' => 'حاول مرة أخرى بعد :seconds ثانية.',
            'too_large' => 'حجم الملف يتجاوز :size.',
            'too_many_files' => 'اختر ما يصل إلى :count ملفًا.',
            'too_many_requests' => 'طلبات كثيرة جدًا.',
            'too_many_uploads' => 'عمليات رفع كثيرة جدًا في الوقت نفسه.',
            'too_small' => 'اختر ملفًا بحجم :size على الأقل.',
            'unavailable' => 'الملف غير متاح.',
        ],
        'file_position' => 'الملف :position',
        'image' => 'صورة',
        'limit_reached' => 'تم بلوغ الحد الأقصى للملفات',
        'multiple_placeholder' => 'اختر ملفات',
        'or' => 'أو',
        'per_file' => ':limit لكل ملف',
        'placeholder' => 'اختر ملفًا',
        'status' => [
            'editing' => 'جارٍ التحرير…',
            'link_ready' => 'الرابط جاهز.',
            'loading' => 'جارٍ تحميل الملف…',
            'preparing' => 'جارٍ التحضير…',
            'queued' => 'جارٍ الانتظار…',
            'ready' => 'في انتظار التحرير…',
        ],
        'svg_to_png' => 'تحويل SVG إلى PNG',
        'upload_failed_message' => 'فشل الرفع.',
        'uploading_message' => 'جارٍ رفع الملف...',
    ],
    'form' => [
        'actions' => [
            'save' => [
                'label' => 'حفظ',
            ],
        ],
        'notifications' => [
            'saved' => [
                'title' => 'تم الحفظ',
            ],
        ],
    ],
    'key_value' => [
        'actions' => [
            'add' => [
                'label' => 'إضافة صف',
            ],
            'delete' => [
                'label' => 'حذف الصف',
            ],
            'reorder' => [
                'label' => 'إعادة ترتيب الصف',
            ],
        ],
        'fields' => [
            'key' => [
                'label' => 'المفتاح',
            ],
            'value' => [
                'label' => 'القيمة',
            ],
        ],
    ],
    'radio' => [
        'boolean' => [
            'false' => 'لا',
            'true' => 'نعم',
        ],
    ],
    'repeater' => [
        'actions' => [
            'add' => [
                'label' => 'إضافة إلى :label',
            ],
            'add_between' => [
                'label' => 'إدراج بين العناصر',
            ],
            'clone' => [
                'label' => 'استنساخ',
            ],
            'collapse' => [
                'label' => 'طي',
            ],
            'collapse_all' => [
                'label' => 'طي الكل',
            ],
            'delete' => [
                'label' => 'حذف',
            ],
            'expand' => [
                'label' => 'توسيع',
            ],
            'expand_all' => [
                'label' => 'توسيع الكل',
            ],
            'move_down' => [
                'label' => 'تحريك لأسفل',
            ],
            'move_up' => [
                'label' => 'تحريك لأعلى',
            ],
            'reorder' => [
                'label' => 'تحريك',
            ],
        ],
        'between_items' => 'العنصرين :first و:second من :label',
        'columns' => [
            'actions' => [
                'label' => 'الإجراءات',
            ],
        ],
        'empty' => 'لا توجد عناصر',
        'item_actions' => 'إجراءات :position',
        'item_position' => 'العنصر :position من :label',
        'messages' => [
            'busy' => 'انتظر حتى يكتمل التغيير الحالي.',
            'unavailable' => 'تعذّر تطبيق هذا التغيير. قد لا يكون متاحًا بعد الآن.',
        ],
        'reordering' => [
            'drag' => 'اسحب لإعادة الترتيب',
            'instructions' => 'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
            'item' => 'العنصر :position',
        ],
    ],
    'rich_editor' => [
        'actions' => [
            'apply' => [
                'label' => 'تطبيق',
            ],
            'attach_files' => [
                'modal' => [
                    'form' => [
                        'alt' => [
                            'label' => 'النص البديل',
                        ],
                        'width' => [
                            'label' => 'العرض بالبكسل',
                        ],
                    ],
                    'heading' => 'تعديل الصورة',
                ],
            ],
            'close_panel' => ['label' => 'إغلاق اللوحة'],
            'custom_block' => [
                'modal' => [
                    'actions' => [
                        'insert' => ['label' => 'إدراج'],
                        'save' => ['label' => 'حفظ'],
                    ],
                ],
            ],
            'grid' => [
                'modal' => [
                    'form' => [
                        'columns' => [
                            'label' => 'الأعمدة',
                        ],
                        'end_span' => [
                            'label' => 'امتداد النهاية',
                        ],
                        'from_breakpoint' => [
                            'label' => 'من نقطة التوقف',
                            'options' => [
                                'default' => 'الكل',
                                'sm' => 'صغير',
                                'md' => 'متوسط',
                                'lg' => 'كبير',
                                'xl' => 'كبير جدًا',
                                '2xl' => 'كبير جدًا جدًا',
                            ],
                        ],
                        'is_asymmetric' => [
                            'label' => 'عمودان غير متماثلين',
                        ],
                        'preset' => [
                            'label' => 'نمط جاهز',
                            'options' => [
                                'two' => 'عمودان',
                                'three' => 'ثلاثة أعمدة',
                                'four' => 'أربعة أعمدة',
                                'five' => 'خمسة أعمدة',
                                'two_start_third' => 'عمودان (الثلث في البداية)',
                                'two_end_third' => 'عمودان (الثلث في النهاية)',
                                'two_start_fourth' => 'عمودان (الربع في البداية)',
                                'two_end_fourth' => 'عمودان (الربع في النهاية)',
                            ],
                            'placeholder' => 'بدون',
                        ],
                        'start_span' => [
                            'label' => 'امتداد البداية',
                        ],
                    ],
                    'heading' => 'شبكة',
                ],
            ],
            'link' => [
                'modal' => [
                    'form' => [
                        'should_open_in_new_tab' => [
                            'label' => 'فتح في تبويب جديد',
                        ],
                        'url' => [
                            'label' => 'الرابط',
                        ],
                    ],
                    'heading' => 'رابط',
                ],
            ],
            'text_color' => [
                'modal' => [
                    'form' => [
                        'color' => [
                            'label' => 'اللون',
                            'options' => [
                                'slate' => 'إردوازي',
                                'gray' => 'رمادي',
                                'zinc' => 'زنك',
                                'neutral' => 'حيادي',
                                'stone' => 'حجري',
                                'mauve' => 'موف',
                                'olive' => 'زيتوني',
                                'mist' => 'ضبابي',
                                'taupe' => 'رمادي داكن',
                                'red' => 'أحمر',
                                'orange' => 'برتقالي',
                                'amber' => 'كهرماني',
                                'yellow' => 'أصفر',
                                'lime' => 'ليموني',
                                'green' => 'أخضر',
                                'emerald' => 'زمردي',
                                'teal' => 'أزرق مخضر',
                                'cyan' => 'سماوي (سيان)',
                                'sky' => 'سماوي',
                                'blue' => 'أزرق',
                                'indigo' => 'نيلي',
                                'violet' => 'بنفسجي',
                                'purple' => 'أرجواني',
                                'fuchsia' => 'فوشيا',
                                'pink' => 'وردي',
                                'rose' => 'وردي جوري',
                            ],
                        ],
                        'custom_color' => [
                            'label' => 'لون مخصص',
                        ],
                    ],
                    'heading' => 'لون النص',
                ],
            ],
        ],
        'custom_blocks' => [
            'actions' => [
                'clear_search' => ['label' => 'مسح البحث'],
                'delete' => ['label' => 'حذف الكتلة'],
                'edit' => ['label' => 'تعديل الكتلة'],
                'move_down' => ['label' => 'نقل الكتلة لأسفل'],
                'move_up' => ['label' => 'نقل الكتلة لأعلى'],
            ],
            'no_search_results_message' => 'لا توجد كتل تطابق بحثك.',
            'preview_failed' => 'تعذّر تحميل معاينة الكتلة.',
            'search_label' => 'البحث في الكتل',
            'search_prompt' => 'البحث في الكتل',
            'unavailable' => 'الكتلة غير متاحة',
        ],
        'details' => [
            'collapse' => 'طي محتوى التفاصيل',
            'expand' => 'توسيع محتوى التفاصيل',
        ],
        'image_unavailable' => 'الصورة غير متاحة',
        'mentions' => [
            'label' => 'الإشارات',
            'no_options_message' => 'لا توجد خيارات متاحة.',
            'no_search_results_message' => 'لا توجد نتائج تتطابق مع بحثك.',
            'search_failed' => 'تعذر تحميل الإشارات. حاول مرة أخرى.',
            'search_prompt' => 'ابدأ بالكتابة للبحث',
            'searching_message' => 'جارٍ البحث…',
        ],
        'no_merge_tag_search_results_message' => 'لا توجد حقول دمج تتطابق مع بحثك.',
        'toolbar' => [
            'contextual_label' => 'التنسيق السياقي',
            'label' => 'التنسيق',
        ],
        'tools' => [
            'align_center' => 'محاذاة للوسط',
            'align_end' => 'محاذاة للنهاية',
            'align_justify' => 'ضبط النص',
            'align_start' => 'محاذاة للبداية',
            'attach_files' => 'إرفاق ملفات',
            'blockquote' => 'اقتباس',
            'bold' => 'عريض',
            'bullet_list' => 'قائمة نقطية',
            'clear_formatting' => 'مسح التنسيق',
            'code' => 'شيفرة برمجية مضمنة',
            'code_block' => 'كتلة شيفرة برمجية',
            'custom_blocks' => 'الكتل',
            'details' => 'التفاصيل',
            'edit_image' => 'تعديل الصورة',
            'grid' => 'إدراج شبكة',
            'grid_add_column_after' => 'إضافة عمود بعد',
            'grid_add_column_before' => 'إضافة عمود قبل',
            'grid_delete' => 'حذف الشبكة',
            'grid_delete_column' => 'حذف العمود',
            'h1' => 'عنوان 1',
            'h2' => 'عنوان 2',
            'h3' => 'عنوان 3',
            'h4' => 'عنوان 4',
            'h5' => 'عنوان 5',
            'h6' => 'عنوان 6',
            'highlight' => 'تظليل',
            'horizontal_rule' => 'خط أفقي',
            'italic' => 'مائل',
            'lead' => 'نص بارز',
            'link' => 'رابط',
            'merge_tags' => 'حقول الدمج',
            'ordered_list' => 'قائمة مرقمة',
            'paragraph' => 'فقرة',
            'redo' => 'إعادة',
            'replace_image' => 'استبدال الصورة',
            'small' => 'نص صغير',
            'strike' => 'يتوسطه خط',
            'subscript' => 'نص سفلي',
            'superscript' => 'نص علوي',
            'table' => 'إدراج جدول',
            'table_add_column_after' => 'إضافة عمود بعد',
            'table_add_column_before' => 'إضافة عمود قبل',
            'table_add_row_after' => 'إضافة صف بعد',
            'table_add_row_before' => 'إضافة صف قبل',
            'table_delete' => 'حذف الجدول',
            'table_delete_column' => 'حذف العمود',
            'table_delete_row' => 'حذف الصف',
            'table_merge_cells' => 'دمج الخلايا',
            'table_split_cell' => 'تقسيم الخلية',
            'table_toggle_header_cell' => 'تبديل خلية الترويسة',
            'table_toggle_header_row' => 'تبديل صف الترويسة',
            'text_color' => 'لون النص',
            'underline' => 'تسطير',
            'undo' => 'تراجع',
        ],
        'uploading_file_message' => 'جارٍ رفع الملف...',
    ],
    'modal_table_select' => [
        'actions' => [
            'select' => [
                'label' => 'تحديد',
                'actions' => [
                    'select' => ['label' => 'تحديد'],
                ],
            ],
        ],
    ],
    'select' => [
        'actions' => [
            'clear' => [
                'label' => 'مسح :label',
            ],
            'continue' => [
                'description' => 'اضغط على Page Down للمتابعة.',
                'label' => 'متابعة',
            ],
            'create_option' => [
                'label' => 'إضافة',
                'modal' => [
                    'actions' => [
                        'create' => [
                            'label' => 'إضافة',
                        ],
                        'create_another' => [
                            'label' => 'إضافة وبدء إضافة المزيد',
                        ],
                    ],
                    'heading' => 'إضافة',
                ],
            ],
            'edit_option' => [
                'label' => 'تعديل',
                'modal' => [
                    'actions' => [
                        'save' => [
                            'label' => 'حفظ',
                        ],
                    ],
                    'heading' => 'تعديل',
                ],
            ],
            'remove_option' => [
                'label' => 'إزالة :label',
            ],
            'retry' => [
                'description' => 'اضغط على Page Down لإعادة المحاولة.',
                'label' => 'إعادة المحاولة',
            ],
        ],
        'announcements' => [
            'end_of_results' => ':total نتيجة. نهاية النتائج.|نتيجة واحدة. نهاية النتائج.|نتيجتان. نهاية النتائج.|:total نتائج. نهاية النتائج.|:total نتيجة. نهاية النتائج.|:total نتيجة. نهاية النتائج.',
            'loaded' => ':total نتيجة|نتيجة واحدة|نتيجتان|:total نتائج|:total نتيجة|:total نتيجة',
            'loading' => 'جارٍ التحميل',
            'more_available' => 'تم تحميل :total نتيجة. توجد المزيد.|تم تحميل نتيجة واحدة. توجد المزيد.|تم تحميل نتيجتين. توجد المزيد.|تم تحميل :total نتائج. توجد المزيد.|تم تحميل :total نتيجة. توجد المزيد.|تم تحميل :total نتيجة. توجد المزيد.',
            'no_results' => 'لا توجد نتائج',
            'removed' => 'تمت إزالة :label',
            'results' => ':count نتيجة|نتيجة واحدة|نتيجتان|:count نتائج|:count نتيجة|:count نتيجة',
        ],
        'boolean' => [
            'false' => 'لا',
            'true' => 'نعم',
        ],
        'error_message' => 'فشل البحث. حاول مرة أخرى.',
        'load_failed' => 'تعذّر تحميل الخيارات.',
        'loading_options' => 'جارٍ تحميل الخيارات...',
        'max_items_message' => '{1} يمكنك اختيار عنصر واحد فقط.|{2} يمكنك اختيار عنصرين فقط.|[3,10] يمكنك اختيار :count عناصر فقط.|[11,*] يمكنك اختيار :count عنصراً فقط.',
        'no_new_matches' => 'لا توجد نتائج مطابقة جديدة.',
        'no_options_message' => 'لا توجد خيارات متاحة.',
        'no_search_results_message' => 'لا توجد خيارات مطابقة لبحثك.',
        'page_down' => 'Page Down',
        'placeholder' => 'اختر خيارًا',
        'relationship_limit_message' => 'لا يمكنك تعديل أكثر من :limit رابط هنا. ستبقى هذه الروابط كما هي عند حفظ التغييرات الأخرى.',
        'search_failed' => 'فشل البحث.',
        'search_label' => 'البحث في :label',
        'search_placeholder' => 'بحث…',
        'search_prompt' => 'ابدأ الكتابة للبحث',
        'searching_message' => 'جارٍ البحث...',
    ],
    'tags_input' => [
        'actions' => [
            'delete' => [
                'label' => 'حذف :tag',
            ],
        ],
        'placeholder' => 'كلمة مفتاحية جديدة',
        'reordering' => [
            'drag' => 'اسحب لإعادة الترتيب',
            'instructions' => 'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
            'position' => ':label، الموضع :position من :count',
        ],
        'suggestions' => ':count اقتراح|اقتراح واحد|اقتراحان|:count اقتراحات|:count اقتراحًا|:count اقتراح',
        'tag_added' => 'تمت الإضافة: :tag',
        'tag_removed' => 'تمت الإزالة: :tag',
    ],
    'text_input' => [
        'actions' => [
            'copy' => [
                'message' => 'تم النسخ',
            ],
            'decrease' => [
                'label' => 'تقليل :label',
            ],
            'increase' => [
                'label' => 'زيادة :label',
            ],
            'show_password' => [
                'label' => 'إظهار كلمة المرور',
            ],
        ],
        'max_length' => 'استخدم :count حرفًا على الأكثر.|استخدم حرفًا واحدًا على الأكثر.|استخدم حرفين على الأكثر.|استخدم :count أحرف على الأكثر.|استخدم :count حرفًا على الأكثر.|استخدم :count حرفًا على الأكثر.',
        'min_length' => 'استخدم :count حرفًا على الأقل.|استخدم حرفًا واحدًا على الأقل.|استخدم حرفين على الأقل.|استخدم :count أحرف على الأقل.|استخدم :count حرفًا على الأقل.|استخدم :count حرفًا على الأقل.',
    ],
    'toggle_buttons' => [
        'boolean' => [
            'false' => 'لا',
            'true' => 'نعم',
        ],
    ],
];
