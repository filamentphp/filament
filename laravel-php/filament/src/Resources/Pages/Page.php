<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteOrRestoreAction;
use Filament\Actions\EditAction;
use Filament\Actions\RecordAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Context;
use Filament\Localization;
use Filament\Page as BasePage;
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

    public static function route(string $path): static
    {
        $page = static::make();
        $page->slug = $path;

        return $page;
    }

    /** @internal */
    final public function registerOnResource(Resource $resource, string $name): static
    {
        if (! preg_match('~\A[\w-]+\z~', $name)) {
            throw new LogicException("Invalid resource page name [{$name}].");
        }

        $this->resource = $resource;
        $this->name = $name;

        $slug = $this->getSlug();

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
        return rtrim($this->getResource()->getSlug() . '/' . ltrim($this->getRoutePath(), '/'), '/');
    }

    /** @internal */
    public function overlaps(self $other): bool
    {
        $segments = explode('/', $this->getSlug());
        $otherSegments = explode('/', $other->getSlug());

        if (count($segments) !== count($otherSegments)) {
            return false;
        }

        return array_all($segments, fn ($segment, $index) => ! ($segment !== '{record}' && $otherSegments[$index] !== '{record}' && $segment !== $otherSegments[$index]));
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

        if ($resource->hasPage('index') && $panel->getPageAuthorizationResponse($panel->getResourcePage($resource, 'index'))->allowed()) {
            return [$resource->getUrl(isAbsolute: false) => $resource->getBreadcrumb(), $this->getBreadcrumb()];
        }

        return [$resource->getBreadcrumb(), $this->getBreadcrumb()];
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
        return ($this->getName() === 'index') && parent::shouldRegisterNavigation() && $this->getResource()->shouldRegisterNavigation();
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : $this->getResource()->getNavigationLabel();
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return parent::getNavigationIcon() ?? $this->getResource()->getNavigationIcon();
    }

    public function getActiveNavigationIcon(): string | BackedEnum | null
    {
        if (filled($this->activeNavigationIcon) || filled($this->navigationIcon)) {
            return parent::getActiveNavigationIcon();
        }

        return $this->getResource()->getActiveNavigationIcon();
    }

    public function getNavigationGroup(): string | UnitEnum | null
    {
        return parent::getNavigationGroup() ?? $this->getResource()->getNavigationGroup();
    }

    public function getNavigationSort(): ?int
    {
        return parent::getNavigationSort() ?? $this->getResource()->getNavigationSort();
    }
}
