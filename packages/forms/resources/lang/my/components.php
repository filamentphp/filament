<?php

declare(strict_types=1);

return [
    'builder' => [
        'actions' => [
            'clone' => [
                'label' => 'ပုံတူကူးရန်',
            ],
            'add' => [
                'label' => ':label သို့ ထည့်သွင်းရန်',
                'modal' => [
                    'heading' => ':label သို့ ထည့်သွင်းရန်',
                    'actions' => [
                        'add' => [
                            'label' => 'ထည့်သွင်းရန်',
                        ],
                    ],
                ],
            ],
            'add_between' => [
                'label' => 'အပိုင်းများကြားတွင် ထည့်သွင်းရန်',
                'modal' => [
                    'heading' => ':label သို့ ထည့်သွင်းရန်',
                    'actions' => [
                        'add' => [
                            'label' => 'ထည့်သွင်းရန်',
                        ],
                    ],
                ],
            ],
            'delete' => [
                'label' => 'ဖျက်ရန်',
            ],
            'edit' => [
                'label' => 'ပြင်ဆင်ရန်',
                'modal' => [
                    'heading' => 'အပိုင်းကို ပြင်ဆင်ရန်',
                    'actions' => [
                        'save' => [
                            'label' => 'အပြောင်းအလဲများကို သိမ်းဆည်းရန်',
                        ],
                    ],
                ],
            ],
            'reorder' => [
                'label' => 'ရွှေ့ရန်',
            ],
            'move_down' => [
                'label' => 'အောက်သို့ ရွှေ့ရန်',
            ],
            'move_up' => [
                'label' => 'အပေါ်သို့ ရွှေ့ရန်',
            ],
            'collapse' => [
                'label' => 'ချုံ့ရန်',
            ],
            'expand' => [
                'label' => 'ချဲ့ရန်',
            ],
            'collapse_all' => [
                'label' => 'အားလုံးချုံ့ရန်',
            ],
            'expand_all' => [
                'label' => 'အားလုံးချဲ့ရန်',
            ],
        ],
    ],
    'checkbox_list' => [
        'actions' => [
            'deselect_all' => [
                'label' => 'အားလုံးရွေးချယ်ခြင်းမှ ဖယ်ရှားရန်',
            ],
            'select_all' => [
                'label' => 'အားလုံးရွေးချယ်ရန်',
            ],
        ],
    ],
    'color_picker' => [
        'panel_label' => 'အရောင်ရွေးချယ်ကိရိယာ',
    ],
    'date_time_picker' => [
        'month_select' => [
            'label' => 'လ',
        ],
        'year_input' => [
            'label' => 'နှစ်',
        ],
        'hour_input' => [
            'label' => 'နာရီ',
        ],
        'minute_input' => [
            'label' => 'မိနစ်',
        ],
        'second_input' => [
            'label' => 'စက္ကန့်',
        ],
    ],
    'file_upload' => [
        'actions' => [
            'download' => [
                'label' => 'ဒေါင်းလုဒ်လုပ်ရန်',
            ],
            'open' => [
                'label' => 'တက်ဘ်အသစ်တွင် ဖွင့်ရန်',
            ],
        ],
        'editor' => [
            'label' => 'ပုံတည်းဖြတ်ကိရိယာ',
            'actions' => [
                'cancel' => [
                    'label' => 'ပယ်ဖျက်ရန်',
                ],
                'drag_crop' => [
                    'label' => 'ဖြတ်ညှပ်ရန် ဆွဲချမုဒ်',
                ],
                'drag_move' => [
                    'label' => 'ရွှေ့ရန် ဆွဲချမုဒ်',
                ],
                'flip_horizontal' => [
                    'label' => 'ပုံကို အလျားလိုက် ပြောင်းပြန်လှန်ရန်',
                ],
                'flip_vertical' => [
                    'label' => 'ပုံကို ဒေါင်လိုက် ပြောင်းပြန်လှန်ရန်',
                ],
                'move_down' => [
                    'label' => 'ပုံကို အောက်သို့ရွှေ့ရန်',
                ],
                'move_left' => [
                    'label' => 'ပုံကို ဘယ်ဘက်သို့ရွှေ့ရန်',
                ],
                'move_right' => [
                    'label' => 'ပုံကို ညာဘက်သို့ရွှေ့ရန်',
                ],
                'move_up' => [
                    'label' => 'ပုံကို အပေါ်သို့ရွှေ့ရန်',
                ],
                'reset' => [
                    'label' => 'ပြန်လည်သတ်မှတ်ရန်',
                ],
                'rotate_left' => [
                    'label' => 'ပုံကို ဘယ်ဘက်သို့လှည့်ရန်',
                ],
                'rotate_right' => [
                    'label' => 'ပုံကို ညာဘက်သို့လှည့်ရန်',
                ],
                'set_aspect_ratio' => [
                    'label' => 'အချိုးကို :ratio သို့ သတ်မှတ်ရန်',
                ],
                'save' => [
                    'label' => 'သိမ်းဆည်းရန်',
                ],
                'zoom_100' => [
                    'label' => 'ပုံကို ၁၀၀% ချဲ့ရန်',
                ],
                'zoom_in' => [
                    'label' => 'ချဲ့ရန်',
                ],
                'zoom_out' => [
                    'label' => 'ချုံ့ရန်',
                ],
            ],
            'fields' => [
                'height' => [
                    'label' => 'အမြင့်',
                    'unit' => 'px',
                ],
                'rotation' => [
                    'label' => 'လှည့်ခြင်း',
                    'unit' => 'deg',
                ],
                'width' => [
                    'label' => 'အကျယ်',
                    'unit' => 'px',
                ],
                'x_position' => [
                    'label' => 'X',
                    'unit' => 'px',
                ],
                'y_position' => [
                    'label' => 'Y',
                    'unit' => 'px',
                ],
            ],
            'aspect_ratios' => [
                'label' => 'အချိုးများ',
                'no_fixed' => [
                    'label' => 'အသင့်အတင့်',
                ],
            ],
            'svg' => [
                'messages' => [
                    'confirmation' => 'SVG ဖိုင်များကို တည်းဖြတ်ခြင်းသည် အရွယ်အစားချဲ့သည့်အခါ အရည်အသွေးကျဆင်းခြင်းကို ဖြစ်စေနိုင်သောကြောင့် အကြံပြုထားခြင်း မရှိပါ။\\n ဆက်လက်လုပ်ဆောင်ရန် သေချာပါသလား။',
                    'disabled' => 'SVG ဖိုင်များကို တည်းဖြတ်ခြင်းသည် အရွယ်အစားချဲ့သည့်အခါ အရည်အသွေးကျဆင်းခြင်းကို ဖြစ်စေနိုင်သောကြောင့် ပိတ်ထားပါသည်။',
                ],
            ],
        ],
    ],
    'key_value' => [
        'actions' => [
            'add' => [
                'label' => 'အတန်း ထည့်သွင်းရန်',
            ],
            'delete' => [
                'label' => 'အတန်း ဖျက်ရန်',
            ],
            'reorder' => [
                'label' => 'အတန်း ပြန်စီရန်',
            ],
        ],
        'columns' => [
            'actions' => [
                'label' => 'လုပ်ဆောင်ချက်များ',
            ],
            'reorder' => [
                'label' => 'အစီအစဉ်ပြန်စီရန်',
            ],
        ],
        'fields' => [
            'key' => [
                'label' => 'သော့',
            ],
            'value' => [
                'label' => 'တန်ဖိုး',
            ],
        ],
    ],
    'markdown_editor' => [
        'file_attachments_accepted_file_types_message' => 'တင်သောဖိုင်များသည် :values အမျိုးအစား ဖြစ်ရပါမည်။',
        'file_attachments_max_size_message' => 'တင်သောဖိုင်များသည် :max ကီလိုဘိုက်ထက် မကြီးရပါ။',
        'tools' => [
            'attach_files' => 'ဖိုင်များ ပူးတွဲရန်',
            'blockquote' => 'ကိုးကားချက်',
            'bold' => 'စာလုံးထူ',
            'bullet_list' => 'အမှတ်အသားစာရင်း',
            'code_block' => 'ကုဒ်အပိုင်း',
            'heading' => 'ခေါင်းစဉ်',
            'italic' => 'စာလုံးစောင်း',
            'link' => 'လင့်ခ်',
            'ordered_list' => 'နံပါတ်တပ်စာရင်း',
            'redo' => 'ပြန်လုပ်ရန်',
            'strike' => 'လျှောက်ဖျက်မျဉ်း',
            'table' => 'ဇယား',
            'undo' => 'နောက်ပြန်ဆုတ်ရန်',
        ],
    ],
    'modal_table_select' => [
        'actions' => [
            'select' => [
                'label' => 'ရွေးချယ်ပါ',
                'actions' => [
                    'select' => [
                        'label' => 'ရွေးချယ်ပါ',
                    ],
                ],
            ],
        ],
    ],
    'radio' => [
        'boolean' => [
            'true' => 'Yes',
            'false' => 'No',
        ],
    ],
    'repeater' => [
        'columns' => [
            'actions' => [
                'label' => 'လုပ်ဆောင်ချက်များ',
            ],
            'reorder' => [
                'label' => 'အစီအစဉ်ပြန်စီရန်',
            ],
        ],
        'actions' => [
            'add' => [
                'label' => ':label သို့ ထည့်သွင်းရန်',
            ],
            'add_between' => [
                'label' => 'အပိုင်းများကြားတွင် ထည့်သွင်းရန်',
            ],
            'delete' => [
                'label' => 'ဖျက်ရန်',
            ],
            'clone' => [
                'label' => 'ပုံတူကူးရန်',
            ],
            'reorder' => [
                'label' => 'ရွှေ့ရန်',
            ],
            'move_down' => [
                'label' => 'အောက်သို့ရွှေ့ရန်',
            ],
            'move_up' => [
                'label' => 'အပေါ်သို့ရွှေ့ရန်',
            ],
            'collapse' => [
                'label' => 'ချုံ့ရန်',
            ],
            'expand' => [
                'label' => 'ချဲ့ရန်',
            ],
            'collapse_all' => [
                'label' => 'အားလုံးချုံ့ရန်',
            ],
            'expand_all' => [
                'label' => 'အားလုံးချဲ့ရန်',
            ],
        ],
    ],
    'rich_editor' => [
        'actions' => [
            'attach_files' => [
                'label' => 'ဖိုင်တင်ရန်',
                'modal' => [
                    'heading' => 'ဖိုင်တင်ရန်',
                    'form' => [
                        'file' => [
                            'label' => [
                                'new' => 'ဖိုင်',
                                'existing' => 'ဖိုင်ကို အစားထိုးရန်',
                            ],
                        ],
                        'alt' => [
                            'label' => [
                                'new' => 'အစားထိုးစာသား',
                                'existing' => 'အစားထိုးစာသား ပြောင်းရန်',
                            ],
                        ],
                    ],
                ],
            ],
            'custom_block' => [
                'modal' => [
                    'actions' => [
                        'insert' => [
                            'label' => 'ထည့်သွင်းရန်',
                        ],
                        'save' => [
                            'label' => 'သိမ်းရန်',
                        ],
                    ],
                ],
            ],
            'grid' => [
                'label' => 'ကော်လံကွက်',
                'modal' => [
                    'heading' => 'ကော်လံကွက်',
                    'form' => [
                        'preset' => [
                            'label' => 'ကြိုတင်သတ်မှတ်ထားသော',
                            'placeholder' => 'မရှိပါ',
                            'options' => [
                                'two' => 'နှစ်',
                                'three' => 'သုံး',
                                'four' => 'လေး',
                                'five' => 'ငါး',
                                'two_start_third' => 'နှစ်ကော်လံ (အစကော်လံ သုံးပုံတစ်ပုံ)',
                                'two_end_third' => 'နှစ်ကော်လံ (အဆုံးကော်လံ သုံးပုံတစ်ပုံ)',
                                'two_start_fourth' => 'နှစ်ကော်လံ (အစကော်လံ လေးပုံတစ်ပုံ)',
                                'two_end_fourth' => 'နှစ်ကော်လံ (အဆုံးကော်လံ လေးပုံတစ်ပုံ)',
                            ],
                        ],
                        'columns' => [
                            'label' => 'ကော်လံများ',
                        ],
                        'from_breakpoint' => [
                            'label' => 'မျက်နှာပြင်အရွယ်အစားမှစ၍',
                            'options' => [
                                'default' => 'အားလုံး',
                                'sm' => 'သေး',
                                'md' => 'အလယ်အလတ်',
                                'lg' => 'ကြီး',
                                'xl' => 'အလွန်ကြီး',
                                '2xl' => 'အလွန်ကြီးသော မျက်နှာပြင်',
                            ],
                        ],
                        'is_asymmetric' => [
                            'label' => 'အကျယ်မညီသော ကော်လံနှစ်ခု',
                        ],
                        'start_span' => [
                            'label' => 'အစဘက် အကျယ်',
                        ],
                        'end_span' => [
                            'label' => 'အဆုံးဘက် အကျယ်',
                        ],
                    ],
                ],
            ],
            'link' => [
                'label' => 'လင့်ခ်',
                'modal' => [
                    'heading' => 'လင့်ခ်',
                    'form' => [
                        'url' => [
                            'label' => 'URL',
                        ],
                        'should_open_in_new_tab' => [
                            'label' => 'တက်ဘ်အသစ်တွင် ဖွင့်ရန်',
                        ],
                    ],
                ],
            ],
            'text_color' => [
                'label' => 'စာသားအရောင်',
                'modal' => [
                    'heading' => 'စာသားအရောင်',
                    'form' => [
                        'color' => [
                            'label' => 'အရောင်',
                            'options' => [
                                'slate' => 'ကျောက်သင်ပုန်းရောင်',
                                'gray' => 'မီးခိုးရောင်',
                                'zinc' => 'သွပ်ရောင်',
                                'neutral' => 'ကြားနေရောင်',
                                'stone' => 'ကျောက်ရောင်',
                                'mauve' => 'ခရမ်းဖျော့ရောင်',
                                'olive' => 'သံလွင်စိမ်းရောင်',
                                'mist' => 'မြူရောင်',
                                'taupe' => 'မီးခိုးညိုရောင်',
                                'red' => 'အနီရောင်',
                                'orange' => 'လိမ္မော်ရောင်',
                                'amber' => 'ပယင်းရောင်',
                                'yellow' => 'အဝါရောင်',
                                'lime' => 'သံပုရာစိမ်းရောင်',
                                'green' => 'အစိမ်းရောင်',
                                'emerald' => 'မြစိမ်းရောင်',
                                'teal' => 'စိမ်းပြာရင့်ရောင်',
                                'cyan' => 'စိမ်းပြာရောင်',
                                'sky' => 'ကောင်းကင်ပြာရောင်',
                                'blue' => 'အပြာရောင်',
                                'indigo' => 'မဲနယ်ရောင်',
                                'violet' => 'ခရမ်းပြာရောင်',
                                'purple' => 'ခရမ်းရောင်',
                                'fuchsia' => 'ပန်းခရမ်းရောင်',
                                'pink' => 'ပန်းရောင်',
                                'rose' => 'နှင်းဆီရောင်',
                            ],
                        ],
                        'custom_color' => [
                            'label' => 'စိတ်ကြိုက်အရောင်',
                        ],
                    ],
                ],
            ],
        ],
        'file_attachments_accepted_file_types_message' => 'တင်သောဖိုင်များသည် :values အမျိုးအစား ဖြစ်ရပါမည်။',
        'file_attachments_max_size_message' => 'တင်သောဖိုင်များသည် :max ကီလိုဘိုက်ထက် မကြီးရပါ။',
        'no_merge_tag_search_results_message' => 'ကိုက်ညီသော ပေါင်းစည်းတဂ် မရှိပါ။',
        'mentions' => [
            'no_options_message' => 'ရွေးချယ်စရာ မရှိပါ။',
            'no_search_results_message' => 'သင့်ရှာဖွေမှုနှင့် ကိုက်ညီသော ရလဒ် မရှိပါ။',
            'search_prompt' => 'ရှာဖွေရန် စာရိုက်ပါ...',
            'searching_message' => 'ရှာဖွေနေသည်...',
        ],
        'toolbar' => [
            'label' => 'တည်းဖြတ်ကိရိယာဘား',
        ],
        'tools' => [
            'align_center' => 'အလယ်သို့ ညှိရန်',
            'align_end' => 'အဆုံးဘက်သို့ ညှိရန်',
            'align_justify' => 'အစွန်းနှစ်ဖက်ညီ ညှိရန်',
            'align_start' => 'အစဘက်သို့ ညှိရန်',
            'attach_files' => 'ဖိုင်များ ပူးတွဲရန်',
            'blockquote' => 'ကိုးကားချက်',
            'bold' => 'စာလုံးထူ',
            'bullet_list' => 'အမှတ်အသားစာရင်း',
            'clear_formatting' => 'စာသားပုံစံကို ရှင်းရန်',
            'code' => 'ကုဒ်',
            'code_block' => 'ကုဒ်အပိုင်း',
            'custom_blocks' => 'အကြောင်းအရာအပိုင်းများ',
            'details' => 'အသေးစိတ်',
            'h1' => 'ခေါင်းစဉ်',
            'h2' => 'ခေါင်းစဉ်ခွဲ',
            'h3' => 'ခေါင်းစဉ်ခွဲငယ်',
            'h4' => 'ခေါင်းစဉ် ၄',
            'h5' => 'ခေါင်းစဉ် ၅',
            'h6' => 'ခေါင်းစဉ် ၆',
            'grid' => 'ကော်လံကွက်',
            'grid_delete' => 'ကော်လံကွက်ကို ဖျက်ရန်',
            'highlight' => 'မီးမောင်းထိုးရန်',
            'horizontal_rule' => 'အလျားလိုက်မျဉ်း',
            'italic' => 'စာလုံးစောင်း',
            'lead' => 'အဓိကစာသား',
            'link' => 'လင့်ခ်',
            'merge_tags' => 'ပေါင်းစည်းတဂ်များ',
            'ordered_list' => 'နံပါတ်တပ်စာရင်း',
            'paragraph' => 'စာပိုဒ်',
            'redo' => 'ပြန်လုပ်ရန်',
            'small' => 'စာသားအသေး',
            'strike' => 'လျှောက်ဖျက်မျဉ်း',
            'subscript' => 'အောက်ညွှန်း',
            'superscript' => 'အပေါ်ညွှန်း',
            'table' => 'ဇယား',
            'table_delete' => 'ဇယားကို ဖျက်ရန်',
            'table_add_column_before' => 'ရှေ့တွင် ကော်လံထည့်ရန်',
            'table_add_column_after' => 'နောက်တွင် ကော်လံထည့်ရန်',
            'table_delete_column' => 'ကော်လံကို ဖျက်ရန်',
            'table_add_row_before' => 'အပေါ်တွင် အတန်းထည့်ရန်',
            'table_add_row_after' => 'အောက်တွင် အတန်းထည့်ရန်',
            'table_delete_row' => 'အတန်းကို ဖျက်ရန်',
            'table_merge_cells' => 'ဆဲလ်များကို ပေါင်းရန်',
            'table_split_cell' => 'ဆဲလ်ကို ခွဲရန်',
            'table_toggle_header_row' => 'ခေါင်းစီးအတန်းကို ပြောင်းရန်',
            'table_toggle_header_cell' => 'ခေါင်းစီးဆဲလ်ကို ပြောင်းရန်',
            'text_color' => 'စာသားအရောင်',
            'underline' => 'အောက်လိုင်း',
            'undo' => 'နောက်ပြန်ဆုတ်ရန်',
        ],
        'uploading_file_message' => 'ဖိုင်တင်နေသည်...',
    ],
    'select' => [
        'actions' => [
            'clear' => [
                'label' => 'ရှင်းလင်းရန်',
            ],
            'create_option' => [
                'label' => 'အသစ်ဖန်တီးရန်',
                'modal' => [
                    'heading' => 'အသစ်ဖန်တီးရန်',
                    'actions' => [
                        'create' => [
                            'label' => 'ဖန်တီးရန်',
                        ],
                        'create_another' => [
                            'label' => 'ဖန်တီးပြီး နောက်တစ်ခုဖန်တီးရန်',
                        ],
                    ],
                ],
            ],
            'edit_option' => [
                'label' => 'ပြင်ဆင်ရန်',
                'modal' => [
                    'heading' => 'ပြင်ဆင်ရန်',
                    'actions' => [
                        'save' => [
                            'label' => 'သိမ်းဆည်းရန်',
                        ],
                    ],
                ],
            ],
            'remove_option' => [
                'label' => ':label ကို ဖယ်ရှားရန်',
            ],
        ],
        'boolean' => [
            'true' => 'ဟုတ်',
            'false' => 'မဟုတ်',
        ],
        'loading_message' => 'ဖွင့်နေသည်...',
        'max_items_message' => ':count ခုသာ ရွေးချယ်နိုင်ပါသည်။',
        'no_options_message' => 'ရွေးချယ်စရာ မရှိပါ။',
        'no_search_results_message' => 'ရှာဖွေမှုနှင့် ကိုက်ညီသော ရွေးချယ်စရာများ မရှိပါ။',
        'placeholder' => 'ရွေးချယ်စရာတစ်ခုကို ရွေးချယ်ပါ',
        'searching_message' => 'ရှာဖွေနေသည်...',
        'search_label' => 'ရှာဖွေရန်',
        'search_prompt' => 'ရှာဖွေရန် စာရိုက်ထည့်ပါ...',
    ],
    'tags_input' => [
        'actions' => [
            'delete' => [
                'label' => 'ဖျက်ရန်',
            ],
        ],
        'placeholder' => 'တဂ်အသစ်',
        'tag_added' => 'ထည့်ပြီး: :tag',
        'tag_removed' => 'ဖယ်ရှားပြီး: :tag',
    ],
    'text_input' => [
        'actions' => [
            'copy' => [
                'label' => 'ကူးယူရန်',
                'message' => 'ကူးယူပြီးပါပြီ',
            ],
            'hide_password' => [
                'label' => 'စကားဝှက်ဖျောက်ရန်',
            ],
            'show_password' => [
                'label' => 'စကားဝှက်ပြရန်',
            ],
        ],
    ],
    'toggle_buttons' => [
        'boolean' => [
            'true' => 'ဟုတ်',
            'false' => 'မဟုတ်',
        ],
    ],
];
