<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'E-mailovú adresu sa nepodarilo zmeniť',
            'body' => 'Zmenu e-mailovej adresy sa nepodarilo dokončiť. Skúste ju prosím zmeniť znova.',
        ],

        'unavailable' => [
            'title' => 'Táto e-mailová adresa už nie je dostupná.',
            'body' => 'Iný účet si ju nárokoval počas platnosti vášho overovacieho odkazu.',
        ],

        'verified' => [
            'title' => 'E-mailová adresa bola zmenená',
            'body' => 'Vaša e-mailová adresa bola úspešne zmenená na :email.',
        ],

    ],

];
