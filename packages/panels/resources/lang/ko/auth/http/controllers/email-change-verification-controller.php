<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => '이메일 주소를 변경할 수 없습니다',
            'body' => '이메일 변경을 완료하지 못했습니다. 이메일 주소 변경을 다시 시도해 주세요.',
        ],

        'unavailable' => [
            'title' => '해당 이메일 주소는 더 이상 사용할 수 없습니다.',
            'body' => '인증 링크가 처리되기 전에 다른 계정에서 이 이메일 주소를 사용하게 되었습니다.',
        ],

        'verified' => [
            'title' => '이메일 주소 변경됨',
            'body' => '이메일 주소가 :email로 성공적으로 변경되었습니다.',
        ],

    ],

];
