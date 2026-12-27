<?php

namespace Acme\Billing;

use Filament\Contracts\Plugin;
use Filament\Panel;

// The plugin that the examples in `laravel-php/docs/02-panels/07-plugins.md` build up.
class BillingPlugin implements Plugin
{
    protected string $currency = 'USD';

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    public function getId(): string
    {
        return 'billing';
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function register(Panel $panel): void
    {
        $panel->resources([InvoiceResource::class])->pages([Pages\Revenue::class]);
    }

    public function boot(Panel $panel): void {}
}
