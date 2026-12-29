<?php

declare(strict_types=1);

return [

    'label' => 'Nastaviť',

    'modal' => [

        'heading' => 'Nastaviť e-mailové overovacie kódy',

        'description' => 'Pri každom prihlásení alebo vykonávaní citlivých akcií budete musieť zadať 6-miestny kód, ktorý Vám pošleme e-mailom. Skontrolujte svoj e-mail a zadajte 6-miestny kód na dokončenie nastavenia.',

        'form' => [

            'code' => [

                'label' => 'Zadajte 6-miestny kód, ktorý sme Vám poslali e-mailom',

                'validation_attribute' => 'kód',

                'actions' => [

                    'resend' => [

                        'label' => 'Odoslať nový kód e-mailom',

                        'notifications' => [

                            'resent' => [
                                'title' => 'Poslali sme Vám nový kód e-mailom',
                            ],

                            'throttled' => [
                                'title' => 'Príliš veľa pokusov o opätovné odoslanie. Počkajte, prosím, pred ďalšou žiadosťou o kód.',
                            ],
                        ],

                    ],

                ],

                'messages' => [

                    'invalid' => 'Zadaný kód je neplatný.',

                    'rate_limited' => 'Príliš veľa pokusov. Skúste to neskôr.',

                ],

            ],

        ],

        'actions' => [

            'submit' => [
                'label' => 'Povoliť e-mailové overovacie kódy',
            ],

        ],

    ],

    'notifications' => [

        'enabled' => [
            'title' => 'E-mailové overovacie kódy boli povolené',
        ],

    ],

];
