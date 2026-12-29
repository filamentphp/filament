<?php

namespace Filament\Resources\Pages;

use BackedEnum;
use Filament\Page as BasePage;
use Filament\Panel;
use Filament\Resources\Resource;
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

        if ($this instanceof EditRecord && ! str_contains($slug, '{record}')) {
            throw new LogicException('An edit page path must include `{record}`.');
        }

        if ($this instanceof ViewRecord && ! str_contains($slug, '{record}')) {
            throw new LogicException('A view page path must include `{record}`.');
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
