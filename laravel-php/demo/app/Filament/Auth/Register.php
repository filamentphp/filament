<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\Register as BaseRegister;
use Filament\Forms\Components\TextInput;

class Register extends BaseRegister
{
    protected function getNameFormComponent(): TextInput
    {
        return parent::getNameFormComponent()->label('Full name');
    }
}
