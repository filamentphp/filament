<?php

declare(strict_types=1);

return [

    'single' => [

        'label' => 'ភ្ជាប់ទំនាក់ទំនង',

        'modal' => [

            'heading' => 'ភ្ជាប់ទំនាក់ទំនង :label',

            'fields' => [

                'record_id' => [
                    'label' => 'ទិន្នន័យ',
                ],

            ],

            'actions' => [

                'associate' => [
                    'label' => 'ភ្ជាប់ទំនាក់ទំនង',
                ],

                'associate_another' => [
                    'label' => 'ភ្ជាប់ទំនាក់ទំនង & ភ្ជាប់ទំនាក់ទំនងមួយទៀត',
                ],

            ],

        ],

        'notifications' => [

            'associated' => [
                'title' => 'បានភ្ជាប់ទំនាក់ទំនង',
            ],

        ],

    ],

];
