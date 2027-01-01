<?php

declare(strict_types=1);

namespace Filament\Notifications;

use Filament\Context;

/** @internal */
interface ResolvesDatabaseNotifications
{
    /** @param array<string, mixed> $reference */
    public function resolveDatabaseNotification(Context $context, string $sourceKey, array $reference): ?Notification;
}
