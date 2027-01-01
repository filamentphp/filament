<?php

namespace Filament\Http;

use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ResourceController
{
    public function __invoke(Request $request): JsonResponse
    {
        $panel = Panel::fromRequest($request);
        /** @var string $slug */
        $slug = $request->route('filamentResource');
        /** @var string | null $key */
        $key = $request->route('key');
        /** @var string | null $list */
        $list = $request->route('filamentList');
        $api = $panel->getResourceApi($slug);
        abort_unless($key === null ? ($list === null ? $api->hasDefaultList() : in_array($list, $api->getLists(), true)) : $api->hasRecord(), 404);

        return self::read($panel->getResource($slug), $slug, $api, $key, $list, $request->server->getString('QUERY_STRING'));
    }

    /**
     * Reads a record, or a list without a key, from the parameters of an API query string.
     *
     * @internal
     */
    public static function read(Resource $resource, string $slug, Api $api, ?string $key, ?string $list, string $query): JsonResponse
    {
        try {
            [$fields, $selection] = self::selection($query, $slug, $key !== null);
        } catch (InvalidSelection $exception) {
            return self::invalid($exception->field);
        }

        try {
            if ($key !== null) {
                $record = $resource->findForApi($api, self::recordKey($resource, $key)) ?? abort(404);

                return response()->json(['data' => self::record($record, $slug, $fields, $resource->getParentPivotValues([$record->key])[$record->key] ?? [])]);
            }

            [$page, $summaries] = $resource->paginateForApi($api, $list, ...$selection);
            $pivot = $resource->getParentPivotValues(array_map(static fn (Record $record): int | string => $record->key, $page->items()));

            return response()->json([
                'data' => array_map(static fn (Record $record): array => self::record($record, $slug, $fields, $pivot[$record->key] ?? []), $page->items()),
                'meta' => [...ListSelection::pagination($page), ...($summaries === [] ? [] : ['summaries' => $summaries])],
            ]);
        } catch (InvalidSelection $exception) {
            return self::invalid(match ($exception->field) {
                'page' => 'page[number]',
                'cursor' => 'page[cursor]',
                'perPage' => 'page[size]',
                'searchTerm' => 'searchTerm',
                'sort', 'direction' => 'sort',
                'grouping', 'groupingDirection' => 'groupBy',
                'summaries.all', 'summaries.page', 'summaries.groups' => 'summaries[' . substr($exception->field, strlen('summaries.')) . ']',
                default => str_starts_with($exception->field, 'columnSearches.')
                    ? 'columnSearches[' . substr($exception->field, strlen('columnSearches.')) . ']'
                    : 'filter[' . substr($exception->field, strlen('filters.')) . ']',
            });
        }
    }

    /** @internal */
    public static function recordKey(Resource $resource, string $key): int | string
    {
        if ($resource->getSource() !== null) {
            return $key;
        }

        $model = app($resource->getModel());

        if (in_array($model->getKeyType(), ['int', 'integer'], true)) {
            if (! preg_match('/\A-?[0-9]+\z/', $key)) {
                abort(404);
            }

            $digits = ltrim($key, '-0') ?: '0';
            $key = filter_var(str_starts_with($key, '-') ? "-{$digits}" : $digits, FILTER_VALIDATE_INT);

            if ($key === false) {
                abort(404);
            }
        } elseif (in_array($model->getKeyName(), $model->uniqueIds(), true)) {
            // Let Eloquent validate UUIDs and ULIDs without fetching an unscoped record.
            $model->resolveRouteBindingQuery($model, $key, $model->getKeyName());
        }

        return $key;
    }

    private static function invalid(string $parameter): JsonResponse
    {
        return response()->json(['errors' => [[
            'status' => '400',
            'title' => Localization::get('filament-panels::resources/validation.invalid_selection'),
            'source' => ['parameter' => $parameter],
        ]]], 400, ['Content-Type' => JsonApi::MEDIA_TYPE]);
    }

    /**
     * @param  array<string, true> | null  $fields
     * @param  array<string, mixed>  $pivot  The values the caller may view on the record's link to its parent, which sparse fieldsets don't affect.
     * @return array{type: string, id: string, attributes: object, meta?: array{readIdentifier?: string, group?: array{id: string, key: ?string, title: string, description?: string}, pivot?: array<string, mixed>}}
     */
    public static function record(Record $record, string $slug, ?array $fields = null, array $pivot = []): array
    {
        $attributes = $fields === null ? $record->attributes : array_intersect_key($record->attributes, $fields);
        $meta = [
            ...($record->readIdentifier === null ? [] : ['readIdentifier' => $record->readIdentifier]),
            ...($record->group === null ? [] : ['group' => $record->group]),
            ...($pivot === [] ? [] : ['pivot' => $pivot]),
        ];

        return [
            'type' => $slug,
            'id' => (string) $record->key,
            'attributes' => (object) array_filter($attributes, JsonApi::isAttribute(...), ARRAY_FILTER_USE_KEY),
            ...($meta === [] ? [] : ['meta' => $meta]),
        ];
    }

    /** @return array{array<string, true> | null, array{filters: array<string, string | list<string> | array<string, string | list<string>>>, sort?: string, direction?: string, grouping?: string, groupingDirection?: string, page?: int, perPage?: int, searchTerm?: string, cursor?: string, columnSearches?: array<string, string>, summaries?: array{all?: list<string>, page?: list<string>, groups?: list<string>}}} */
    private static function selection(string $query, string $slug, bool $lookup): array
    {
        // PHP's parsed query has already collapsed duplicates and normalized parameter names.
        $seen = [];
        $fields = null;
        $options = ['filters' => []];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$field, $value] = array_map(urldecode(...), explode('=', $pair, 2) + [1 => '']);

            if (! mb_check_encoding([$field, $value], 'UTF-8') || ($field === '')) {
                throw new InvalidSelection('query');
            }

            if (isset($seen[$field]) && ! str_ends_with($field, '[]')) {
                throw new InvalidSelection($field);
            }

            $seen[$field] = true;

            if ($field === "fields[{$slug}]") {
                $fields = [];

                foreach ($value === '' ? [] : explode(',', $value) as $name) {
                    if (! JsonApi::isMember($name)) {
                        throw new InvalidSelection($field);
                    }

                    $fields[$name] = true;
                }

                continue;
            }

            if ($lookup) {
                throw new InvalidSelection($field);
            }

            if (preg_match('/\Afilter\[([^\]]+)\]\[\]\z/', $field, $matches) && JsonApi::isMember($matches[1])) {
                // A multiple select filter lists its choices.
                $items = $options['filters'][$matches[1]] ?? [];

                if (! is_array($items) || ! array_is_list($items)) {
                    throw new InvalidSelection($field);
                }

                $items[] = $value;
                $options['filters'][$matches[1]] = $items;
            } elseif (preg_match('/\Afilter\[([^\]]+)\](?:\[([^\]]+)\](\[\])?)?\z/', $field, $matches) && JsonApi::isMember($matches[1])) {
                $name = $matches[1];

                if (isset($matches[2])) {
                    $data = $options['filters'][$name] ?? [];

                    if (! JsonApi::isMember($matches[2]) || is_string($data)) {
                        throw new InvalidSelection($field);
                    }

                    $key = $matches[2];

                    if (isset($matches[3])) {
                        $items = $data[$key] ?? [];

                        if (is_string($items)) {
                            throw new InvalidSelection($field);
                        }

                        $items[] = $value;
                        $data[$key] = $items;
                    } elseif (isset($data[$key])) {
                        throw new InvalidSelection($field);
                    } else {
                        $data[$key] = $value;
                    }

                    $options['filters'][$name] = $data;
                } elseif (isset($options['filters'][$name])) {
                    throw new InvalidSelection($field);
                } else {
                    $options['filters'][$name] = $value;
                }
            } elseif ($field === 'page[cursor]') {
                $options['cursor'] = $value;
            } elseif (in_array($field, ['page[number]', 'page[size]'], true)) {
                $number = (int) $value;

                if (! ctype_digit($value) || ($number < 1) || ($number > JsonApi::MAX_PAGE_VALUE)) {
                    throw new InvalidSelection($field);
                }

                $options[$field === 'page[number]' ? 'page' : 'perPage'] = $number;
            } elseif (preg_match('/\Asummaries\[(all|page|groups)\]\z/', $field, $matches)) {
                $ids = explode(',', $value);

                foreach ($ids as $id) {
                    if (! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/D', $id)) {
                        throw new InvalidSelection($field);
                    }
                }

                $options['summaries'][$matches[1]] = array_values(array_unique($ids));
            } elseif ($field === 'searchTerm') {
                $options['searchTerm'] = $value;
            } elseif (preg_match('/\AcolumnSearches\[([^\]]+)\]\z/', $field, $matches) && JsonApi::isMember($matches[1])) {
                $options['columnSearches'][$matches[1]] = $value;
            } elseif ($field === 'sort') {
                $descending = str_starts_with($value, '-');
                $sort = $descending ? substr($value, 1) : $value;

                if (! JsonApi::isMember($sort)) {
                    throw new InvalidSelection($field);
                }

                $options['sort'] = $sort;
                $options['direction'] = $descending ? 'desc' : 'asc';
            } elseif ($field === 'groupBy') {
                if ($value === '') {
                    $options['grouping'] = '';

                    continue;
                }

                $descending = str_starts_with($value, '-');
                $grouping = $descending ? substr($value, 1) : $value;

                if (! array_all(explode('.', $grouping), JsonApi::isMember(...))) {
                    throw new InvalidSelection($field);
                }

                $options['grouping'] = $grouping;
                $options['groupingDirection'] = $descending ? 'desc' : 'asc';
            } else {
                throw new InvalidSelection($field);
            }
        }

        return [$fields, $options];
    }
}
