<?php

namespace Filament\Resources\Concerns;

use Filament\Context;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasPages
{
    /** @var array<string, Page> */
    protected array $pages = [];

    protected bool $shouldProtectAgainstConflicts = false;

    public function protectAgainstConflicts(bool $condition = true): static
    {
        $this->shouldProtectAgainstConflicts = $condition;

        return $this;
    }

    public function shouldProtectAgainstConflicts(): bool
    {
        return $this->shouldProtectAgainstConflicts;
    }

    /** @param array<string, Page> $pages */
    public function pages(array $pages): static
    {
        if ($this->registeredSlug !== null) {
            throw new LogicException('Set the resource pages before registering it on a panel.');
        }

        $this->pages = $pages;

        return $this;
    }

    /** @return array<string, Page> */
    public function getPages(): array
    {
        return $this->pages;
    }

    public function hasPage(string $name): bool
    {
        return isset($this->getPages()[$name]);
    }

    /** @internal */
    final public function getAccessibleIndexUrl(Context $context): ?string
    {
        if (! $this->hasPage('index')) {
            return null;
        }

        $panel = Panel::fromRequest($context->request);

        return ComponentOrigin::resolvePage($context, [
            'route' => "filament.{$panel->getId()}.resources.{$this->getSlug()}.index",
            'page' => $panel->getResourcePage($this, 'index')->getSlug(),
            'record' => null,
        ], fn (): string => $this->getUrl(), destination: true);
    }

    /** @internal */
    public function canAccessRecordPage(string $name, Model $record): bool
    {
        $key = $record->getRouteKey();

        if ((! is_int($key) && ! is_string($key)) || ($record->getRouteKeyName() !== $record->getKeyName() && ! $this->canReadFormAttribute($record, $record->getRouteKeyName()))) {
            return false;
        }

        $panel = $this->resolvePagePanel();

        return $panel->canAccessPageDestination($panel->getResourcePage($this, $name), (string) $key, record: $record);
    }

    /** @param array<array-key, mixed> $parameters */
    public function getUrl(
        ?string $name = null,
        array $parameters = [],
        bool $isAbsolute = true,
        ?string $panel = null,
        ?Model $tenant = null,
    ): string {
        return $this->resolvePagePanel($panel)->resourcePageUrl($this, $name ?? 'index', $parameters, $isAbsolute, $tenant);
    }

    private function resolvePagePanel(?string $panel = null): Panel
    {
        if ($panel === null) {
            $current = request()->route('filamentPanel');
            $panel = is_string($current) && isset($this->panels[$current]) ? $current : null;

            if (($panel === null) && (count($this->panels) === 1)) {
                $panel = array_key_first($this->panels);
            }
        }

        if ($panel === null) {
            throw new LogicException('Register the resource on a panel and specify the panel when there is more than one.');
        }

        return $this->panels[$panel] ?? throw new LogicException("This resource is not registered on panel [{$panel}].");
    }
}
