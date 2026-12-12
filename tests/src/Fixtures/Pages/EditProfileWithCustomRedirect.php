<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Pages;

use Filament\Auth\Pages\EditProfile;

class EditProfileWithCustomRedirect extends EditProfile
{
    protected function getRedirectUrl(): ?string
    {
        return '/custom-redirect';
    }
}
