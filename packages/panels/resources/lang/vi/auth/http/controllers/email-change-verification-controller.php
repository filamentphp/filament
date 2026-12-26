<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'Không thể đổi địa chỉ email',
            'body' => 'Không thể hoàn tất việc đổi email. Vui lòng thử đổi địa chỉ email lại.',
        ],

        'unavailable' => [
            'title' => 'Địa chỉ email đó không còn khả dụng.',
            'body' => 'Một tài khoản khác đã đăng ký địa chỉ này trong khi liên kết xác minh của bạn chưa được sử dụng.',
        ],

        'verified' => [
            'title' => 'Đã đổi địa chỉ email',
            'body' => 'Địa chỉ email của bạn đã được thay đổi thành công sang :email.',
        ],

    ],

];
