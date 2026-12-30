<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Http\JsonApi;
use Filament\Localization;
use Filament\Models\TenantOwnership;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

trait HasApi
{
    private ?Api $api = null;

    private bool $usesTableDefaults = true;

    /** @param bool | Api | (Closure(Api): (Api | null | void)) $api */
    public function api(bool | Api | Closure $api = true): static
    {
        if ($api instanceof Api) {
            $this->api = clone $api;

            return $this;
        }

        $current = $this->resolveApi()->enabled($api !== false);

        if ($api instanceof Closure) {
            $result = $api($current);

            if (($result !== null) && (! $result instanceof Api)) {
                throw new LogicException('An API callback must return an API or nothing.');
            }

            $current = $result ?? $current;
        }

        $this->api = clone $current;

        return $this;
    }

    public function getApi(): Api
    {
        if ($this->api !== null) {
            return clone $this->api;
        }

        return $this->configureApi(Api::make()->enabled(false));
    }

    public function configureApi(Api $api): Api
    {
        return $api;
    }

    /** @internal */
    final public function resolveApi(): Api
    {
        return clone ($this->api ?? $this->getApi());
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @internal
     */
    public function withoutTableDefaults(Closure $callback): mixed
    {
        $previous = $this->usesTableDefaults;
        $this->usesTableDefaults = false;

        try {
            return $callback();
        } finally {
            $this->usesTableDefaults = $previous;
        }
    }

    /**
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function apiRecordAttributes(?Model $model, Api $api): array
    {
        return $this->viewableAttributes($this->withoutTableDefaults(fn (): array => $model === null
            ? $this->declaredAttributes($api->getRecordOnly(), forRecord: true)
            : $this->getReadableAttributes($model, $api->getRecordOnly())));
    }

    /** @internal */
    public function findForApi(Api $api, int | string $key): ?Record
    {
        if ($this->getSource() !== null) {
            $record = $this->findSourceRecord($key);

            return $record === null ? null : $this->projectSourceRecord($record, $api);
        }

        $only = array_keys($this->apiRecordAttributes(app($this->getModel()), $api));

        return $this->withoutTableDefaults(fn (): ?Record => $this->find($key, $only));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @internal
     */
    public function validateApiAttributes(Api $api, Context $context, Model | Record | null $record, array $input): array
    {
        $model = $record instanceof Model ? $record : ($this->getSource() === null ? app($this->getModel()) : null);
        $errors = [];
        $writable = array_map(
            static fn (Attribute $attribute): ?HasAttribute => $attribute->getAttributeCase(),
            $this->writableApiAttributes($context, $record, $record === null ? $api->getCreateOnly() : $api->getUpdateOnly(), $input, $errors),
        );

        if (($unexpected = array_diff_key($input, $writable)) !== []) {
            throw ValidationException::withMessages($errors + array_fill_keys(array_keys($unexpected), Localization::get('filament-actions::action.validation.unexpected_input')));
        }

        $rules = [];

        foreach ($writable as $name => $case) {
            $rules[$name] = $case === null ? ['nullable'] : Hidden::fromAttribute($case)->getRules($context);
            $attribute = $case?->getAttribute();
            $type = $model === null ? null : $attribute?->getType($model);
            $rule = match ($type) {
                'int' => 'integer:strict',
                'bool' => 'boolean:strict',
                'float' => 'numeric:strict',
                'string' => 'string',
                'array', 'object', Collection::class => 'array',
                default => null,
            };

            if ($rule !== null) {
                $rules[$name][] = $rule;
            } elseif (is_array($input[$name] ?? null) && ! $model?->hasCast($name, ['array', 'json', 'object', 'collection'])) {
                $rules[$name][] = 'string';
            }

            // Laravel skips non-implicit rules on blank strings. JSON keeps them distinct from `null`.
            $blank = is_string($input[$name] ?? null) && blank($input[$name]);

            if ($blank && $rule !== null && $rule !== 'string') {
                $rules[$name][] = 'filled';
            }

            if (isset($input[$name]) && $case !== null && $attribute?->getOptions($model) !== null) {
                $select = Select::fromAttribute($case);
                $options = $select->getEnabledLabels(Select::flattenOptions($select->getOptions($context)));
                $rules[$name][] = $blank && ! array_key_exists($input[$name], $options) ? 'filled' : Rule::in(array_keys($options));
            }
        }

        $validated = Validator::make($input, $rules)->validate();

        return array_intersect_key($input, $validated);
    }

    /**
     * The attributes the caller may write without a record, as an agent tool describes them.
     *
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function apiWritableAttributes(Api $api, Context $context, bool $creating): array
    {
        $errors = [];

        return $this->writableApiAttributes($context, null, $creating ? $api->getCreateOnly() : $api->getUpdateOnly(), null, $errors);
    }

    /**
     * @param  list<string> | null  $only
     * @param  array<string, mixed> | null  $input
     * @param  array<string, string>  $errors
     * @return array<string, Attribute>
     */
    private function writableApiAttributes(Context $context, Model | Record | null $record, ?array $only, ?array $input, array &$errors): array
    {
        $subject = $record instanceof Record ? $record->attributes : $record;
        $model = $record instanceof Model ? $record : ($this->getSource() === null ? app($this->getModel()) : null);
        $ownership = $resourceOwnership = null;

        if ($model !== null) {
            $panel = Panel::fromRequest($context->request);
            $ownership = $panel->getTenantOwnershipForModel($model::class, $context->request);
            $resourceOwnership = $panel->hasTenancy() && $this->isScopedToTenant() && $this->getTenantOwnershipRelationshipName() !== $panel->getTenantOwnershipRelationshipName($model::class)
                ? app(TenantOwnership::class, ['tenant' => $context->request->attributes->get('filament.tenant'), 'name' => $this->getTenantOwnershipRelationshipName()])
                : null;
        }

        $writable = [];

        foreach ($this->withoutTableDefaults(fn (): array => $this->declaredAttributes(forWrite: true)) as $name => $attribute) {
            if (
                ($record !== null && ! array_key_exists($name, $input ?? [])) ||
                ($only !== null && ! in_array($name, $only, true)) ||
                ! JsonApi::isAttribute($name) || ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $name) ||
                ($model !== null && (strcasecmp($name, $model->getKeyName()) === 0 || $ownership?->ownsColumn($model, $name) || $resourceOwnership?->ownsColumn($model, $name)))
            ) {
                continue;
            }

            $access = $attribute->getAttributeCase()?->getAttribute()->getUpdateAuthorizationResponse($subject);

            if (! $access?->denied()) {
                $writable[$name] = $attribute;
            } elseif (array_key_exists($name, $input ?? [])) {
                $errors[$name] = $access->message() ?? Localization::get('filament-forms::validation.form.unauthorized');
            }
        }

        return $writable;
    }

    /** @internal */
    public function apiListSelection(?Model $model, Api $api, ?string $name): ListSelection
    {
        return $this->withoutTableDefaults(function () use ($model, $api, $name): ListSelection {
            $list = $api->applyToList($this->resolveList($name), $name);
            $declared = [];
            $attributes = $model === null
                ? $this->declaredAttributes($list->getSourceOnly(), $declared)
                : $this->getReadableAttributes($model, $list->getSourceOnly(), $declared);

            $selection = $list->select(
                $attributes,
                [],
                null,
                'asc',
                1,
                null,
                $api->getOnly(),
                describe: true,
                model: $model,
                fromApi: true,
                declared: $declared,
                groupAttributes: $model === null ? null : fn (array $requested): array => $this->groupingAttributes($model, $this, $requested),
            );

            // A data source has no summaries.
            if ($model === null) {
                return $selection;
            }

            // @phpstan-ignore filament.directQuery (The query only describes which summaries the list offers and never runs.)
            $offered = $this->listSummaries($model->newQuery(), $selection, $list->getSummarizers(), null, $this);
            $selection->summarizers = array_map(static fn (array $summary): Summarizer => $summary[1], $offered->getSummarizers());
            $ids = array_keys($selection->summarizers);
            // As when reading, a per-record view rule on a group's attribute can't apply to the group's key.
            $groups = ($selection->paginationMode !== PaginationMode::Cursor) && array_any($selection->groups, static fn (Group $group): bool => $group->canSummarize()
                && ! (($attributes[$group->getColumn()] ?? null)?->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() ?? false));
            $selection->summaryScopes = array_filter(['all' => $list->hasAllTableSummary() ? $ids : [], 'page' => $list->hasPageSummary() ? $ids : [], 'groups' => $groups ? $ids : []]);

            return $selection;
        });
    }
}
