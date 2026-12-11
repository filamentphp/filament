<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'No se pudo cambiar la dirección de correo electrónico',
            'body' => 'No se pudo completar el cambio de correo electrónico. Por favor, intente cambiar su dirección de correo electrónico nuevamente.',
        ],

        'unavailable' => [
            'title' => 'Esa dirección de correo electrónico ya no está disponible.',
            'body' => 'Fue reclamado por otra cuenta mientras el enlace de verificación estaba pendiente.',
        ],

        'verified' => [
            'title' => 'Dirección de correo electrónico cambiada',
            'body' => 'Su dirección de correo electrónico ha sido cambiada con éxito a :email.',
        ],

    ],

];
