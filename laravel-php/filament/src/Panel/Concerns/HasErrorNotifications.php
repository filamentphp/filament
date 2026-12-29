<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Localization;

trait HasErrorNotifications
{
    protected bool | Closure $hasErrorNotifications = true;

    /**
     * @var array<array{ title: string | Closure(mixed ...): string, body: string | Closure(mixed ...): ?string | null } | array{ hidden: true } | array{ disabled: true }>
     */
    protected array $errorNotifications = [];

    public function errorNotifications(bool | Closure $condition = true): static
    {
        $this->hasErrorNotifications = $condition;

        return $this;
    }

    public function hasErrorNotifications(): bool
    {
        return (bool) app(Context::class)->evaluate($this->hasErrorNotifications);
    }

    public function registerErrorNotification(string | Closure $title, string | Closure | null $body = null, ?int $statusCode = null): static
    {
        $this->errorNotifications[$statusCode ?? ''] = ['title' => $title, 'body' => $body];

        return $this;
    }

    public function hiddenErrorNotification(int $statusCode): static
    {
        $this->errorNotifications[$statusCode] = ['hidden' => true];

        return $this;
    }

    public function disabledErrorNotification(int $statusCode): static
    {
        $this->errorNotifications[$statusCode] = ['disabled' => true];

        return $this;
    }

    /**
     * @return array<array{ title: string, body?: string } | array{ hidden: true } | array{ disabled: true }>
     */
    public function getErrorNotifications(): array
    {
        $context = app(Context::class);
        $notifications = [];

        foreach ($this->errorNotifications as $statusCode => $notification) {
            if (! isset($notification['title'])) {
                $notifications[$statusCode] = $notification;

                continue;
            }

            $body = $context->evaluate($notification['body']);

            $notifications[$statusCode] = [
                'title' => $context->evaluate($notification['title']),
                ...(blank($body) ? [] : ['body' => $body]),
            ];
        }

        $notifications[419] ??= [
            'title' => Localization::get('filament-panels::error-notifications.page_expired.title'),
            'body' => Localization::get('filament-panels::error-notifications.page_expired.body'),
        ];

        $notifications[''] ??= [
            'title' => Localization::get('filament-panels::error-notifications.title'),
            'body' => Localization::get('filament-panels::error-notifications.body'),
        ];

        return $notifications;
    }
}
