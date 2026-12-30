<?php

namespace Filament\Resources\Concerns;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RecordAction;
use Filament\Actions\ViewAction;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\Record;
use Filament\Schemas\ComponentOrigin;
use Filament\Subject;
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
    public function bindPageRecord(Context $context, string $address, RecordAction $action): Context
    {
        $key = $context->request->route('record');

        if (! is_string($key) || $context->getResourcePage()?->getResource() !== $this) {
            return $context;
        }

        if ($this->getSource() !== null) {
            return Subject::related(Record::class, fn (): ?Record => Context::currentUser() ? $this->findSourceRecord($key, requireView: ! $action instanceof DeleteAction) : null, $action)->resolve($context, $address);
        }

        return Subject::related($this->getModel(), fn (): ?Model => Context::currentUser() && $this->canViewAny() ? $this->resolveRecordRouteBinding($key) : null, $action)->resolve($context, $address);
    }

    /** @internal */
    public function configureActionUrl(RecordAction $action, ?Page $page = null): void
    {
        // The modal's own schema tree no longer contains the resource table.
        if ($action instanceof ViewAction && $page === null) {
            $action->configureEditActionUrlUsing($this->configureActionUrl(...));
        }

        $destination = match (true) {
            $action instanceof CreateAction => 'create',
            $action instanceof EditAction => 'edit',
            $action instanceof ViewAction => 'view',
            default => null,
        };

        if ($destination === null || $destination === $page?->getName() || ! $this->hasPage($destination) || ($action->getRegistration() ?? [$this->getSlug(), $destination]) !== [$this->getSlug(), $destination]) {
            return;
        }

        if ($destination === 'create') {
            $action->defaultUrl(fn (): string => $this->getUrl('create'), function (): bool {
                $panel = $this->resolvePagePanel();

                return $panel->canAccessPageDestination($panel->getResourcePage($this, 'create'), null);
            });

            return;
        }

        if ($this->getSource() !== null) {
            return;
        }

        $action->defaultUrl(
            fn (Model $record): string => $this->getUrl($destination, ['record' => $record]),
            fn (Model $record): bool => $this->canAccessRecordPage($destination, $record),
        );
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

    /** @internal */
    final public function resolvePagePanel(?string $panel = null): Panel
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
