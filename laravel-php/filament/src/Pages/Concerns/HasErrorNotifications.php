<?php

namespace Filament\Pages\Concerns;

use Filament\Panel;
use Filament\Resources\Resource;

trait HasErrorNotifications
{
    protected ?bool $hasErrorNotifications = null;

    /**
     * @var array<array{ title: string, body?: string } | array{ hidden: true } | array{ disabled: true }>
     */
    protected array $errorNotifications = [];

    protected function setUpErrorNotifications(): void {}

    public function errorNotifications(?bool $condition = true): static
    {
        $this->hasErrorNotifications = $condition;

        return $this;
    }

    public function registerErrorNotification(string $title, ?string $body = null, ?int $statusCode = null): static
    {
        $this->errorNotifications[$statusCode ?? ''] = [
            'title' => $title,
            ...(blank($body) ? [] : ['body' => $body]),
        ];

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

    public function hasErrorNotifications(): bool
    {
        return $this->hasErrorNotifications ?? $this->getErrorNotificationDefaults()->hasErrorNotifications();
    }

    protected function getErrorNotificationDefaults(): Panel | Resource
    {
        return Panel::fromRequest(request());
    }

    /**
     * @return array<array{ title: string, body?: string } | array{ hidden: true } | array{ disabled: true }>
     */
    public function getErrorNotifications(): array
    {
        $configured = $this->errorNotifications;

        try {
            $this->setUpErrorNotifications();

            return $this->errorNotifications + $this->getErrorNotificationDefaults()->getErrorNotifications();
        } finally {
            $this->errorNotifications = $configured;
        }
    }
}
