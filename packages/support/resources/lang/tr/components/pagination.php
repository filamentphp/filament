<?php

declare(strict_types=1);

return [

    'label' => 'Sayfalandırma navigasyonu',

    'overview' => '{1} 1 sonuç görüntüleniyor|[2,*] Toplam :total sonuçtan :first ile :last arası görüntüleniyor',

    'fields' => [

        'records_per_page' => [

            'label' => 'Sayfa başına',

            'options' => [
                'all' => 'Tümü',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'İlk',
        ],

        'go_to_page' => [
            'label' => ':page. sayfaya git',
        ],

        'last' => [
            'label' => 'Son',
        ],

        'next' => [
            'label' => 'Sonraki',
        ],

        'previous' => [
            'label' => 'Önceki',
        ],

    ],

];
