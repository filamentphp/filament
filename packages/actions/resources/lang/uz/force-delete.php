<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => "Majburiy o'chirish",

        'modal' => [

            'heading' => ":labelni majburiy o'chirish",

            'actions' => [

                'delete' => [
                    'label' => "O'chirish",
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => "O'chirildi",
            ],

        ],

    ],

    'multiple' => [

        'label' => "Tanlanganlarni majburiy o'chirish",

        'modal' => [

            'heading' => ":labelni majburiy o'chirish",

            'actions' => [

                'delete' => [
                    'label' => "O'chirish",
                ],

            ],

        ],

        'notifications' => [

            'deleted' => [
                'title' => "O'chirildi",
            ],

            'deleted_partial' => [
                'title' => ":total tadan :count tasi o'chirildi",
                'missing_authorization_failure_message' => ":count ta yozuvni o'chirishga ruxsatingiz yo'q.",
                'missing_processing_failure_message' => ":count ta yozuvni o'chirib bo'lmadi.",
            ],

            'deleted_none' => [
                'title' => "O'chirib bo'lmadi",
                'missing_authorization_failure_message' => ":count ta yozuvni o'chirishga ruxsatingiz yo'q.",
                'missing_processing_failure_message' => ":count ta yozuvni o'chirib bo'lmadi.",
            ],

        ],

    ],

];
