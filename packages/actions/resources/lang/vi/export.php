<?php

declare(strict_types=1);

return [

    'label' => 'Xuất :label',

    'modal' => [

        'heading' => 'Xuất :label',

        'form' => [

            'columns' => [

                'label' => 'Các cột',

                'actions' => [

                    'select_all' => [
                        'label' => 'Chọn tất cả',
                    ],

                    'deselect_all' => [
                        'label' => 'Bỏ chọn tất cả',
                    ],

                ],

                'form' => [

                    'is_enabled' => [
                        'label' => 'Đã bật :column',
                    ],

                    'label' => [
                        'label' => 'Nhãn của :column',
                    ],

                ],

            ],

        ],

        'actions' => [

            'export' => [
                'label' => 'Xuất',
            ],

        ],

    ],

    'notifications' => [

        'completed' => [

            'title' => 'Quá trình xuất hoàn tất',

            'actions' => [

                'download_csv' => [
                    'label' => 'Tải xuống .csv',
                ],

                'download_xlsx' => [
                    'label' => 'Tải xuống .xlsx',
                ],

            ],

        ],

        'max_rows' => [
            'title' => 'Nội dung xuất quá lớn',
            'body' => 'Bạn không thể xuất nhiều hơn :count hàng cùng lúc.',
        ],

        'no_columns' => [
            'title' => 'Chưa chọn cột nào',
            'body' => 'Vui lòng chọn ít nhất một cột để xuất.',
        ],

        'started' => [
            'title' => 'Quá trình xuất đã bắt đầu',
            'body' => 'Quá trình xuất của bạn đã bắt đầu và sẽ xử lý :count hàng trong nền. Bạn sẽ nhận được thông báo kèm liên kết tải xuống khi hoàn tất.',
        ],

    ],

    'file_name' => 'export-:export_id-:model',

];
