<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RecordAction;
use Filament\Actions\ViewAction;
use Filament\Context;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\RecordPage;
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

    /** @var array<string | NavigationItem> | Closure | null */
    protected array | Closure | null $recordSubNavigation = null;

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

    /** @param array<string | NavigationItem> | Closure | null $navigation */
    public function recordSubNavigation(array | Closure | null $navigation): static
    {
        $this->recordSubNavigation = $navigation;

        return $this;
    }

    /** @internal */
    public function validateRecordSubNavigation(): void
    {
        foreach (is_array($this->recordSubNavigation) ? $this->recordSubNavigation : [] as $entry) {
            if (is_string($entry) && (! ($this->getPages()[$entry] ?? null) instanceof RecordPage)) {
                throw new LogicException("Record sub-navigation page [{$entry}] on resource [{$this->getSlug()}] must be a record page.");
            }
        }
    }

    /** @return array<string | NavigationItem> */
    public function getRecordSubNavigation(RecordPage $page): array
    {
        $navigation = ($this->recordSubNavigation instanceof Closure
            ? $this->evaluate($this->recordSubNavigation, ['record' => $page->getRecord(), 'page' => $page])
            : $this->recordSubNavigation) ?? [];
        $entries = [];

        foreach (is_array($navigation) ? $navigation : [$navigation] as $entry) {
            if (! is_string($entry) && (! $entry instanceof NavigationItem)) {
                throw new LogicException('Expected record sub-navigation page names and navigation items.');
            }

            $entries[] = $entry;
        }

        return $entries;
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

                return $panel->canAccessPageDestination($panel->getResourcePage($this, 'create'), null, parents: $this->getParentRouteKeys());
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

    /**
     * The list a user returns to, if they can open it. A nested resource falls back to its parent's record pages and list.
     *
     * @internal
     */
    final public function getAccessibleIndexUrl(Context $context): ?string
    {
        $registration = $this->resolveParentRegistration();

        if ($registration === null) {
            return $this->getAccessiblePageUrl($context, 'index');
        }

        $parent = $registration->getParentResource();
        $parentRecord = $this->getParentRecord();

        return $this->getAccessibleListUrl($context)
            ?? $parent->getAccessiblePageUrl($context, 'view', $parentRecord)
            ?? $parent->getAccessiblePageUrl($context, 'edit', $parentRecord)
            ?? $parent->getAccessibleIndexUrl($context);
    }

    /**
     * Where the user can list the resource's records. A nested resource uses its parent's explicit relation page first, then its own list, then the parent's inferred relation page.
     *
     * @internal
     */
    final public function getAccessibleListUrl(Context $context, bool $isAbsolute = true): ?string
    {
        $registration = $this->resolveParentRegistration();
        $index = fn (): ?string => $this->getAccessiblePageUrl($context, 'index', isAbsolute: $isAbsolute);

        if ($registration === null) {
            return $index();
        }

        $relationPage = fn (): ?string => $registration->getParentResource()->getAccessiblePageUrl($context, $registration->getPageName(), $this->getParentRecord(), $isAbsolute);

        return $registration->hasPageName() ? ($relationPage() ?? $index()) : ($index() ?? $relationPage());
    }

    /** @internal */
    final public function getAccessiblePageUrl(Context $context, string $name, ?Model $record = null, bool $isAbsolute = true): ?string
    {
        if (! $this->hasPage($name)) {
            return null;
        }

        $panel = Panel::fromRequest($context->request);
        $page = $panel->getResourcePage($this, $name);
        $isRecordPage = str_contains($page->getSlug(), '{record}');
        $key = $record?->getRouteKey();
        $key = is_int($key) ? (string) $key : $key;

        if ($isRecordPage !== ($record !== null) || ($isRecordPage && ! is_string($key))) {
            return null;
        }

        return ComponentOrigin::resolvePage($context, [
            'route' => "filament.{$panel->getId()}.resources.{$this->getSlug()}.{$name}",
            'page' => $page->getSlug(),
            'record' => $isRecordPage ? $key : null,
            'parents' => $this->getParentRouteKeys(),
        ], fn (): string => $this->getUrl($name, $isRecordPage ? ['record' => $record] : [], $isAbsolute), destination: true);
    }

    public function canAccessRecordPage(string $name, Model $record): bool
    {
        $key = $record->getRouteKey();

        if ((! is_int($key) && ! is_string($key)) || ($record->getRouteKeyName() !== $record->getKeyName() && ! $this->canReadFormAttribute($record, $record->getRouteKeyName()))) {
            return false;
        }

        // Outside its parent's pages, a nested record's page has no parent to open under.
        if (! $this->hasCurrentParentRecord()) {
            return false;
        }

        $panel = $this->resolvePagePanel();

        return $panel->canAccessPageDestination($panel->getResourcePage($this, $name), (string) $key, record: $record, parents: $this->getParentRouteKeys());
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
