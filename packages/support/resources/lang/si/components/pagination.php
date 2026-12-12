<?php

declare(strict_types=1);

return [

    'label' => 'පිටු සංචලනය',

    'overview' => '{1} ප්‍රතිඵල 1 ක් පෙන්වමින්|[2,*] මුළු ප්‍රතිඵල :total න් :first සිට :last දක්වා පෙන්වමින්',

    'fields' => [

        'records_per_page' => [

            'label' => 'එක් පිටුවකට',

            'options' => [
                'all' => 'සියල්ල',
            ],

        ],

    ],

    'actions' => [

        'first' => [
            'label' => 'පළමු',
        ],

        'go_to_page' => [
            'label' => ':page පිටුවට යන්න',
        ],

        'last' => [
            'label' => 'අවසාන',
        ],

        'next' => [
            'label' => 'ඊළඟ',
        ],

        'previous' => [
            'label' => 'පෙර',
        ],

    ],

];
