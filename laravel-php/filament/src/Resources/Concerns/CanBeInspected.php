<?php

namespace Filament\Resources\Concerns;

use ArrayObject;
use Closure;
use Filament\History;
use Filament\Http\JsonApi;
use Filament\Inspection;
use Filament\Panel;
use Filament\Realtime;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;
use ReflectionProperty;

trait CanBeInspected
{
    private bool $isInspecting = false;

    /**
     * Describes a policy ability together with its `authorize*Using()` callback, resolved for the caller
     * when it doesn't need a record.
     *
     * @param  'viewAny' | 'create' | 'view' | 'update' | 'delete' | 'restore' | 'forceDelete' | 'replicate'  $ability
     * @return array<string, mixed>
     *
     * @internal
     */
    public function inspectAuthorization(Inspection $inspection, string $ability): array
    {
        $callback = match ($ability) {
            'viewAny' => $this->authorizeResourceUsing,
            'create' => $this->authorizeCreateUsing,
            'view' => $this->authorizeRecordUsing,
            'update' => $this->authorizeEditUsing,
            'delete' => $this->authorizeDeleteUsing,
            'restore' => $this->authorizeRestoreUsing,
            'forceDelete' => $this->authorizeForceDeleteUsing,
            'replicate' => $this->authorizeReplicateUsing,
        };
        $policy = Gate::getPolicyFor($this->source === null ? $this->getModel() : Record::class);
        $sources = array_filter([
            (is_object($policy) && method_exists($policy, $ability)) ? $policy::class . "::{$ability}()" : null,
            $callback === null ? null : 'authorize' . (['viewAny' => 'Resource', 'view' => 'Record', 'update' => 'Edit'][$ability] ?? ucfirst($ability)) . 'Using() callback',
        ]);

        $gate = app(GateContract::class);

        // `Gate::before()` callbacks can deny abilities that have no policy method.
        if (($sources === []) && ($gate instanceof AccessGate) && (new ReflectionProperty($gate, 'beforeCallbacks')->getValue($gate) !== [])) {
            $sources[] = 'Gate::before() callbacks';
        }

        if ($sources === []) {
            return Inspection::none();
        }

        return $inspection->dynamic(implode(' and ', $sources), match ($ability) {
            'viewAny' => fn (): bool => $this->canViewAny(),
            'create' => fn (): bool => $this->canCreate(),
            default => null,
        });
    }

    /**
     * @param  array<string, string>  $routes
     * @param  array<string, array<string, mixed> | null>  $ui
     * @param  array<string, mixed> | null  $unplaced
     * @param  array<string, list<string>>  $agentTools
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getInspectionFacts(Inspection $inspection, Panel $panel, ?Api $api, array $routes, array $ui, ?array $unplaced, ?string $embedded, ?string $data, array $agentTools = []): array
    {
        $facts = [
            ...($this->source === null ? ['model' => $this->getModel()] : ['source' => $this->source->getName()]),
            'access' => [
                'viewAny' => $this->inspectAuthorization($inspection, 'viewAny'),
                'view' => $this->inspectAuthorization($inspection, 'view'),
                'query' => $this->source === null ? $this->inspectQuery() : $inspection->dynamic('records() callback'),
            ],
        ];

        if ($panel->hasTenancy()) {
            $facts['access']['tenant'] = $this->isScopedToTenant() ? Inspection::fixed('scoped') : Inspection::none();
        }

        $facts['reads'] = [];
        $model = $this->source === null ? app($this->getModel()) : null;
        $table = $this->getTableDefinition();
        // A resource table with a default list is served to the panel without a page.
        $embeddable = (($embedded !== null) && ($table->getColumns() !== null)) ? $table->inspectEmbeddable($inspection) : null;
        // The panel registers the data route only for an enabled data source.
        $source = ($data === null) ? null : $this->resolveDataSource();

        foreach ($this->getInspectedReads() as $read => $list) {
            $reads = [];
            $hasSourceModifier = ($read !== 'record') && $this->source?->hasListModifier(null);

            $reads['ui'] = $ui[$read] ?? $unplaced;

            if (($read === 'list') && ($embeddable !== null)) {
                $reads['ui'] = [...($reads['ui'] ?? []), 'embedded' => ['route' => $embedded, 'when' => $embeddable]];
            }

            $reads['api'] = null;

            if (isset($routes[$read]) && ($api !== null)) {
                $reads['api'] = [
                    'route' => $routes[$read],
                    'attributes' => $this->attributes instanceof Closure
                        ? Inspection::unknown('attributes() lists the attributes in a callback.')
                        : new ArrayObject($this->withoutTableDefaults(fn (): array => $this->inspectAttributes($inspection, $this->inspectedAttributeNames($model, $api, $read, $list)))),
                    ...($hasSourceModifier ? ['modifyList' => $inspection->dynamic('data source list callback')] : []),
                    ...((($read !== 'record') && $api->hasListModifier($list)) ? ['modifyList' => $inspection->dynamic('API list callback')] : []),
                ];
            }

            $operation = $read === 'record' ? 'read' : 'list';
            $toolApi = isset($agentTools[$operation]) && $this->hasDeclaredAttributes() ? $this->resolveApi() : null;

            if (($toolApi !== null) && (($list === null) || in_array($list, $toolApi->getLists(), true))) {
                $reads['agent'] = [
                    'tool' => $this->getSlug() . '_' . $operation . ($list === null ? '' : "_{$list}"),
                    'agents' => $agentTools[$operation],
                    'attributes' => $this->attributes instanceof Closure
                        ? Inspection::unknown('attributes() lists the attributes in a callback.')
                        : new ArrayObject($this->withoutTableDefaults(fn (): array => $this->inspectAttributes($inspection, $this->inspectedAttributeNames($model, $toolApi, $read, $list)))),
                ];
            }

            $reads['data'] = (($source !== null) && $this->publishesData($source, $read, $list)) ? [
                'route' => $data,
                'attributes' => match (true) {
                    $this->attributes instanceof Closure => Inspection::unknown('attributes() lists the attributes in a callback.'),
                    // Related values need the relationships, which inspection doesn't run.
                    ($this->relationships instanceof Closure) && array_any(($read === 'record' ? $source->getRecordOnly() : $source->getOnly()) ?? [], static fn (string $path): bool => str_contains($path, '.')) => Inspection::unknown('relationships() lists the relationships in a callback.'),
                    default => new ArrayObject($this->inspectDataAttributes($inspection, $model, $source, $read, $list)),
                },
                ...((($read !== 'record') && ($hasSourceModifier || $source->hasListModifier($list))) ? ['modifyList' => $inspection->dynamic('data source list callback')] : []),
            ] : null;

            // Named lists nest under `lists`.
            $reads = array_filter($reads, static fn (?array $value): bool => $value !== null);
            // An empty group is a JSON object, as in the other implementations.
            Arr::set($facts['reads'], $read, ($reads === []) ? new ArrayObject : $reads);
        }

        $facts['readIdentifier'] = match (true) {
            $this->readIdentifierUsing !== null => $inspection->dynamic('readIdentifierUsing() callback'),
            $this->generationUsing !== null => $inspection->dynamic('generationUsing() callback'),
            default => Inspection::none(),
        };
        $facts['liveUpdates'] = $model && app(Realtime::class)->isObserving($model::class) ? Inspection::fixed(true) : Inspection::none();
        $tracking = $model === null ? null : app(History::class)->getTracking($model::class);
        $facts['history'] = $tracking === null ? Inspection::none() : [
            'fields' => $tracking->getFields(),
            'withoutValues' => $tracking->getFieldsWithoutValues(),
            'when' => $tracking->hasCondition() ? $inspection->dynamic('when() callback') : Inspection::none(),
        ];

        return $facts;
    }

    /**
     * @return array<string, string | null>
     */
    private function getInspectedReads(): array
    {
        $reads = $this->source?->hasRecord() === false ? [] : ['record' => null];

        if ($this->getList() !== null) {
            $reads['list'] = null;
        }

        foreach (array_keys($this->getLists()) as $name) {
            $reads["lists.{$name}"] = (string) $name;
        }

        return $reads;
    }

    private function publishesData(DataSource $source, string $read, ?string $list): bool
    {
        return match (true) {
            $read === 'record' => $source->hasRecord(),
            $list === null => $source->hasDefaultList(),
            default => in_array($list, $source->getLists(), true),
        };
    }

    /**
     * Lists the values a data source read may return, with their `readable()` facts, without running list or attribute callbacks.
     *
     * @return array<string, array<string, mixed>>
     */
    private function inspectDataAttributes(Inspection $inspection, ?Model $model, DataSource $source, string $read, ?string $list): array
    {
        $only = ($read === 'record') ? $source->getRecordOnly() : $source->getOnly();
        $this->isInspecting = true;
        $previous = $this->readingTable;
        $this->readingTable = $this->getTableDefinition();

        try {
            $names = array_keys($model === null ? $this->declaredAttributes($only, forRecord: $read === 'record') : $this->dataSourceAttributes($model, $only));

            // A data source ignores the selection a list infers from the table.
            if (($read !== 'record') && ($definition = $this->resolveList($list))->hasExplicitOnly()) {
                $names = array_intersect($names, $definition->getOnly() ?? $names);
            }
        } finally {
            $this->isInspecting = false;
            $this->readingTable = $previous;
        }

        if ($only !== null) {
            $names = array_intersect($names, $only);
        }

        $declared = $this->inspectAttributes($inspection, array_values($names));
        $facts = [];

        // A relationship added by `only()` has no `readable()` setting.
        foreach ($names as $name) {
            $facts[$name] = $declared[$name] ?? ['readable' => Inspection::none()];
        }

        return $facts;
    }

    /** @return array<string, mixed> */
    private function inspectQuery(): array
    {
        if (new ReflectionMethod($this, 'getEloquentQuery')->getDeclaringClass()->getName() !== Resource::class) {
            return Inspection::unknown('[' . static::class . '::getEloquentQuery()] restricts records in code.');
        }

        return $this->queryModifiers === [] ? Inspection::none() : ['state' => 'dynamic', 'source' => 'modifyQueryUsing() callback'];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, array<string, mixed>>
     */
    private function inspectAttributes(Inspection $inspection, array $names): array
    {
        $facts = [];

        foreach ($this->getAttributes() as $definition) {
            $group = $definition instanceof AttributeGroup ? $definition->getReadableInspection($inspection) : Inspection::none();

            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                /** @var Attribute $attribute */
                if (! in_array($attribute->getName(), $names, true)) {
                    continue;
                }

                $facts[$attribute->getName()] = ['readable' => $this->combineReadable($inspection, $group, $attribute->getReadableInspection($inspection))];
            }
        }

        return $facts;
    }

    /**
     * Combines a group's and an attribute's `readable()` facts. Both must allow the read.
     *
     * @param  array<string, mixed> | null  $group
     * @param  array<string, mixed> | null  $attribute
     * @return array<string, mixed> | null
     */
    private function combineReadable(Inspection $inspection, ?array $group, ?array $attribute): ?array
    {
        if (($group === null) || ($attribute === null) || (($group['state'] ?? null) === 'none')) {
            return ($group === null) ? null : $attribute;
        }

        if (($attribute['state'] ?? null) === 'none') {
            return $group;
        }

        $fact = ['state' => 'dynamic', 'source' => implode(' and ', array_filter([$group['source'] ?? null, $attribute['source'] ?? null], is_string(...)))];

        if (array_key_exists('resolved', $group) && array_key_exists('resolved', $attribute)) {
            $fact['resolved'] = ($group['resolved'] === true) && ($attribute['resolved'] === true);
        }

        return $fact;
    }

    /**
     * Lists the attributes an API read returns, without running list or sort callbacks.
     *
     * @return list<string>
     */
    private function inspectedAttributeNames(?Model $model, Api $api, string $read, ?string $list): array
    {
        $this->isInspecting = true;

        try {
            // Attribute access decisions run the caller's callbacks, so inspection lists attributes before them.
            $only = $read === 'record' ? $api->getRecordOnly() : $this->resolveList($list)->getSourceOnly();
            $names = array_keys($model === null ? $this->declaredAttributes($only, forRecord: $read === 'record') : $this->getReadableAttributes($model, $only));

            if (($read !== 'record') && ($api->getOnly() !== null)) {
                $names = array_intersect($names, $api->getOnly());
            }

            return array_values(array_filter($names, JsonApi::isAttribute(...)));
        } finally {
            $this->isInspecting = false;
        }
    }

    /** Reads a `readable()` setting, keeping callbacks without running them while inspecting. */
    private function allowsRead(Attribute | AttributeGroup $definition): bool
    {
        return $this->isInspecting ? ! $definition->isNeverReadable() : $definition->isReadable();
    }
}
