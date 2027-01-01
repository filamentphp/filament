<?php

namespace Filament\Resources;

use Illuminate\Http\Request;
use stdClass;

/** @internal */
class DataRequest
{
    private const int MAX_ATTRIBUTES = 100;

    private const int MAX_TEXT = 255;

    /**
     * @param  list<string> | null  $attributes
     * @param  array<string, bool | float | int | string | array<string, mixed>>  $filters
     * @param  'asc' | 'desc'  $direction
     * @param  list<string> | null  $optionLabels
     * @param  array<string, string>  $columnSearches
     */
    public function __construct(
        public readonly ?string $key = null,
        public readonly ?string $list = null,
        public readonly ?array $attributes = null,
        public readonly array $filters = [],
        public readonly ?string $sort = null,
        public readonly string $direction = 'asc',
        public readonly int $page = 1,
        public readonly ?int $perPage = null,
        public readonly ?string $cursor = null,
        public readonly bool $hasOptions = false,
        public readonly ?string $search = null,
        public readonly ?array $optionLabels = null,
        public readonly array $columnSearches = [],
        public readonly ?string $grouping = null,
        public readonly ?string $groupingDirection = null,
    ) {}

    /** @throws InvalidSelection */
    public static function fromRequest(Request $request): self
    {
        $body = json_decode($request->getContent(), true, 8);

        if (! $request->isJson() || ! is_array($body) || (($body !== []) && array_is_list($body))) {
            throw new InvalidSelection('body');
        }

        foreach (array_keys($body) as $name) {
            if (! in_array($name, ['key', 'list', 'attributes', 'filters', 'search', 'columnSearches', 'sort', 'direction', 'grouping', 'groupingDirection', 'page', 'perPage', 'cursor', 'options', 'optionLabels'], true)) {
                throw new InvalidSelection((string) $name);
            }
        }

        $key = $body['key'] ?? null;
        $isLookup = array_key_exists('key', $body);
        $hasOptions = array_key_exists('options', $body);
        $hasLabels = array_key_exists('optionLabels', $body);
        $cursor = null;

        if (array_key_exists('cursor', $body)) {
            $cursor = $body['cursor'];

            if ($isLookup || $hasOptions || $hasLabels || ! is_string($cursor) || ($cursor === '')) {
                throw new InvalidSelection('cursor');
            }
        }

        if (($isLookup + $hasOptions + $hasLabels) > 1) {
            throw new InvalidSelection($isLookup ? 'key' : 'options');
        }

        if ($isLookup) {
            if (! self::isKey($key)) {
                throw new InvalidSelection('key');
            }

            foreach (['list', 'filters', 'sort', 'direction', 'grouping', 'groupingDirection', 'page', 'perPage'] as $name) {
                if (array_key_exists($name, $body)) {
                    throw new InvalidSelection($name);
                }
            }
        }

        if ($hasOptions || $hasLabels) {
            foreach (['attributes', 'filters', 'sort', 'direction', 'grouping', 'groupingDirection', 'page', 'perPage'] as $name) {
                if (array_key_exists($name, $body)) {
                    throw new InvalidSelection($name);
                }
            }
        }

        $list = $body['list'] ?? null;

        if (($list !== null) && (! is_string($list) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $list))) {
            throw new InvalidSelection('list');
        }

        // Laravel PHP decodes `{}` and `[]` alike, so read the raw JSON to tell a list from an object.
        $raw = json_decode($request->getContent(), false, 8);
        $isObject = static fn (string $name): bool => ($raw instanceof stdClass) && is_object($raw->{$name} ?? null);
        $attributes = $body['attributes'] ?? null;

        if (($attributes !== null) && ($isObject('attributes') || ! self::isNameList($attributes, self::MAX_ATTRIBUTES))) {
            throw new InvalidSelection('attributes');
        }

        $filters = $body['filters'] ?? [];

        if (! is_array($filters) || (($filters !== []) && array_is_list($filters))) {
            throw new InvalidSelection('filters');
        }

        $filterValues = [];

        foreach ($filters as $name => $value) {
            if (! is_string($name) || ! self::isFilterValue($value)) {
                throw new InvalidSelection('filters.' . $name);
            }

            $filterValues[$name] = $value;
        }

        $sort = $body['sort'] ?? null;
        $direction = $body['direction'] ?? 'asc';

        if (($sort !== null) && ! is_string($sort)) {
            throw new InvalidSelection('sort');
        }

        if ((array_key_exists('direction', $body) && ($sort === null)) || ! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidSelection('direction');
        }

        if (array_key_exists('grouping', $body) && ! is_string($body['grouping'])) {
            throw new InvalidSelection('grouping');
        }

        if (array_key_exists('groupingDirection', $body) && ! is_string($body['groupingDirection'])) {
            throw new InvalidSelection('groupingDirection');
        }

        $page = $body['page'] ?? 1;
        $perPage = $body['perPage'] ?? null;

        if (! is_int($page) || ($page < 1)) {
            throw new InvalidSelection('page');
        }

        if (($perPage !== null) && (! is_int($perPage) || ($perPage < 1))) {
            throw new InvalidSelection('perPage');
        }

        $search = $body['search'] ?? null;
        $columns = $body['columnSearches'] ?? [];

        if (($search !== null && ! is_string($search)) || (array_key_exists('search', $body) && ($isLookup || $hasOptions || $hasLabels || $search === null))) {
            throw new InvalidSelection('search');
        }

        if (! is_array($columns) || (array_key_exists('columnSearches', $body) && ($isLookup || $hasOptions || $hasLabels || ! $isObject('columnSearches')))) {
            throw new InvalidSelection('columnSearches');
        }

        $columnSearches = [];

        foreach ($columns as $name => $term) {
            if (! is_string($name) || ! is_string($term)) {
                throw new InvalidSelection('columnSearches.' . $name);
            }

            $columnSearches[$name] = $term;
        }

        if ($hasOptions) {
            $options = $body['options'];

            if (! is_array($options) || array_diff(array_keys($options), ['search', 'page']) !== []) {
                throw new InvalidSelection('options');
            }

            $search = $options['search'] ?? null;
            $page = $options['page'] ?? 1;

            if (($search !== null) && (! is_string($search) || (mb_strlen($search) > self::MAX_TEXT))) {
                throw new InvalidSelection('options.search');
            }

            if (! is_int($page) || ($page < 1)) {
                throw new InvalidSelection('options.page');
            }
        }

        $labels = null;

        if ($hasLabels) {
            $values = $body['optionLabels'];

            if (! is_array($values) || ! array_is_list($values) || ($values === []) || $isObject('optionLabels')) {
                throw new InvalidSelection('optionLabels');
            }

            $labels = [];

            foreach ($values as $value) {
                if (! self::isKey($value)) {
                    throw new InvalidSelection('optionLabels');
                }

                $labels[] = (string) $value;
            }

            $labels = array_values(array_unique($labels));
        }

        return new self(
            key: self::isKey($key) ? (string) $key : null,
            list: $list,
            attributes: $attributes,
            filters: $filterValues,
            sort: $sort,
            direction: $direction,
            page: $page,
            perPage: $perPage,
            cursor: $cursor,
            hasOptions: $hasOptions,
            search: $search,
            optionLabels: $labels,
            columnSearches: $columnSearches,
            grouping: $body['grouping'] ?? null,
            groupingDirection: $body['groupingDirection'] ?? null,
        );
    }

    /**
     * Narrows the offered attributes to the requested ones.
     *
     * @param  array<string, Attribute>  $offered
     * @return array<string, Attribute>
     *
     * @throws InvalidSelection
     */
    public function selectAttributes(array $offered): array
    {
        if ($this->attributes === null) {
            return $offered;
        }

        $selected = [];

        foreach ($this->attributes as $name) {
            $selected[$name] = $offered[$name] ?? throw new InvalidSelection('attributes');
        }

        return $selected;
    }

    /**
     * A filter's value, or its form's fields by name. The list validates them.
     *
     * @phpstan-assert-if-true bool | float | int | string | array<string, mixed> $value
     */
    private static function isFilterValue(mixed $value): bool
    {
        if (! is_array($value)) {
            return ($value !== null) && self::isFilterField($value);
        }

        if ((($value !== []) && array_is_list($value)) || (count($value) > self::MAX_ATTRIBUTES)) {
            return false;
        }

        foreach ($value as $name => $field) {
            // A field holds one value, or a list of them for a multiple select.
            $valid = (is_array($field) && array_is_list($field))
                ? (count($field) <= self::MAX_ATTRIBUTES) && array_all($field, static fn (mixed $item): bool => ($item !== null) && self::isFilterField($item))
                : self::isFilterField($field);

            if (! is_string($name) || ! $valid) {
                return false;
            }
        }

        return true;
    }

    private static function isFilterField(mixed $value): bool
    {
        return ($value === null) || is_bool($value) || is_int($value) || is_float($value) || (is_string($value) && (mb_strlen($value) <= self::MAX_TEXT));
    }

    /** @phpstan-assert-if-true string | int $key */
    private static function isKey(mixed $key): bool
    {
        return (is_string($key) && ($key !== '') && (mb_strlen($key) <= self::MAX_TEXT)) || is_int($key);
    }

    /** @phpstan-assert-if-true list<string> $names */
    private static function isNameList(mixed $names, int $limit): bool
    {
        if (! is_array($names) || ! array_is_list($names) || (count($names) > $limit) || (count(array_unique($names, SORT_REGULAR)) !== count($names))) {
            return false;
        }

        return array_all($names, fn ($name): bool => ! (! is_string($name) || ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)?\z/', $name)));
    }
}
