<?php

namespace Filament\Proposals;

enum Operation: string
{
    case Suggest = 'suggest';
    case View = 'view';
    case Dismiss = 'dismiss';
    case Apply = 'apply';
}
