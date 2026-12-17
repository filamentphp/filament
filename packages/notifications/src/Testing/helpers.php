<?php

declare(strict_types=1);

namespace Filament\Notifications\Testing;

use Filament\Notifications\Notification;
use Pest\PendingCalls\TestCall;
use Pest\Support\HigherOrderTapProxy;

function assertNotified(Notification | string | null $notification = null): HigherOrderTapProxy | TestCall
{
    Notification::assertNotified($notification);

    return test();
}
