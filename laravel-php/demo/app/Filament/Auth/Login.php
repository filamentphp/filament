<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;

class Login extends BaseLogin
{
    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->helperText('Demo: admin@example.com / password');
    }
}
