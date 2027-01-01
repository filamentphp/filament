<?php

namespace Filament\Actions\Imports;

use Filament\Actions\ParentRelationship;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\Localization;
use Filament\Models\TenantOwnership;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

abstract class Importer
{
    /** @var class-string<Model> | null */
    protected static ?string $model = null;

    /** @var array<string, ImportColumn> */
    protected array $cachedColumns;

    /** @var array<string, string> */
    protected array $originalData = [];

    /** @var array<string, string> */
    private array $mappedData = [];

    /** @var HasMany<Model, Model> | BelongsToMany<Model, Model> | null */
    private HasMany | BelongsToMany | null $parentRelationship = null;

    /** @var array<string, mixed> */
    protected array $data = [];

    protected ?Model $record = null;

    protected Context $context;

    private ?Resource $resource = null;

    /** @param array<string, mixed> $options */
    public function __construct(
        protected array $options = [],
    ) {}

    /** @return list<ImportColumn> */
    abstract public static function getColumns(): array;

    /** @return list<Component> */
    public static function getOptionsFormComponents(): array
    {
        return [];
    }

    public static function getCompletedNotificationTitle(): string
    {
        return Localization::get('filament-actions::import.notifications.completed.title');
    }

    public static function getCompletedNotificationBody(int $rows, int $failed, int $skipped): string
    {
        return implode(' ', array_filter([
            Localization::get('filament-actions::import.notifications.completed.body', ['count' => $rows]),
            $failed ? Localization::get('filament-actions::import.notifications.completed.failed', ['count' => $failed]) : null,
            $skipped ? Localization::get('filament-actions::import.notifications.completed.skipped', ['count' => $skipped]) : null,
        ]));
    }

    public static function modifyCompletedNotification(Notification $notification, int $rows, int $failed, int $skipped): Notification
    {
        return $notification;
    }

    /** @return class-string<Model> */
    public static function getModel(): string
    {
        $model = static::$model ?? app()->getNamespace() . 'Models\\' . Str::beforeLast(class_basename(static::class), 'Importer');

        if (! is_subclass_of($model, Model::class)) {
            throw new LogicException("Importer model [{$model}] must be an Eloquent model.");
        }

        return $model;
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    /** @return array<string, string> */
    public function getOriginalData(): array
    {
        return $this->originalData;
    }

    public function getRecord(): ?Model
    {
        return $this->record;
    }

    /** @return array<string, ImportColumn> */
    public function getCachedColumns(): array
    {
        if (isset($this->cachedColumns)) {
            return $this->cachedColumns;
        }

        $columns = [];

        foreach (static::getColumns() as $column) {
            $name = $column->getName();

            if (isset($columns[$name])) {
                throw new LogicException("Duplicate import column [{$name}].");
            }

            $columns[$name] = $column->importer($this);
        }

        return $this->cachedColumns = $columns;
    }

    /**
     * @internal
     *
     * @return array<string, ImportColumn>
     */
    public function resolveColumns(Context $context, ?Resource $resource): array
    {
        if ($resource !== null && $resource->getModel() !== static::getModel()) {
            throw new LogicException('An importer must use its resource model.');
        }

        $this->context = $context->withSubjectScope(new SubjectScope(static::getModel(), instance: null));
        $this->resource = $resource;

        return $this->getCachedColumns();
    }

    /**
     * @internal
     *
     * @param  array<string, string>  $data
     * @param  array<string, string> | null  $originalData
     */
    public function importRow(Context $context, ?Resource $resource, array $data, ?array $originalData = null): bool
    {
        $this->record = null;
        $this->originalData = $originalData ?? $data;
        $this->mappedData = $data;
        $this->data = $data;
        $context = $context->at(new FormState($data));
        $columns = $this->resolveColumns($context, $resource);

        if (array_diff_key($data, $columns) !== []) {
            throw new LogicException('Unknown import column.');
        }

        foreach ($columns as $column) {
            $column->clearResolvedRelatedRecords();
        }

        ($resource?->getViewAnyAuthorizationResponse() ?? ModelAuthorization::inspect('viewAny', static::getModel(), callback: null))->authorize();
        $this->castData();
        $context->state->replaceWith(new FormState($this->data));
        $record = $this->resolveRecord();

        if ($record === null) {
            return false;
        }

        if ($record::class !== static::getModel()) {
            throw new LogicException('The resolved record must match the importer model.');
        }

        $exists = $record->exists;

        if ($exists) {
            // Only trust the identity returned by the resolver, not its scope, projection or dirty attributes.
            $key = $record->getKey();

            if (! is_int($key) && ! is_string($key)) {
                throw new LogicException('Expected a scalar record key.');
            }

            if ($resource !== null) {
                $record = $resource->resolveActionRecord($key, $resource->scopedQuery(), lock: true);
            } else {
                $query = $context->newQuery(static::getModel());
                $query->lockForUpdate();
                $record = $query->whereKey($key)->firstOrFail();
            }
        }

        $this->record = $record;
        $this->context = $context->withSubjectScope(new SubjectScope(static::getModel(), $record));

        $persistence = ImportPersistence::make()->withModel(static::getModel())
            ->authorizeUsing(static function () use ($resource, $record, $exists): Response {
                if (! $exists) {
                    return $resource?->getCreateAuthorizationResponse() ?? ModelAuthorization::inspect('create', static::getModel(), callback: null);
                }

                ($resource?->getViewAuthorizationResponse($record) ?? ModelAuthorization::inspect('view', $record, callback: null))->authorize();

                return $resource?->getEditAuthorizationResponse($record) ?? ModelAuthorization::inspect('update', $record, callback: null);
            })
            ->saveUsing(function () use ($record, $exists): Model {
                $this->processRecord($record, $exists);

                return $record;
            });

        $this->record = $persistence->writeRow($context, $record);
        $this->callHook('afterSave');
        $this->callHook($exists ? 'afterUpdate' : 'afterCreate');

        return true;
    }

    private function processRecord(Model $record, bool $exists): void
    {
        $stored = $exists ? clone $record : null;
        $mapped = array_intersect_key($this->getCachedColumns(), $this->mappedData);
        $registered = [];

        foreach ($this->resource?->getAttributes() ?? [] as $definition) {
            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                if (($case = $attribute->getAttributeCase()) !== null) {
                    $registered[strtolower($attribute->getName())][] = $case;
                }
            }
        }

        foreach ($mapped as $name => $column) {
            $cases = $registered[strtolower($name)] ?? [];

            if (($case = $column->getAttributeCase()) !== null && ! in_array($case, $cases, true)) {
                $cases[] = $case;
            }

            foreach ($cases as $case) {
                $case->getAttribute()->getUpdateAuthorizationResponse($stored)->authorize();
            }
            unset($registered[strtolower($name)]);
        }

        if (! $exists) {
            $this->checkColumnMappingRequirementsForNewRecords();
        }

        $this->callHook('beforeValidate');
        $this->validateData();
        $this->callHook('afterValidate');

        $this->callHook('beforeFill');
        $this->fillRecord();
        $this->callHook('afterFill');

        $this->callHook('beforeSave');
        $this->callHook($exists ? 'beforeUpdate' : 'beforeCreate');

        // A relationship or a custom fill may also set another protected attribute.
        foreach (array_keys($record->getDirty()) as $name) {
            foreach ($registered[strtolower($name)] ?? [] as $case) {
                $case->getAttribute()->getUpdateAuthorizationResponse($stored)->authorize();
            }
        }

        if ($this->record !== $record || $record->exists !== $exists || ($exists && $record->isDirty($record->getKeyName()))) {
            throw new LogicException('An import cannot change the identity of the resolved record.');
        }

        $request = $this->context->request;
        $tenant = $request->attributes->get('filament.tenant');
        $additionalOwnership = null;

        if ($tenant instanceof Model) {
            $panel = Panel::fromRequest($request);
            $panel->getTenantOwnershipForModel($record::class, $request)?->associate($record);

            if ($this->resource?->isScopedToTenant() && $this->resource->getTenantOwnershipRelationshipName() !== $panel->getTenantOwnershipRelationshipName($record::class)) {
                $additionalOwnership = new TenantOwnership($tenant, $this->resource->getTenantOwnershipRelationshipName());
                $additionalOwnership->associate($record);
            }
        }

        $parentRecord = $this->resource?->getParentRecord();
        $parentRelationship = $parentRecord === null ? null : $this->resource->resolveParentRegistration()?->getRelationship($parentRecord);
        // A new row joins the verified parent through its relationship, whatever parent its columns name.
        $this->parentRelationship = $exists ? null : $parentRelationship;

        $this->saveRecord();
        $additionalOwnership?->check($record);

        // A row that moved out of the parent, or was saved elsewhere by a custom `saveRecord()`, is refused.
        if ($parentRelationship !== null) {
            ParentRelationship::requireMember($this->context, $parentRelationship, $record, lock: false);
        }
    }

    /** @return Builder<Model> */
    protected function getQuery(): Builder
    {
        return $this->resource?->scopedQuery() ?? $this->context->newQuery(static::getModel());
    }

    public function resolveRecord(): ?Model
    {
        return app(static::getModel());
    }

    public function castData(): void
    {
        foreach (array_intersect_key($this->getCachedColumns(), $this->mappedData) as $name => $column) {
            $this->data[$name] = $column->castState($this->context, $this->mappedData[$name]);
        }
    }

    public function checkColumnMappingRequirementsForNewRecords(): void
    {
        foreach (array_diff_key($this->getCachedColumns(), $this->mappedData) as $name => $column) {
            if ($column->isMappingRequiredForNewRecordsOnly($this->context)) {
                throw ValidationException::withMessages([$name => Localization::get('filament-actions::import.failure_csv.column_mapping_required_for_new_record', ['attribute' => $column->getLabel($this->context)])]);
            }
        }
    }

    public function validateData(): void
    {
        Validator::validate($this->data, $this->getValidationRules(), $this->getValidationMessages(), $this->getValidationAttributes());
    }

    /** @return array<string, array<mixed>> */
    public function getValidationRules(): array
    {
        $rules = [];

        foreach (array_intersect_key($this->getCachedColumns(), $this->mappedData) as $name => $column) {
            // The caller already keyed this row by column name, including literal dots in JSON paths.
            $name = str_replace('.', '\\.', $name);
            $rules[$name] = $column->getDataValidationRules($this->context);

            if ($column->isMultiple($this->context) && ($nested = $column->getNestedRecursiveDataValidationRules($this->context)) !== []) {
                $rules["{$name}.*"] = $nested;
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function getValidationMessages(): array
    {
        return [];
    }

    /** @return array<string, string> */
    public function getValidationAttributes(): array
    {
        return array_map(fn (ImportColumn $column): string => $column->getValidationAttribute($this->context), array_intersect_key($this->getCachedColumns(), $this->mappedData));
    }

    /** @return array<string, ImportColumn> */
    private function writableColumns(): array
    {
        $columns = array_intersect_key($this->getCachedColumns(), $this->mappedData, $this->data);

        return array_filter($columns, fn (ImportColumn $column): bool => filled($this->data[$column->getName()]) || ! $column->isBlankStateIgnored($this->context));
    }

    public function fillRecord(): void
    {
        foreach ($this->writableColumns() as $name => $column) {
            $column->fillRecord($this->context, $this->data[$name]);
        }
    }

    public function saveRecord(): void
    {
        // A new row on a nested page is saved through the parent relationship, which links it to the parent.
        if (($this->record === null) || ! ($this->parentRelationship?->save($this->record) ?? $this->record->save())) {
            throw new SaveRejectedException('The model rejected the import.');
        }

        foreach ($this->writableColumns() as $name => $column) {
            $column->saveRelationships($this->context, $this->data[$name]);
        }
    }

    protected function callHook(string $hook): void
    {
        $methods = [$hook];

        foreach (class_uses_recursive($this) as $trait) {
            $methods[] = $hook . class_basename($trait);
        }

        foreach (array_unique($methods) as $method) {
            if (method_exists($this, $method)) {
                $this->{$method}();
                $this->context->state->replaceWith(new FormState($this->data));
            }
        }
    }
}
