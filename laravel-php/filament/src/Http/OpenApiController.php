<?php

namespace Filament\Http;

use ArrayObject;
use BackedEnum;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionReceipts;
use Filament\Context;
use Filament\Forms\SelectOption;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\ListSelection;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Average;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Range;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

class OpenApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $panel = Panel::fromRequest($request);
        $prefix = Str::beforeLast((string) $request->route()?->getName(), 'openapi');
        $paths = [];
        $hasActions = false;

        foreach ($panel->getOpenApiResourceSlugs() as $slug) {
            $resource = $panel->getResource($slug);
            $api = $panel->getResourceApi($slug);
            $operations = $api->getRoutes();
            $actions = $panel->getApiActionNames($slug);

            if ((($operations === []) && ($actions === [])) || ! $resource->canViewAny()) {
                continue;
            }

            $model = $resource->getSource() === null ? app($resource->getModel()) : null;
            $pivot = $this->pivotProperties($resource, $panel);

            foreach ($operations as $operation => $definition) {
                $route = Route::getRoutes()->getByName("{$prefix}{$slug}.{$operation}");

                if ($route === null) {
                    continue;
                }

                $selection = $operation === 'show' ? null : $resource->apiListSelection($model, $api, $definition['list'] ?? null);
                $attributes = $selection->attributes ?? $resource->apiRecordAttributes($model, $api);
                $properties = static::properties($attributes, $model, $api);
                $path = '/' . $route->uri();
                $paths[$path]['get'] = [
                    'operationId' => "{$panel->getId()}.{$slug}.{$operation}",
                    'parameters' => static::parameters($path, $slug, array_map(strval(...), array_keys($properties)), $selection),
                    'responses' => $this->responses($slug, $properties, $selection, $resource->hasReadIdentifier(), $pivot),
                ];
            }

            foreach ($actions as $name) {
                $action = $panel->getApiAction($slug, $name);
                $route = Route::getRoutes()->getByName("{$prefix}{$slug}.actions.{$name}");

                if ($route === null) {
                    continue;
                }

                $hasActions = true;
                $stored = fn (): array => $this->storedResult(static::properties($resource->apiRecordAttributes($model, $api), $model, $api));
                $results = Route::getRoutes()->getByName("{$prefix}{$slug}.results.{$name}");
                $path = '/' . $route->uri();
                $paths[$path]['post'] = [
                    'operationId' => "{$panel->getId()}.{$slug}.actions.{$name}",
                    'parameters' => static::parameters($path, $slug, [], null),
                    'requestBody' => ['required' => true, 'content' => [JsonApi::MEDIA_TYPE => ['schema' => $this->actionRequest($action, $resource->hasReadIdentifier())]]],
                    'responses' => $this->actionResponses($action->isRetryable() ? $stored() : $this->actionResult($action), [409, 422], accepts: $results !== null),
                ];

                // Accepted work and retryable actions report the readable values they stored.
                if ($results !== null) {
                    $path = '/' . $results->uri();
                    $parameters = static::parameters($path, $slug, [], null);
                    $parameters[array_key_last($parameters)]['schema'] = $this->requestId();
                    $paths[$path]['get'] = [
                        'operationId' => "{$panel->getId()}.{$slug}.results.{$name}",
                        'parameters' => $parameters,
                        'responses' => $this->actionResponses($stored(), []),
                    ];
                }
            }
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $panel->getId() . ' API',
                'version' => '1.0.0',
                'description' => 'Requires an authenticated panel user. Send Accept: application/vnd.api+json.',
            ],
            'paths' => $paths ?: new ArrayObject,
            'components' => ['schemas' => ['Errors' => $this->errors(), ...($hasActions ? ['RejectedAction' => $this->rejectedAction()] : [])]],
        ];

        $domain = $request->route()?->getDomain();

        if ($domain !== null) {
            $port = $request->getPort();
            $suffix = $port === ($request->isSecure() ? 443 : 80) ? '' : ":{$port}";
            $server = ['url' => $request->getScheme() . '://' . $domain . $suffix];
            preg_match_all('/\{([^}]+)\}/', $domain, $matches);

            foreach ($matches[1] as $name) {
                $server['variables'][$name] = ['default' => $request->route()->originalParameter($name)];
            }

            $document['servers'] = [$server];
        }

        return response()->json($panel->modifyOpenApi($document));
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public static function properties(array $attributes, ?Model $model, Api $api): array
    {
        $properties = [];
        $casts = $model?->getCasts();

        foreach ($attributes as $attribute) {
            $name = $attribute->getName();

            if (! JsonApi::isAttribute($name)) {
                continue;
            }

            $schema = $api->getAttributeSchema($name);
            $definition = $attribute->getAttributeCase()?->getAttribute();

            if (($schema === null) && ($definition !== null)) {
                $type = $model === null ? null : $definition->getType($model);
                $nullable = $model === null || ($definition->isNullable($model) ?? true);
                $options = $definition->getOptions($model);
                $values = match (true) {
                    is_string($options) && enum_exists($options) => self::optionValues($options::cases()),
                    is_array($options) => self::optionValues($options),
                    default => [],
                };
                // PHP converts numeric string keys to integers. Use the type the record returns.
                $values = match ($type) {
                    'string' => array_map(strval(...), $values),
                    'int' => array_map(intval(...), $values),
                    'float' => array_map(floatval(...), $values),
                    'bool' => array_map(boolval(...), $values),
                    default => $values,
                };
                $type = match (true) {
                    $type === 'bool' => 'boolean',
                    $type === 'int' => 'integer',
                    $type === 'float' => 'number',
                    $type === 'string', ($type !== null) && is_a($type, DateTimeInterface::class, true) => 'string',
                    ($values !== []) && array_all($values, static fn (mixed $value): bool => is_string($value)) => 'string',
                    ($values !== []) && array_all($values, static fn (mixed $value): bool => is_int($value)) => 'integer',
                    default => null,
                };
                $description = $definition->getDescription(app(Context::class));
                $schema = new ArrayObject([
                    ...($type === null ? [] : ['type' => $nullable ? [$type, 'null'] : $type]),
                    ...($values === [] ? [] : ['enum' => $nullable ? [...$values, null] : $values]),
                    ...($description === null ? [] : ['description' => $description]),
                ]);
            }

            if ($schema === null) {
                $type = match ($model?->hasAnyGetMutator($name) ? null : ($casts[$name] ?? null)) {
                    'boolean', 'bool' => 'boolean',
                    'integer', 'int', 'timestamp' => 'integer',
                    'real', 'float', 'double' => 'number',
                    'string', 'date', 'datetime', 'immutable_date', 'immutable_datetime' => 'string',
                    default => null,
                };
                $schema = $type === null ? new ArrayObject : ['type' => [$type, 'null']];
            }

            $properties[$name] = $schema;
        }

        return $properties;
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return list<scalar>
     */
    private static function optionValues(array $options): array
    {
        $values = [];

        foreach ($options as $key => $option) {
            $group = $option instanceof SelectOption ? $option->getOptions() : $option;

            if (is_array($group)) {
                array_push($values, ...self::optionValues($group));

                continue;
            }

            $value = $option instanceof SelectOption ? $option->getValue() : $option;
            $values[] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                $option instanceof SelectOption => $value,
                default => $key,
            };
        }

        return $values;
    }

    /**
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     *
     * @internal
     */
    public static function parameters(string $path, string $slug, array $fields, ?ListSelection $selection): array
    {
        $parameters = [];
        preg_match_all('/\{([^}]+)\}/', $path, $matches);

        foreach ($matches[1] as $name) {
            $parameters[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
        }

        if ($fields !== []) {
            $parameters[] = [
                'name' => "fields[{$slug}]", 'in' => 'query', 'style' => 'form', 'explode' => false, 'allowEmptyValue' => true,
                'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $fields]],
            ];
        }

        if ($selection === null) {
            return $parameters;
        }

        foreach ($selection->filters as $filter) {
            if (! JsonApi::isMember($filter->getName())) {
                continue;
            }

            if ($filter instanceof QueryBuilder) {
                $parameters[] = [
                    'name' => "filter[{$filter->getName()}]", 'in' => 'query',
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                    'x-constraints' => (object) array_map(array_keys(...), $filter->getAvailableOperators()),
                ];

                continue;
            }

            if ($filter instanceof Filter && $filter->hasForm()) {
                $form = $filter->getForm()->render(app(Context::class), 'filters.' . $filter->getName());

                foreach ((array) $form['props']['state'] as $field => $initial) {
                    if (JsonApi::isMember((string) $field)) {
                        $parameters[] = [
                            'name' => "filter[{$filter->getName()}][{$field}]" . (is_array($initial) ? '[]' : ''),
                            'in' => 'query',
                            'schema' => is_array($initial) ? ['type' => 'array', 'items' => ['type' => 'string']] : ['type' => 'string'],
                        ];
                    }
                }

                continue;
            }

            $schema = ['type' => ($filter instanceof Filter) || ($filter instanceof TernaryFilter) ? 'boolean' : 'string'];
            $source = $selection->sourceFilters[$filter->getName()] ?? null;
            $options = null;
            $multiple = ($filter instanceof SelectFilter) && $filter->isMultiple();

            if (($filter instanceof SelectFilter) && $filter->hasRelationship()) {
                // Related records are checked when a caller chooses them, so they aren't listed.
                $parameters[] = ['name' => "filter[{$filter->getName()}]" . ($multiple ? '[]' : ''), 'in' => 'query', 'schema' => $multiple ? ['type' => 'array', 'items' => $schema] : $schema];

                continue;
            }

            if ($filter instanceof SelectFilter) {
                $options = $filter->getOptions();
                $filter = (clone $filter)->options($options);
            }

            if ($source instanceof SelectFilter) {
                $allowed = $source->getOptions();
                $source = (clone $source)->options($allowed);
                $options = $options === null ? $allowed : array_intersect_key($options, $allowed);
            }

            if ($options !== null) {
                $values = [];

                foreach (array_keys($options) as $key) {
                    $value = (string) $key;

                    $input = $multiple ? [$value] : $value;

                    if (($filter->resolveValue($input) !== null) && (($source === null) || ($source->resolveValue(($source instanceof SelectFilter) && $source->isMultiple() ? [$value] : $value) !== null))) {
                        $values[] = $value;
                    }
                }

                if ($values === []) {
                    continue;
                }

                $schema['enum'] = $values;
            }

            $parameters[] = ['name' => "filter[{$filter->getName()}]" . ($multiple ? '[]' : ''), 'in' => 'query', 'schema' => $multiple ? ['type' => 'array', 'items' => $schema] : $schema];
        }

        if ($selection->search?->enabled) {
            $parameters[] = ['name' => 'searchTerm', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 1000]];
        }

        foreach (array_keys($selection->search->individual ?? []) as $name) {
            if (JsonApi::isMember($name)) {
                $parameters[] = ['name' => "columnSearches[{$name}]", 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 1000]];
            }
        }

        $sorts = [];

        foreach ($selection->sorts as $sort) {
            if (JsonApi::isMember($sort)) {
                $sorts[] = $sort;
                $sorts[] = "-{$sort}";
            }
        }

        if ($sorts !== []) {
            $schema = ['type' => 'string', 'enum' => $sorts];

            if (($selection->sort !== null) && JsonApi::isMember($selection->sort) && in_array($selection->sort, $sorts, true)) {
                $schema['default'] = ($selection->direction === 'desc' ? '-' : '') . $selection->sort;
            }

            $parameters[] = ['name' => 'sort', 'in' => 'query', 'schema' => $schema];
        }

        $groups = [];

        foreach ($selection->groups as $group) {
            $id = $group->getId();

            if (array_all(explode('.', $id), JsonApi::isMember(...))) {
                $groups[] = $id;
                $groups[] = "-{$id}";
            }
        }

        if ($groups !== []) {
            $schema = ['type' => 'string', 'enum' => ['', ...$groups]];
            $default = $selection->grouping?->getId();

            if (($default !== null) && in_array($default, $groups, true)) {
                $schema['default'] = ($selection->groupingDirection === 'desc' ? '-' : '') . $default;
            }

            $parameters[] = ['name' => 'groupBy', 'in' => 'query', 'allowEmptyValue' => true, 'schema' => $schema];
        }

        foreach ($selection->summaryScopes as $scope => $ids) {
            $parameters[] = ['name' => "summaries[{$scope}]", 'in' => 'query', 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $ids], 'minItems' => 1, 'uniqueItems' => true]];
        }

        $sizes = array_filter(array_unique($selection->pageOptions), static fn (int $size): bool => $size <= JsonApi::MAX_PAGE_VALUE);
        $maximumPage = min(JsonApi::MAX_PAGE_VALUE, intdiv(PHP_INT_MAX, min($sizes ?: [$selection->perPage])));
        $parameters[] = $selection->paginationMode === PaginationMode::Cursor
            ? ['name' => 'page[cursor]', 'in' => 'query', 'schema' => ['type' => 'string', 'minLength' => 1]]
            : ['name' => 'page[number]', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $maximumPage, 'default' => 1]];

        if ($sizes !== []) {
            $schema = ['type' => 'integer', 'enum' => array_values($sizes)];

            if (in_array($selection->perPage, $sizes, true)) {
                $schema['default'] = $selection->perPage;
            }

            $parameters[] = ['name' => 'page[size]', 'in' => 'query', 'schema' => $schema];
        }

        return $parameters;
    }

    /**
     * Describes the pivot values that a nested resource's parent registration allows, which a record's `meta.pivot` carries when the caller may view them.
     *
     * @return array<array-key, mixed>
     */
    private function pivotProperties(Resource $resource, Panel $panel): array
    {
        $registration = $resource->resolveParentRegistration();

        if (($registration === null) || ($registration->getPivotAttributes() === []) || ($resource->getSource() !== null)) {
            return [];
        }

        $relationship = $registration->getRelationship(app($registration->getParentResource($panel)->getModel()));

        return static::properties(
            array_map(Attribute::fromAttribute(...), $registration->getPivotAttributes()),
            $relationship instanceof BelongsToMany ? $relationship->newPivot() : null,
            Api::make(),
        );
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @param  array<array-key, mixed>  $pivot
     * @return array<int | string, mixed>
     */
    private function responses(string $slug, array $properties, ?ListSelection $selection, bool $hasReadIdentifier, array $pivot): array
    {
        $record = [
            'type' => 'object', 'required' => ['type', 'id', 'attributes'],
            'properties' => [
                'type' => ['type' => 'string', 'const' => $slug],
                'id' => ['type' => 'string'],
                'attributes' => ['type' => 'object', 'properties' => array_is_list($properties) ? new ArrayObject($properties) : $properties, 'additionalProperties' => false],
            ],
        ];
        $recordMeta = $hasReadIdentifier ? ['readIdentifier' => ['type' => 'string']] : [];

        if ($pivot !== []) {
            $recordMeta['pivot'] = ['type' => 'object', 'properties' => $pivot, 'additionalProperties' => false];
        }

        if ($selection && ($selection->groups || $selection->grouping)) {
            $recordMeta['group'] = [
                'type' => 'object', 'required' => ['id', 'key', 'title'],
                'properties' => [
                    'id' => ['type' => 'string'],
                    'key' => ['type' => ['string', 'null']],
                    'title' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                ],
            ];
        }

        if ($recordMeta !== []) {
            $record['properties']['meta'] = ['type' => 'object', 'properties' => $recordMeta];
        }

        $body = ['data' => $record];

        if ($selection !== null) {
            $mode = $selection->paginationMode;
            $body['data'] = ['type' => 'array', 'items' => $record];
            $meta = [
                ...($mode === PaginationMode::Cursor ? [] : ['page' => ['type' => 'integer', 'minimum' => 1]]),
                'perPage' => ['type' => 'integer', 'minimum' => 1],
                ...match ($mode) {
                    PaginationMode::Default => ['total' => ['type' => 'integer', 'minimum' => 0]],
                    PaginationMode::Simple => ['hasMore' => ['type' => 'boolean']],
                    PaginationMode::Cursor => ['previousCursor' => ['type' => ['string', 'null']], 'nextCursor' => ['type' => ['string', 'null']]],
                },
            ];
            $required = array_keys($meta);

            if ($selection->summaryScopes !== []) {
                $values = [];

                foreach ($selection->summarizers as $id => $summarizer) {
                    // A custom calculation may return any JSON value.
                    $values[$id] = $summarizer->hasUsingCallback() ? new ArrayObject : match (true) {
                        $summarizer instanceof Count => ['type' => 'integer', 'minimum' => 0],
                        $summarizer instanceof Sum, $summarizer instanceof Average => ['type' => ['number', 'null']],
                        $summarizer instanceof Range => ['type' => 'array', 'minItems' => 2, 'maxItems' => 2],
                        default => new ArrayObject,
                    };
                }

                $object = ['type' => 'object', 'properties' => $values, 'additionalProperties' => false];
                $meta['summaries'] = ['type' => 'object', 'properties' => array_intersect_key([
                    'all' => $object,
                    'page' => $object,
                    'groups' => ['type' => 'array', 'items' => [
                        'type' => 'object', 'required' => ['id', 'key', 'values'],
                        'properties' => ['id' => ['type' => 'string'], 'key' => ['type' => ['string', 'null']], 'values' => $object],
                    ]],
                ], $selection->summaryScopes), 'additionalProperties' => false];
            }

            $body['meta'] = ['type' => 'object', 'required' => $required, 'properties' => $meta];
        }

        $schema = ['type' => 'object', 'required' => array_keys($body), 'properties' => $body];
        $responses = [200 => ['description' => 'OK', 'content' => [JsonApi::MEDIA_TYPE => ['schema' => $schema]]]];

        foreach ([400, 401, 403, 404, 406, 415, 'default'] as $status) {
            $responses[$status] = [
                'description' => Response::$statusTexts[$status] ?? 'Error',
                'content' => [JsonApi::MEDIA_TYPE => ['schema' => ['$ref' => '#/components/schemas/Errors']]],
            ];
        }

        return $responses;
    }

    /**
     * Describes the `meta.result` of `resultUsing()`, or `null` without one.
     *
     * @return array<array-key, mixed> | ArrayObject<string, mixed> | null
     */
    private function actionResult(Action $action): array | ArrayObject | null
    {
        $api = $action->getApi();

        if (! $api?->hasResultUsing()) {
            return null;
        }

        return $api->getResultSchema() ?? new ArrayObject;
    }

    /**
     * Describes the values a receipt stores, which the caller can still read.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<string, mixed>
     */
    private function storedResult(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties === [] ? new ArrayObject : $properties, 'additionalProperties' => false];
    }

    /** @return array<string, mixed> */
    private function requestId(): array
    {
        return ['type' => 'string', 'pattern' => ActionReceipts::REQUEST_ID_PATTERN, 'not' => ['enum' => ['.', '..']]];
    }

    /** @return array<string, mixed> */
    private function actionRequest(Action $action, bool $hasReadIdentifier): array
    {
        $properties = ['input' => $action->getApi()?->getInputSchema($action) ?? ['type' => 'object']];
        $required = ['input'];
        $approval = $action->getApproval();

        if ($hasReadIdentifier) {
            $properties['readIdentifier'] = ['type' => 'string'];

            if ($action->isReadIdentifierRequired() && $approval === null) {
                $required[] = 'readIdentifier';
            }
        }

        if ($action->isRetryable()) {
            $properties['requestId'] = $this->requestId();
            $required[] = 'requestId';
        }

        if ($approval !== null) {
            $properties['approvalId'] = ['type' => 'string', 'format' => 'uuid'];

            if (! $approval->hasDirectRunAuthorization()) {
                $required[] = 'approvalId';
            }
        }

        $meta = ['type' => 'object', 'required' => $required, 'additionalProperties' => false, 'properties' => $properties];

        if ($action->isReadIdentifierRequired() && $approval?->hasDirectRunAuthorization()) {
            $meta['anyOf'] = [['required' => ['approvalId']], ['required' => ['readIdentifier']]];
        }

        return [
            'type' => 'object', 'required' => ['meta'], 'additionalProperties' => false,
            'properties' => ['meta' => $meta],
        ];
    }

    /**
     * @param  array<array-key, mixed> | ArrayObject<string, mixed> | null  $result
     * @param  list<int>  $rejections
     * @return array<int | string, mixed>
     */
    private function actionResponses(array | ArrayObject | null $result, array $rejections, bool $accepts = false): array
    {
        $meta = ['outcome' => ['type' => 'string'], 'message' => ['type' => 'string']];

        if ($result !== null) {
            $meta['result'] = $result;
        }

        $schema = ['type' => 'object', 'required' => ['meta'], 'properties' => ['meta' => ['type' => 'object', 'required' => ['outcome'], 'properties' => $meta]]];
        $responses = [200 => ['description' => 'Read meta.outcome before meta.result.', 'content' => [JsonApi::MEDIA_TYPE => ['schema' => $schema]]]];

        if ($accepts) {
            $accepted = ['type' => 'object', 'required' => ['outcome', 'requestId'], 'properties' => [
                'outcome' => ['type' => 'string', 'const' => 'accepted'],
                'requestId' => $this->requestId(),
            ]];
            $responses[202] = ['description' => 'Check the request ID for the outcome of background work.', 'content' => [JsonApi::MEDIA_TYPE => ['schema' => [
                'type' => 'object', 'required' => ['meta'], 'properties' => ['meta' => $accepted],
            ]]]];
        }

        foreach ([400, 401, 403, 404, 406, ...$rejections, 415, 500, 'default'] as $status) {
            $responses[$status] = [
                'description' => Response::$statusTexts[$status] ?? 'Error',
                'content' => [JsonApi::MEDIA_TYPE => ['schema' => ['$ref' => '#/components/schemas/' . (in_array($status, [...$rejections, 500], true) ? 'RejectedAction' : 'Errors')]]],
            ];
        }

        return $responses;
    }

    /** @return array<string, mixed> */
    private function rejectedAction(): array
    {
        return [
            'type' => 'object', 'required' => ['errors'],
            'properties' => [
                'meta' => ['type' => 'object', 'required' => ['outcome'], 'properties' => ['outcome' => ['type' => 'string']]],
                'errors' => [
                    'type' => 'array', 'minItems' => 1,
                    'items' => [
                        'type' => 'object', 'required' => ['status'],
                        'properties' => [
                            'status' => ['type' => 'string'],
                            'code' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                            'source' => ['type' => 'object', 'properties' => ['pointer' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function errors(): array
    {
        return [
            'type' => 'object', 'required' => ['errors'],
            'properties' => ['errors' => [
                'type' => 'array', 'minItems' => 1,
                'items' => [
                    'type' => 'object', 'required' => ['status', 'title'],
                    'properties' => [
                        'status' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'detail' => ['type' => 'string'],
                        'source' => ['type' => 'object', 'properties' => ['parameter' => ['type' => 'string']]],
                    ],
                ],
            ]],
        ];
    }
}
