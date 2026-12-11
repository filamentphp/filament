<?php

declare(strict_types=1);

return [

    'notifications' => [

        'unavailable' => [
            'title' => 'Questo indirizzo email non è più disponibile.',
            'body' => 'È stato rivendicato da un altro account mentre il tuo link di verifica era ancora in sospeso.',
        ],

        'verified' => [
            'title' => 'Cambio dell\'email avvenuto',
            'body' => 'La tua email è stata cambiata con successo in :email.',
        ],

    ],

];
