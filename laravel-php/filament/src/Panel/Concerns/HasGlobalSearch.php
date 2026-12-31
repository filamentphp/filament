<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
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
            $parents = [];

            if ($page instanceof ResourcePage && str_contains($route, '{')) {
                // Each parameter, such as `{record}` or a nested resource's parent, matches one path segment.
                $pattern = implode('', array_map(
                    static fn (string $part): string => preg_match('~\A\{(\w+)\}\z~', $part, $name) ? "(?P<{$name[1]}>[^/]+)" : preg_quote($part, '~'),
                    preg_split('~(\{\w+\})~', $route, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [],
                ));

                if (! preg_match('~^' . $pattern . '$~D', $path, $parameters)) {
                    continue;
                }

                $parents = array_filter($parameters, static fn (mixed $name): bool => is_string($name) && ($name !== 'record'), ARRAY_FILTER_USE_KEY);

                if (str_contains($route, '{record}')) {
                    $key = $parameters['record'];
                    $routeKey = $record->getRouteKey();

                    // A nested result stays under the parents it was found under.
                    if ($page->getResource() !== $resource || (! is_string($routeKey) && ! is_int($routeKey)) || $key !== (string) $routeKey || $parents !== $resource->getParentRouteKeys()) {
                        return false;
                    }
                }
            } elseif ($path !== $route) {
                continue;
            }

            return $this->canAccessPageDestination($page, $key, $destination->getQuery(), $key === null ? null : $record, $parents);
        }

        return true;
    }
}
