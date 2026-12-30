<?php

declare(strict_types=1);

return [

    'title' => 'Tizimga kiriş',

    'heading' => 'Hisobingizga kiring',

    'actions' => [

        'register' => [
            'before' => 'yoki',
            'label' => 'hisob qaydnomasini röyxatdan ötkazing',
        ],

        'request_password_reset' => [
            'label' => 'Parolni unutdingizmi?',
        ],

    ],

    'form' => [

        'email' => [
            'label' => 'Elektron poçta manzili',
        ],

        'password' => [
            'label' => 'Parol',
        ],

        'remember' => [
            'label' => 'Meni eslab qol',
        ],

        'actions' => [

            'authenticate' => [
                'label' => 'Hisob qaydnomasiga kiriş',
            ],

        ],

    ],

    'multi_factor' => [

        'heading' => 'Şaxsingizni tasdiqlang',

        'subheading' => 'Tizimga kirişni davom ettiriş uçun şaxsingizni tasdiqlaşingiz kerak.',

        'form' => [

            'provider' => [
                'label' => 'Qanday tasdiqlaşni xohlaysiz?',
            ],

            'actions' => [

                'authenticate' => [
                    'label' => 'Kirişni tasdiqlaş',
                ],

            ],

        ],

    ],

    'messages' => [

        'failed' => 'Siz kiritgan foydalanuvçi nomi yoki parol notöğri.',

    ],

    'notifications' => [

        'throttled' => [
            'title' => 'Kiriş uçun urinişlar soni juda köp',
            'body' => 'Iltimos, :seconds soniyadan keyin qayta urinib köring.',
        ],

    ],

];
