<?php

declare(strict_types=1);

return [

    'notifications' => [

        'rejected' => [
            'title' => 'Não foi possível alterar o endereço de e-mail',
            'body' => 'A alteração de e-mail não pôde ser concluída. Tente alterar seu endereço de e-mail novamente.',
        ],

        'unavailable' => [
            'title' => 'Esse endereço de e-mail não está mais disponível.',
            'body' => 'Ele foi registrado por outra conta enquanto seu link de verificação estava pendente.',
        ],

        'verified' => [
            'title' => 'Endereço de e-mail alterado',
            'body' => 'Seu endereço de e-mail foi alterado com sucesso para :email.',
        ],

    ],

];
