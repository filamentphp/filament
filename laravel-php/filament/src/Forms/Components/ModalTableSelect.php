<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Method;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use LogicException;

class ModalTableSelect extends Select
{
    protected string | Table | Closure | null $tableConfiguration = null;

    /** @var array<array-key, mixed> | Closure */
    protected array | Closure $tableArguments = [];

    protected ?Closure $modifySelectActionUsing = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): (bool | null) | null */
    protected bool | Expression | Closure | null $hasBadges = null;

    protected Color | string | Closure | null $badgeColor = null;

    public function getType(): string
    {
        return 'modalTableSelect';
    }

    public function tableConfiguration(string | Table | Closure $tableConfiguration): static
    {
        $this->tableConfiguration = $tableConfiguration;

        return $this;
    }

    public function getTableConfiguration(Context $context): string | Table
    {
        $configuration = $this->evaluate($this->tableConfiguration, $context);

        if (! is_string($configuration) && ! $configuration instanceof Table) {
            throw new LogicException('A modal table select requires a table or configuration class.');
        }

        return $configuration;
    }

    /** @param array<array-key, mixed> | Closure $arguments */
    public function tableArguments(array | Closure $arguments): static
    {
        $this->tableArguments = $arguments;

        return $this;
    }

    /** @return array<array-key, mixed> */
    public function getTableArguments(Context $context): array
    {
        $arguments = $this->evaluate($this->tableArguments, $context) ?? [];

        if (! is_array($arguments)) {
            throw new LogicException('Table arguments must be an array.');
        }

        return $arguments;
    }

    public function selectAction(?Closure $callback): static
    {
        $this->modifySelectActionUsing = $callback;

        return $this;
    }

    public function getSelectAction(Context $context): Action
    {
        $action = Action::make('select')
            ->label(Localization::get('filament-forms::components.modal_table_select.actions.select.label'))
            ->icon('forms::components.modal-table-select.actions.select')
            ->modal(Modal::make()->slideOver()->width('4xl')->heading($this->getLabel($context))
                ->cancelActionLabel(Localization::get('filament-actions::modal.actions.cancel.label'))
                ->submitActionLabel(Localization::get('filament-forms::components.modal_table_select.actions.select.actions.select.label')));

        return $this->configureOptionAction($context, $action, $this->modifySelectActionUsing);
    }

    /** @param bool | Expression<bool> | Closure(mixed ...): (bool | null) | null $condition */
    public function badge(bool | Expression | Closure | null $condition = true): static
    {
        $this->hasBadges = $condition;

        return $this;
    }

    public function hasBadges(Context $context): bool
    {
        $condition = $this->hasBadges instanceof Closure ? $this->evaluate($this->hasBadges, $context) : $this->hasBadges;

        return $this->evaluateBoolean($condition ?? $this->getMultipleSetting($context), $context, 'badge');
    }

    public function badgeColor(Color | string | Closure | null $color): static
    {
        $this->badgeColor = $color;

        return $this;
    }

    public function getBadgeColor(Context $context): ?string
    {
        $color = $this->evaluate($this->badgeColor, $context);

        return $color === null ? null : Color::resolveName($color, 'badge');
    }

    public function validate(): void
    {
        parent::validate();

        if ($this->tableConfiguration === null) {
            throw new LogicException('A modal table select requires tableConfiguration().');
        }

        if ($this->hasCreateOptionActionFormSchema() || $this->hasEditOptionActionFormSchema() || $this->modifyManageOptionActionsUsing !== null) {
            throw new LogicException('A modal table select only selects existing records.');
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array<array-key, string | array{html: string, plain: string}>
     */
    private function getPickerLabels(Context $context, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $labels = [];

        foreach ($this->searchesServer() ? array_chunk($keys, self::MAX_LABELS) : [$keys] as $batch) {
            $enabled = $this->getEnabledLabels($this->resolveOptionBatch($context, $batch, cacheForSubmission: false));

            if ($this->hasRelationship() && $this->getOptionLabelsUsing !== $this->relationshipOptionLabels) {
                $options = $this->relationshipOptions($context, $batch);
                $allowed = $this->getEnabledLabels(static::flattenOptions($this->applyOptionDisabling($context, $this->normalizeOptions($options))));
                $enabled = array_intersect_key($enabled, $allowed);
            }

            $labels += $enabled;
        }

        $labels = array_intersect_key($labels, array_flip($keys));
        $cases = $this->getEnumValues($context);

        return $cases === null ? $labels : array_intersect_key($labels, array_flip($cases));
    }

    public function getProps(Context $context): array
    {
        $overLimit = $this->getPersistedSelection($context) === null;
        $props = $this->getSelectFieldProps($context, $overLimit);
        $action = $overLimit || (($props['disabled'] ?? false) && $this->getDisabledExpression() === null) ? null : $this->getSelectAction($context);
        $modal = $action?->getSurfaces()['modal'] ?? null;
        $keys = $overLimit ? [] : array_values(array_unique($this->selectedValues($context)));

        if ($this->searchesServer() || $this->hasRelationship()) {
            $keys = array_slice($keys, 0, self::MAX_LABELS);
        }

        return [
            ...$props,
            'multiple' => $this->evaluateBoolean($this->getMultipleSetting($context), $context, 'multiple'),
            'optionLabels' => (object) $this->getPickerLabels($context, $keys),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'badge' => $this->hasBadges($context),
            'badgeColor' => $this->getBadgeColor($context),
            ...$action && ! $action->isHidden($context) && $modal instanceof Modal ? [
                'selectAction' => $action->getTriggerProps(clone $context, omitDefaultTrigger: true),
                'modal' => $modal->presentation($context)['props'],
            ] : [],
        ];
    }

    public function getMethods(): array
    {
        return [...Field::getMethods(), 'getRecords' => Method::isolated(function (Context $context, array $arguments): array {
            $action = $this->getSelectAction($context);
            abort_if($action->isHidden($context) || $action->isDisabled($context) || ! isset($action->getSurfaces()['modal']), 403);

            $configuration = $this->getTableConfiguration($context);
            $table = ($configuration instanceof Table ? clone $configuration : Table::make())->arguments($this->getTableArguments($context));

            if (is_string($configuration)) {
                if (! is_callable([$configuration, 'configure'])) {
                    throw new LogicException('A table configuration class needs a static configure(Table $table): Table method.');
                }

                $table = $configuration::configure($table);

                if (! $table instanceof Table) {
                    throw new LogicException('The table configuration must return a Table.');
                }
            }

            $query = null;

            if ($this->hasRelationship()) {
                [$query, $key] = $this->optionSource($context, null, forLookup: true);

                if ($key !== $query->getModel()->getKeyName()) {
                    throw new LogicException('A modal table select requires the related primary key.');
                }
            }

            $maximum = $this->isMultiple($context) ? $this->getMaxItems($context) : 1;

            if ($this->searchesServer() || $this->hasRelationship()) {
                $maximum = min($maximum ?? self::MAX_LABELS, self::MAX_LABELS);
            }
            $initial = ($arguments['initialize'] ?? false) === true ? $this->selectedValues($context) : [];

            if ($maximum !== null && count($initial) > $maximum) {
                throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.max_selectable_records', ['max' => $maximum])]);
            }

            return $table->maxSelectableRecords($maximum)->getPickerRecords(
                $context,
                $arguments,
                $initial,
                $query,
                fn ($keys): array => $this->getPickerLabels($context, $keys),
            );
        })];
    }
}
