<?php

declare(strict_types=1);

return [

    'label' => 'Stránkování',

    'overview' => '{0} Žádné výsledky|{1} Zobrazuji 1 výsledek|[2,*] Zobrazuji :first až :last z :total výsledků',

    'fields' => [

        'records_per_page' => [
            'label' => 'na stránku',

            'options' => [
                'all' => 'Vše',
            ],
        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'První',
        ],

        'go_to_page' => [
            'label' => 'Jít na stránku :page',
        ],

        'last' => [
            'label' => 'Poslední',
        ],

        'next' => [
            'label' => 'Další',
        ],

        'previous' => [
            'label' => 'Předchozí',
        ],

    ],

];
