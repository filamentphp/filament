<?php

declare(strict_types=1);

return [

    'notifications' => [

        'blocked' => [
            'title' => 'Changement d\'adresse email bloqué',
            'body' => 'Vous avez bien bloqué une tentative de changement d\'adresse email vers :email. Si vous n\'êtes pas à l\'origine de cette demande, veuillez nous contacter immédiatement.',
        ],

        'failed' => [
            'title' => 'Échec du blocage du changement d\'adresse email',
            'body' => 'Malheureusement, vous n\'avez pas pu empêcher le remplacement de l\'adresse email par :email, car elle avait déjà été vérifiée avant que vous ne la bloquiez. Si vous n\'êtes pas à l\'origine de cette demande, veuillez nous contacter immédiatement.',
        ],

    ],

];
