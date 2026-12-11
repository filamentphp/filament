<?php

declare(strict_types=1);

return [

    'notifications' => [

        'blocked' => [
            'title' => 'E-posti aadressi muutmine blokeeritud',
            'body' => 'Olete edukalt blokeerinud e-posti aadressi muutmise katse :email. Kui te ei teinud algset taotlust, palun võtke meiega kohe ühendust.',
        ],

        'failed' => [
            'title' => 'E-posti aadressi muutmise blokeerimine ebaõnnestus',
            'body' => 'Kahjuks ei suutnud te takistada e-posti aadressi muutmist :email, kuna see oli juba enne teie blokeerimist kinnitatud. Kui te ei teinud algset taotlust, palun võtke meiega kohe ühendust.',
        ],

    ],

];
