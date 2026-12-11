<?php

declare(strict_types=1);

return [

    'notifications' => [

        'unavailable' => [
            'title' => 'Mejladressen är inte längre tillgänglig.',
            'body' => 'Den har registrerats av ett annat konto medan din verifieringslänk fortfarande var giltig.',
        ],

        'verified' => [
            'title' => 'Mejladress har ändrats',
            'body' => 'Din mejladress har ändrats till :email.',
        ],

    ],

];
