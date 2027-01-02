<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Forms\FormState;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Models\TenantOwnership;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use LogicException;

/** @internal */
abstract class RelationshipAction extends RecordAction
{
    protected const bool LINKING = false;

    protected const bool MANY_TO_MANY = false;

    protected bool $requiresRecordLock = true;

    protected bool $refreshesRecord = true;

    protected bool $hasCustomSchema = false;

    protected ?string $relationshipName = null;

    protected string | Closure | null $recordTitleAttribute = null;

    protected string | Closure | null $recordTitle = null;

    protected ?Closure $authorizeOptionUsing = null;

    protected bool | Closure $allowsDuplicates = false;

    protected bool | Closure $isMultiple = false;

    protected bool | Closure $isRecordSelectPreloaded = false;

    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    /** @var list<string> | Closure | null */
    protected array | Closure | null $recordSelectSearchColumns = null;

    protected ?Closure $modifyRecordSelectOptionsQueryUsing = null;

    /** @var Closure(RecordSelect): (RecordSelect | null | void) | null */
    protected ?Closure $modifyRecordSelectUsing = null;

    /** @return 'attach' | 'detach' | 'associate' | 'dissociate' */
    abstract public static function getDefaultName(): string;

    public static function make(?string $key = null): static
    {
        $verb = static::getDefaultName();
        $past = static::MANY_TO_MANY ? "{$verb}ed" : "{$verb}d";
        $action = parent::make($key ?? $verb)
            ->label(static fn (): string => Localization::get("filament-actions::{$verb}.single.label"))
            ->color(static::LINKING ? 'gray' : 'danger')
            ->successNotificationTitle(static fn (): string => Localization::get("filament-actions::{$verb}.single.notifications.{$past}.title"))
            ->action(ChangeRelationship::class);

        return static::LINKING ? $action : $action->icon(Heroicon::XMark);
    }

    public function relationship(string $name, string | Closure | null $titleAttribute = null): static
    {
        $this->relationshipName = $name;

        return $this->recordTitleAttribute($titleAttribute);
    }

    public function recordTitleAttribute(string | Closure | null $attribute): static
    {
        $this->recordTitleAttribute = $attribute;

        return $this->refreshRecordSelect();
    }

    public function recordTitle(string | Closure | null $title): static
    {
        $this->recordTitle = $title;

        return $this->refreshRecordSelect();
    }

    public function authorizeOptionUsing(?Closure $callback): static
    {
        $this->authorizeOptionUsing = $callback;

        return $this->refreshRecordSelect();
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        $policy = $this->resource?->inspectAuthorization($inspection, 'update');

        if (! $this->getRecordSelect()->hasAuthorizeOptionUsingCallback()) {
            return $policy;
        }

        $source = $policy['source'] ?? null;

        return $inspection->dynamic((is_string($source) ? "{$source} and " : '') . 'authorizeOptionUsing() callback');
    }

    // Changing a relationship edits the parent record.
    protected function recordAccess(Model | Record | null $record): Response
    {
        $access = parent::recordAccess($record);

        return $access->denied() ? $access : $this->records()->authorization('update', $record);
    }

    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        $this->actionSchema ??= Schema::from([$this->getRecordSelect()]);

        return parent::bindRegistration($ensureRegistered, $resource);
    }

    public function schema(array | Schema | Closure | null $components): static
    {
        $this->hasCustomSchema = $components !== null;

        return parent::schema($components)->refreshRecordSelect();
    }

    // A page can configure its own copy of a registered action.
    protected function refreshRecordSelect(): static
    {
        if ($this->resource !== null && ! $this->hasCustomSchema) {
            $this->actionSchema = Schema::from([$this->getRecordSelect()]);
        }

        return $this;
    }

    public function getRecordSelect(): Select
    {
        $name = $this->relationshipName ?? throw new LogicException('A relationship action requires relationship().');
        $columns = $this->recordSelectSearchColumns;
        $verb = static::getDefaultName();
        $select = RecordSelect::make('recordId')
            ->label(static fn (): string => Localization::get("filament-actions::{$verb}.single.modal.fields.record_id.label"))
            ->hiddenLabel()->required()
            ->multiple($this->isMultiple)
            ->searchable(is_array($columns) ? $columns : true)
            ->forceSearchCaseInsensitive($this->isSearchForcedCaseInsensitive)
            ->preload($this->isRecordSelectPreloaded);

        if ($this->recordTitle !== null) {
            $title = $this->recordTitle;
            $select->getOptionLabelFromRecordUsing($title instanceof Closure ? $title : static fn (): string => $title);
        }

        if (! static::LINKING) {
            $select->validationMessages(static fn (): array => ['in' => Localization::get("filament-actions::{$verb}.single.notifications.not_related.title")]);
        }

        if ($this->modifyRecordSelectUsing !== null) {
            $configured = ($this->modifyRecordSelectUsing)($select);

            if ($configured !== null && ! $configured instanceof RecordSelect) {
                throw new LogicException('Configure the supplied record select or return a copy of it.');
            }

            if ($configured instanceof RecordSelect) {
                $select = $configured;
            }
        }

        $select->linking = static::LINKING;
        $select->manyToMany = static::MANY_TO_MANY;
        $select->allowsDuplicates = $this->allowsDuplicates;
        $select->searchColumnsUsing = $columns instanceof Closure ? $columns : null;

        // A restriction set through `recordSelect()` applies unless the action sets its own.
        if ($this->authorizeOptionUsing !== null) {
            $select->authorizeOptionUsing($this->authorizeOptionUsing);
        }

        return $select->relationship($name, $this->recordTitleAttribute, $this->modifyRecordSelectOptionsQueryUsing);
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = isset($this->surfaces['modal']) ? parent::configuredModal() : Modal::make()->width(Width::Large);

        if ($forConfiguration) {
            return $modal;
        }

        if (static::LINKING && $this->color === 'gray') {
            $modal = $modal->withDefaultSubmitActionColor('primary');
        }

        $verb = static::getDefaultName();
        $model = Str::headline(Str::singular($this->relationshipName ?? ''));

        return $modal->withDefaultHeading(Localization::get("filament-actions::{$verb}.single.modal.heading", ['label' => $model]))
            ->withDefaultSubmitActionLabel(Localization::get("filament-actions::{$verb}.single.modal.actions.{$verb}.label"));
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): bool
    {
        $data = is_array($parameters['data']) ? $parameters['data'] : [];
        $context = $context->at(new FormState($data));
        $select = $this->getRecordSelect();

        if (! $select instanceof RecordSelect) {
            throw new LogicException('A relationship action must use its supplied record select.');
        }

        $parameters['relationship'] = $select->relation($context);
        $parameters['ownerRecord'] = $parameters['relationship']->getParent();
        $this->evaluate($this->before, $context, $parameters);
        $choices = $select->selectedRecords($context, $data['recordId'] ?? null);
        $pivotData = $this instanceof AttachAction && $parameters['relationship'] instanceof BelongsToMany
            ? $this->validatedPivotData($context, $parameters['relationship'], $data, $context->actionForm['inputPaths'] ?? [])
            : [];
        $started = true;
        $failure = 'filament-actions::' . static::getDefaultName() . '.single.notifications.failed.title';

        try {
            foreach ($choices as [$key, $record]) {
                $success = $this->using === null
                    ? app(ChangeRelationship::class)($parameters['relationship'], $record, $key, static::LINKING, $pivotData)
                    : $this->evaluate($this->using, $context, [...$parameters, 'record' => $record]);

                if ($success === false) {
                    throw new ActionFailed(Localization::get($failure));
                }
            }
        } catch (QueryException $exception) {
            $this->failWrite(Localization::get($failure), $exception);
        }

        $this->evaluate($this->after, $context, [...$parameters, 'result' => true]);

        // The link itself may establish tenant ownership on either side.
        $tenant = $context->request->attributes->get('filament.tenant');

        if ($tenant instanceof Model) {
            if ($this->resource?->isScopedToTenant()) {
                new TenantOwnership($tenant, $this->resource->getTenantOwnershipRelationshipName())->check($parameters['ownerRecord']);
            } else {
                Panel::fromRequest($context->request)->getTenantOwnershipForModel($parameters['ownerRecord']::class, $context->request)?->check($parameters['ownerRecord']);
            }

            $ownership = Panel::fromRequest($context->request)->getTenantOwnershipForModel($parameters['relationship']->getRelated()::class, $context->request);

            foreach ($choices as [, $record]) {
                $ownership?->check($record);
            }
        }

        return true;
    }

    protected function isWriteRefusal(QueryException $exception): bool
    {
        // Linking writes through query builder statements, so any data or integrity constraint violation refuses the link.
        return $this->using === null && in_array(substr((string) $exception->getCode(), 0, 2), ['22', '23'], true);
    }
}
