<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'Alamat email gagal diubah',
            'body' => 'Perubahan alamat email tidak dapat diselesaikan. Silakan coba ubah alamat email Anda lagi.',
        ],

        'unavailable' => [
            'title' => 'Alamat email tersebut tidak lagi tersedia.',
            'body' => 'Alamat email tersebut telah digunakan oleh akun lain saat tautan verifikasi Anda masih aktif.',
        ],

        'verified' => [
            'title' => 'Alamat email berhasil diubah',
            'body' => 'Alamat email Anda telah berhasil diubah menjadi :email.',
        ],

    ],

];
