<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'Cột',

        'position' => 'Vị trí :position trên :count.',

        'position_in_group' => 'Vị trí :position trên :count trong :group.',

        'reordered' => 'Đã di chuyển :column đến vị trí :position trên :count.',

        'reordered_deferred' => 'Đã di chuyển :column đến vị trí :position trên :count. Áp dụng cột để lưu thay đổi.',

        'reordered_in_group' => 'Đã di chuyển :column đến vị trí :position trên :count trong :group.',

        'reordered_in_group_deferred' => 'Đã di chuyển :column đến vị trí :position trên :count trong :group. Áp dụng cột để lưu thay đổi.',

        'actions' => [

            'apply' => [
                'label' => 'Áp dụng cột',
            ],

            'move_up' => [
                'label' => 'Di chuyển :column lên',
            ],

            'move_down' => [
                'label' => 'Di chuyển :column xuống',
            ],

            'reorder' => [
                'label' => 'Sắp xếp lại cột',
            ],

            'reset' => [
                'label' => 'Đặt lại',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'Hành động|Hành động',
        ],

        'editable' => [
            'saving' => 'Đang lưu thay đổi...',
            'saved' => 'Đã lưu thay đổi.',
            'failure' => 'Không thể xác nhận việc lưu. Hãy tải lại trang trước khi thử lại.',
            'unavailable' => 'Không thể chỉnh sửa mục này nữa.',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'Có',
                'false' => 'Không',
            ],

        ],

        'select' => [

            'loading_message' => 'Đang tải...',

            'no_options_message' => 'Không có tùy chọn nào.',

            'no_search_results_message' => 'Không có kết quả tìm kiếm phù hợp.',

            'placeholder' => 'Chọn một tùy chọn',

            'searching_message' => 'Đang tìm...',

            'search_prompt' => 'Bắt đầu gõ để tìm kiếm...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => 'Hiển thị giảm :count',
                'expand_list' => 'Hiển thị thêm :count',
            ],

            'more_list_items' => 'và thêm :count',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => 'Chọn/bỏ chọn tất cả các mục để thực hiện tác vụ hàng loạt.',
        ],

        'bulk_select_record' => [
            'label' => 'Chọn/bỏ chọn mục :key để thực hiện tác vụ hàng loạt.',
        ],

        'bulk_select_group' => [
            'label' => 'Chọn/bỏ chọn nhóm :title để thực hiện tác vụ hàng loạt.',
        ],

        'search' => [
            'label' => 'Tìm kiếm',
            'placeholder' => 'Tìm kiếm',
            'indicator' => 'Tìm kiếm',
        ],

    ],

    'summary' => [

        'heading' => 'Tóm tắt',

        'subheadings' => [
            'all' => 'Tất cả :label',
            'group' => 'Tóm tắt :group',
            'page' => 'Trang này',
        ],

        'summarizers' => [

            'average' => [
                'label' => 'Trung bình',
            ],

            'count' => [
                'label' => 'Số lượng',
            ],

            'sum' => [
                'label' => 'Tổng cộng',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'Hoàn thành việc sắp xếp lại bản ghi',
        ],

        'enable_reordering' => [
            'label' => 'Sắp xếp lại bản ghi',
        ],

        'reorder_record' => [
            'label' => 'Sắp xếp lại mục :key',
        ],

        'move_record_up' => [
            'label' => 'Di chuyển :label lên',
        ],

        'move_record_down' => [
            'label' => 'Di chuyển :label xuống',
        ],

        'filter' => [
            'label' => 'Lọc',
        ],

        'group' => [
            'label' => 'Nhóm',
        ],

        'open_bulk_actions' => [
            'label' => 'Tác vụ hàng loạt',
        ],

        'column_manager' => [
            'label' => 'Quản lý cột',
        ],

        'toggle_record_content' => [
            'label' => 'Mở rộng/thu gọn mục :key',
        ],

    ],

    'empty' => [

        'heading' => 'Không có :model nào',

        'description' => 'Tạo một :model để bắt đầu.',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'Áp dụng bộ lọc',
            ],

            'remove' => [
                'label' => 'Xóa bộ lọc',
            ],

            'remove_all' => [
                'label' => 'Xóa toàn bộ bộ lọc',
                'tooltip' => 'Xóa toàn bộ bộ lọc',
            ],

            'reset' => [
                'label' => 'Đặt lại',
            ],

        ],

        'heading' => 'Bộ lọc',

        'indicator' => 'Bộ lọc đang áp dụng',

        'multi_select' => [
            'placeholder' => 'Tất cả',
        ],

        'select' => [

            'placeholder' => 'Tất cả',

            'relationship' => [
                'empty_option_label' => 'Không có',
            ],

        ],

        'trashed' => [

            'label' => 'Bản ghi đã xoá',

            'only_trashed' => 'Chỉ bản ghi đã xoá',

            'with_trashed' => 'Bao gồm bản ghi đã xóa',

            'without_trashed' => 'Không bao gồm bản ghi đã xóa',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'Nhóm theo',
                'placeholder' => 'Nhóm theo',
            ],

            'direction' => [

                'label' => 'Hướng nhóm',

                'options' => [
                    'asc' => 'Tăng dần',
                    'desc' => 'Giảm dần',
                ],

            ],

        ],

    ],

    'loading' => 'Đang tải...',

    'reorder_indicator' => 'Kéo và thả các bản ghi để sắp xếp lại.',

    'reordering' => [
        'position' => ':label, vị trí :position trên :count.',
        'moved' => 'Đã di chuyển :label đến vị trí :position trên :count.',
    ],

    'result_count' => '{0} Không có kết quả|[1,*] :count kết quả',

    'selection_indicator' => [

        'selected_count' => 'Đã chọn :count bản ghi',

        'actions' => [

            'select_all' => [
                'label' => 'Chọn tất cả :count',
            ],

            'deselect_all' => [
                'label' => 'Bỏ chọn tất cả',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => 'Sắp xếp theo',
            ],

            'direction' => [

                'label' => 'Hướng sắp xếp',

                'options' => [
                    'asc' => 'Tăng dần',
                    'desc' => 'Giảm dần',
                ],

            ],

        ],

    ],

    'default_model_label' => 'bản ghi',

];
