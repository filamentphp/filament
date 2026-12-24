<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'Không thể thay đổi địa chỉ email',
            'body' => 'Việc thay đổi email chưa hoàn tất. Vui lòng thử thay đổi địa chỉ email lại từ đầu.',
        ],

        'unavailable' => [
            'title' => 'Địa chỉ email này không còn sử dụng được.',
            'body' => 'Một tài khoản khác đã dùng địa chỉ này trong khi liên kết xác minh của bạn chưa được mở.',
        ],

        'verified' => [
            'title' => 'Đã đổi địa chỉ email',
            'body' => 'Địa chỉ email của bạn đã được thay đổi thành công sang :email.',
        ],

    ],

];
