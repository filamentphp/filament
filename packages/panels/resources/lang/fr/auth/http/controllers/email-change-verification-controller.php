<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'L\'adresse email n\'a pas pu être modifiée',
            'body' => 'La modification de l\'adresse email n\'a pas pu aboutir. Veuillez réessayer de modifier votre adresse email.',
        ],

        'unavailable' => [
            'title' => 'Cette adresse email n\'est plus disponible.',
            'body' => 'Elle a été utilisée par un autre compte pendant que votre lien de vérification était en attente.',
        ],

        'verified' => [
            'title' => 'Email address changed',
            'body' => 'Your email address has been successfully changed to :email.',
        ],

    ],

];
