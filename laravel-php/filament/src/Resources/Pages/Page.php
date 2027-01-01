<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteOrRestoreAction;
use Filament\Actions\EditAction;
use Filament\Actions\RecordAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Context;
use Filament\Localization;
use Filament\Page as BasePage;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use UnitEnum;

class Page extends BasePage
{
    private ?Resource $resource = null;

    private ?string $name = null;

    private ?string $routePrefix = null;

    public static function route(string $path): static
    {
        $page = static::make();
        $page->slug = $path;

        return $page;
    }

    /** @internal */
    final public function registerOnResource(Resource $resource, string $name, ?Panel $panel = null): static
    {
        if (! preg_match('~\A[\w-]+\z~', $name)) {
            throw new LogicException("Invalid resource page name [{$name}].");
        }

        $this->resource = $resource;
        $this->name = $name;
        $this->routePrefix = $resource->isNested() ? $resource->getRoutePath($panel) : null;

        $slug = rtrim($resource->getSlug() . '/' . ltrim($this->getRoutePath(), '/'), '/');

        if ($this instanceof RecordPage && ! str_contains($slug, '{record}')) {
            throw new LogicException('A record page path must include `{record}`.');
        }

        if (! preg_match('~\A[\w-]+(?:/(?:[\w-]+|\{record\}))*\z~', $slug) || (substr_count($slug, '{record}') > ($name === 'index' ? 0 : 1))) {
            throw new LogicException("Invalid resource page path [{$slug}].");
        }

        return $this;
    }

    final public function getResource(): Resource
    {
        return $this->resource ?? throw new LogicException('Register the page on a resource first.');
    }

    final public function getName(): string
    {
        return $this->name ?? throw new LogicException('Register the page on a resource first.');
    }

    public function getRoutePath(): string
    {
        return $this->slug ?? '/';
    }

    public function getSlug(): string
    {
        return rtrim(($this->routePrefix ?? $this->getResource()->getSlug()) . '/' . ltrim($this->getRoutePath(), '/'), '/');
    }

    /** @internal */
    public function overlaps(self $other): bool
    {
        $segments = explode('/', $this->getSlug());
        $otherSegments = explode('/', $other->getSlug());

        if (count($segments) !== count($otherSegments)) {
            return false;
        }

        $matchesSame = array_all($segments, static fn (string $segment, int $index): bool => ($segment === $otherSegments[$index]) || str_starts_with($segment, '{') || str_starts_with($otherSegments[$index], '{'));

        if (! $matchesSame || (str_contains($this->getSlug(), '{record}') === str_contains($other->getSlug(), '{record}'))) {
            return $matchesSame;
        }

        // A page without a record registers first, so it may share URLs with a record page only where it is more specific, such as `create` beside `{record}`.
        [$first, $second] = str_contains($this->getSlug(), '{record}') ? [$otherSegments, $segments] : [$segments, $otherSegments];
        $isLiteral = static fn (string $segment): bool => ! str_starts_with($segment, '{');
        $isNeverLessSpecific = array_all($first, static fn (string $segment, int $index): bool => ($segment === $second[$index]) || ! $isLiteral($second[$index]));
        $isSometimesMoreSpecific = array_any($first, static fn (string $segment, int $index): bool => $isLiteral($segment) && ! $isLiteral($second[$index]));

        return ! ($isNeverLessSpecific && $isSometimesMoreSpecific);
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Str::headline($this->getName());
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? $this->getTitle();
    }

    /** @return array<string> */
    protected function getDefaultBreadcrumbs(): array
    {
        $resource = $this->getResource();
        $panel = Panel::fromRequest(request());
        $context = app(Context::class, ['request' => request()]);
        $breadcrumbs = $resource->getParentBreadcrumbs($context);
        $url = match (true) {
            $resource->isNested() => $resource->getAccessibleListUrl($context, isAbsolute: false),
            $resource->hasPage('index') && $panel->getPageAuthorizationResponse($panel->getResourcePage($resource, 'index'))->allowed() => $resource->getUrl(isAbsolute: false),
            default => null,
        };

        if ($url === null) {
            $breadcrumbs[] = $resource->getBreadcrumb();
        } else {
            $breadcrumbs[$url] = $resource->getBreadcrumb();
        }

        $breadcrumbs[] = $this->getBreadcrumb();

        return $breadcrumbs;
    }

    public function getProps(Context $context, string $url): array
    {
        $props = parent::getProps($context, $url);
        $resource = $this->getResource();

        // The browser title names the parent, so tabs under different parents stay distinguishable.
        if (blank($this->title) && ($registration = $resource->resolveParentRegistration()) !== null) {
            $props['title'] = $this->getTitle() . ' - ' . $registration->getParentResource()->getRecordTitle($resource->getParentRecord() ?? abort(404));
        }

        return $props;
    }

    protected function getErrorNotificationDefaults(): Resource
    {
        return $this->getResource();
    }

    /** @internal */
    public function configureAction(RecordAction $action, Context $context, string $address, bool $isHeader): void
    {
        $resource = $this->getResource();

        if (! $action->bindDefaults($context, $resource->getActionRecords(), $address)) {
            return;
        }

        if ($isHeader && $this instanceof ListRecords && ($action instanceof CreateAction || $action instanceof EditAction)) {
            // Unlike a table action, a page header action has no table to refresh after saving.
            $action->defaultSuccessRedirectUrl(static fn (Context $context): string => $context->request->fullUrl());
        }

        if ($action->getParentRelationship() !== null) {
            return;
        }

        if ($isHeader && $action instanceof ReplicateAction && str_contains($this->getSlug(), '{record}')) {
            // Staying on the original would invite editing it by mistake.
            $action->defaultSuccessRedirectUrl(static fn (Model $replica): ?string => $resource->hasPage('edit') && $resource->canAccessRecordPage('edit', $replica)
                ? $resource->getUrl('edit', ['record' => $replica])
                : null);

            return;
        }

        if ($isHeader && $action instanceof DeleteOrRestoreAction && str_contains($this->getSlug(), '{record}')) {
            $restore = $action instanceof RestoreAction;
            $action->defaultSuccessRedirectUrl(static function (Context $context) use ($resource, $restore): ?string {
                $record = $context->getSubject();
                $key = $record instanceof Record ? $record->key : ($record instanceof Model ? $record->getRouteKey() : null);

                if ((! is_string($key) && ! is_int($key)) || (string) $key !== $context->request->route('record')) {
                    return null;
                }

                if ($restore) {
                    return $context->request->fullUrl();
                }

                return $resource->getAccessibleIndexUrl($context) ?? Panel::fromRequest($context->request)->getHomeUrl();
            });

            return;
        }

        if (($this instanceof EditRecord && $action instanceof EditAction) || ($this instanceof ViewRecord && $action instanceof ViewAction)) {
            return;
        }

        $resource->configureActionUrl($action, $this);
    }

    /**
     * @template TAction of CreateAction | EditAction
     *
     * @param  class-string<TAction>  $class
     * @return TAction
     */
    protected function getFormAction(string $class): CreateAction | EditAction
    {
        $resource = $this->getResource();
        $name = $class::getDefaultName();

        if (! in_array($name, $resource->getRegisteredActionNames(), true)) {
            // Bind the page's own handler for receipts without registering it on the resource.
            return $class::make()->bindRegistration(function () use ($resource, $name): void {
                abort_if(request()->route('filamentPage') !== $this->getSlug() || in_array($name, $resource->getRegisteredActionNames(), true), 404);
            }, $resource);
        }

        $action = $resource->getAction($name);

        if (! $action instanceof $class) {
            throw new LogicException("The [{$name}] page requires [{$class}] for the registered [{$name}] action.");
        }

        return $action;
    }

    protected function getCancelFormAction(string $labelKey): ?Action
    {
        $resource = $this->getResource();

        if (! $resource->hasPage('index')) {
            return null;
        }

        return Action::make('cancel')
            ->label(static fn (): string => Localization::get($labelKey))
            ->color('gray')
            ->visible(static fn (Context $context): bool => $resource->getAccessibleIndexUrl($context) !== null)
            ->url(static fn (): string => $resource->getUrl());
    }

    public function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && (($this->getName() !== 'index') || ((! $this->getResource()->isNested()) && $this->getResource()->shouldRegisterNavigation()));
    }

    public function getNavigationLabel(): string
    {
        if (filled($this->navigationLabel) || ($this->getName() !== 'index')) {
            return parent::getNavigationLabel();
        }

        return $this->getResource()->getNavigationLabel();
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return parent::getNavigationIcon() ?? ($this->getName() === 'index' ? $this->getResource()->getNavigationIcon() : null);
    }

    public function getActiveNavigationIcon(): string | BackedEnum | null
    {
        if (filled($this->activeNavigationIcon) || filled($this->navigationIcon) || ($this->getName() !== 'index')) {
            return parent::getActiveNavigationIcon();
        }

        return $this->getResource()->getActiveNavigationIcon();
    }

    public function getNavigationGroup(): string | UnitEnum | null
    {
        return parent::getNavigationGroup() ?? ($this->getName() === 'index' ? $this->getResource()->getNavigationGroup() : null);
    }

    public function getNavigationSort(): ?int
    {
        return parent::getNavigationSort() ?? ($this->getName() === 'index' ? $this->getResource()->getNavigationSort() : null);
    }

    public function getSubNavigationPosition(): SubNavigationPosition
    {
        return $this->subNavigationPosition ?? $this->getResource()->getSubNavigationPosition();
    }
}
