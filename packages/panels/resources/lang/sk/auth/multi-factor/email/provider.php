<?php

declare(strict_types=1);

return [
    'management_schema' => [
        'actions' => [
            'label' => 'E-mailové overovacie kódy',
            'below_content' => 'Počas prihlásenia dostanete dočasný kód na svoju e-mailovú adresu na overenie vašej identity.',
            'messages' => [
                'enabled' => 'Povolené',
                'disabled' => 'Zakázané',
            ],
        ],
    ],
    'login_form' => [
        'label' => 'Odoslať kód na váš e-mail',
        'code' => [
            'label' => 'Zadajte 6-miestny kód, ktorý sme vám poslali e-mailom',
            'validation_attribute' => 'kód',
            'actions' => [
                'resend' => [
                    'label' => 'Odoslať nový kód e-mailom',
                    'notifications' => [
                        'resent' => [
                            'title' => 'Poslali sme vám nový kód e-mailom',
                        ],
                        'throttled' => [
                            'title' => 'Príliš veľa pokusov o opätovné odoslanie. Počkajte, prosím, pred ďalšou žiadosťou o kód.',
                        ],
                    ],
                ],
            ],
            'messages' => [
                'invalid' => 'Zadaný kód je neplatný.',
            ],
        ],
    ],
];
