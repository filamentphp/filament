<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Notifications;

use Filament\Notifications\Notification;
use Illuminate\Routing\Controllers\HasMiddleware;

class SessionMiddlewareController implements HasMiddleware
{
    public static function middleware(): array
    {
        return ['web'];
    }

    public function __invoke(): string
    {
        Notification::make('session-route')->title('Sent on a session route')->send();

        return 'OK';
    }
}
