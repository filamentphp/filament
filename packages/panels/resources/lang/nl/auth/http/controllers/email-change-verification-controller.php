<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'E-mailadres kon niet worden gewijzigd',
            'body' => 'De e-mailwijziging kon niet worden voltooid. Probeer je e-mailadres opnieuw te wijzigen.',
        ],

        'unavailable' => [
            'title' => 'Dat e-mailadres is niet meer beschikbaar.',
            'body' => 'Het is door een ander account in gebruik genomen terwijl je verificatielink nog openstond.',
        ],

        'verified' => [
            'title' => 'E-mailadres gewijzigd',
            'body' => 'Uw e-mailadres is succesvol gewijzigd naar :email.',
        ],

    ],

];
