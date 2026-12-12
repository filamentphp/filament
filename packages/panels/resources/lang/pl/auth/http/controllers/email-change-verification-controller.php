<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'Nie udało się zmienić adresu e-mail',
            'body' => 'Nie udało się zmienić adresu e-mail. Spróbuj ponownie zmienić swój adres e-mail.',
        ],

        'unavailable' => [
            'title' => 'Ten adres e-mail jest już niedostępny.',
            'body' => 'Adres e-mail został przypisany do innego konta zanim kliknięto w link weryfikacyjny.',
        ],

        'verified' => [
            'title' => 'Adres e-mail został zmieniony',
            'body' => 'Twój adres e-mail został pomyślnie zmieniony na :email.',
        ],

    ],

];
