<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Page;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Schemas\ComponentOrigin;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

trait HasGlobalSearch
{
    protected bool $hasGlobalSearch = true;

    /** @var list<string> */
    protected array $globalSearchKeyBindings = [];

    protected int | Closure | null $globalSearchDebounce = null;

    public function globalSearch(bool $condition = true): static
    {
        $this->hasGlobalSearch = $condition;

        return $this;
    }

    public function isGlobalSearchEnabled(): bool
    {
        return $this->hasGlobalSearch && array_any($this->resources, static fn (Resource $resource): bool => $resource->canGloballySearch());
    }

    /** @param list<string> $keyBindings */
    public function globalSearchKeyBindings(array $keyBindings): static
    {
        $this->globalSearchKeyBindings = $keyBindings;

        return $this;
    }

    /** @return list<string> */
    public function getGlobalSearchKeyBindings(): array
    {
        return $this->globalSearchKeyBindings;
    }

    public function globalSearchDebounce(int | Closure | null $debounce): static
    {
        $this->globalSearchDebounce = $debounce;

        return $this;
    }

    public function getGlobalSearchDebounce(Context $context): int
    {
        $debounce = $context->evaluate($this->globalSearchDebounce) ?? 500;

        return is_int($debounce) && $debounce >= 0 ? $debounce : throw new InvalidArgumentException('Expected a non-negative global search debounce in milliseconds.');
    }

    /** @return list<array{resource: string, label: string, results: list<array{title: string, url: string, details: list<array{label: string, value: string}>}>}> */
    public function getGlobalSearchResults(string $search): array
    {
        if (! $this->hasGlobalSearch) {
            return [];
        }

        $resources = $this->resources;
        uasort($resources, static fn (Resource $left, Resource $right): int => ($left->getGlobalSearchSort() ?? 0) <=> ($right->getGlobalSearchSort() ?? 0));
        $groups = [];

        foreach ($resources as $slug => $resource) {
            $results = $resource->getGlobalSearchResults($search);

            if ($results !== []) {
                $groups[] = ['resource' => $slug, 'label' => $resource->getTitleCasePluralModelLabel(), 'results' => $results];
            }
        }

        return $groups;
    }

    /** @internal */
    public function canAccessGlobalSearchPage(Page $page, ?string $key, string $query = '', ?Model $record = null): bool
    {
        parse_str($query, $parameters);

        return ComponentOrigin::resolvePage(app(Context::class), [
            'route' => $page instanceof ResourcePage
                ? "filament.{$this->id}.resources.{$page->getResource()->getSlug()}.{$page->getName()}"
                : "filament.{$this->id}.pages.{$page->getSlug()}",
            'page' => $page->getSlug(),
            'record' => $key,
            'query' => $parameters,
        ], static function (Context $context, Page $page) use ($record): bool {
            if (! $record || ! $page instanceof ResourcePage) {
                return true;
            }

            if ($page instanceof EditRecord) {
                return $record->is($page->getRecord());
            }

            return $page->getResource()->canView($record) && ($page->getName() !== 'edit' || $page->getResource()->canEdit($record));
        }) === true;
    }

    /** @internal */
    public function canOpenGlobalSearchResult(Resource $resource, Model $record, string $url): bool
    {
        $destination = UriResolver::resolve(new Uri(request()->fullUrl()), new Uri($url));

        if ($destination->getHost() !== request()->getHost()) {
            return true;
        }

        $path = rtrim(UriResolver::removeDotSegments(rawurldecode($destination->getPath())), '/');

        foreach ($this->pages as $page) {
            $route = rawurldecode($this->url($page));
            $key = null;

            if ($page instanceof ResourcePage && str_contains($route, '{record}')) {
                [$prefix, $suffix] = explode('{record}', $route, 2);

                if (! preg_match('~^' . preg_quote($prefix, '~') . '([^/]+)' . preg_quote($suffix, '~') . '$~D', $path, $parameters)) {
                    continue;
                }

                $key = $parameters[1];
                $routeKey = $record->getRouteKey();

                if ($page->getResource() !== $resource || (! is_string($routeKey) && ! is_int($routeKey)) || $key !== (string) $routeKey) {
                    return false;
                }
            } elseif ($path !== $route) {
                continue;
            }

            return $this->canAccessGlobalSearchPage($page, $key, $destination->getQuery(), $key === null ? null : $record);
        }

        return true;
    }
}
