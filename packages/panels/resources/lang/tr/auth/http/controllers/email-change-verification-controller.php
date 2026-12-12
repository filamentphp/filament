<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'E-posta adresi değiştirilemedi',
            'body' => 'E-posta değişikliği tamamlanamadı. Lütfen e-posta adresinizi yeniden değiştirmeyi deneyin.',
        ],

        'verified' => [
            'title' => 'E-posta adresi güncellendi',
            'body' => 'E-posta adresiniz başarıyla :email olarak güncellendi.',
        ],

        'unavailable' => [
            'title' => 'Bu e-posta adresi artık kullanılabilir değil.',
            'body' => 'Doğrulama bağlantınızın süresi dolmadan başka bir hesap tarafından alındı.',
        ],

    ],

];
