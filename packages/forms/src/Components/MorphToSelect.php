<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Forms\Components\MorphToSelect\Type;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\HasLabel;
use Filament\Schemas\Components\Concerns\HasName;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Concerns\CanBeContained;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use InvalidArgumentException;
use LogicException;

class MorphToSelect extends Component
{
    use CanBeContained;
    use Concerns\CanAllowHtml;
    use Concerns\CanBeMarkedAsRequired;
    use Concerns\CanBeNative;
    use Concerns\CanBePreloaded;
    use Concerns\CanBeSearchable;
    use Concerns\HasLoadingMessage;
    use HasLabel {
        getLabel as getBaseLabel;
    }
    use HasName;

    protected string $view = 'filament-schemas::components.fieldset';

    protected bool | Closure $isRequired = false;

    protected int | Closure $optionsLimit = 50;

    /**
     * @var array<Type> | Closure
     */
    protected array | Closure $types = [];

    protected ?Closure $modifyTypeSelectUsing = null;

    protected ?Closure $modifyKeySelectUsing = null;

    protected bool | Closure $hasTypeSelectToggleButtons = false;

    protected ?Closure $selectedTypeResolver = null;

    /**
     * @var array{0: Closure, 1: ?string} | null
     */
    protected ?array $selectedTypeOfCachedDefaultChildSchemas = null;

    final public function __construct(string $name)
    {
        $this->name($name);
    }

    public static function make(?string $name = null): static
    {
        $morphToSelectClass = static::class;

        $name ??= static::getDefaultName();

        if (blank($name)) {
            throw new InvalidArgumentException("MorphToSelect of class [{$morphToSelectClass}] must have a unique name, passed to the [make()] method.");
        }

        $static = app($morphToSelectClass, ['name' => $name]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema(static function (MorphToSelect $component): array {
            $relationship = $component->getRelationship();
            $typeColumn = $relationship->getMorphType();
            $keyColumn = $relationship->getForeignKeyName();

            $types = $component->getTypes();
            $isRequired = $component->isRequired();

            $typeSelect = $component->hasTypeSelectToggleButtons()
                ? ToggleButtons::make($typeColumn)
                    ->label($component->getLabel())
                    ->hiddenLabel()
                    ->options(array_map(
                        static fn (Type $type): string => $type->getLabel(),
                        $types,
                    ))
                    ->inline()
                    ->required($isRequired)
                    ->live()
                    ->afterStateUpdated(static function (Set $set) use ($component, $keyColumn): void {
                        $set($keyColumn, null);
                        $component->callAfterStateUpdatedForChildComponent();
                    })
                : Select::make($typeColumn)
                    ->label($component->getLabel())
                    ->hiddenLabel()
                    ->options(array_map(
                        static fn (Type $type): string => $type->getLabel(),
                        $types,
                    ))
                    ->native($component->isNative())
                    ->required($isRequired)
                    ->live()
                    ->afterStateUpdated(static function (Set $set) use ($component, $keyColumn): void {
                        $set($keyColumn, null);
                        $component->callAfterStateUpdatedForChildComponent();
                    });

            if (($callback = $component->getModifyTypeSelectUsingCallback()) instanceof Closure) {
                $typeSelect = $component->evaluate($callback, [
                    'select' => $typeSelect,
                    'toggleButtons' => $typeSelect,
                ]) ?? $typeSelect;
            }

            // The type select is evaluated before its schema exists.
            $typeSelect->container($component->makeChildSchema('default'));

            // The key is resolved for the type that is saved with it: the stored
            // or default type when the type select is not saved.
            $getSelectedType = static function () use ($component, $typeColumn, $types, $typeSelect): ?Type {
                if ($typeSelect->isDehydrated()) {
                    $typeKey = $component->makeGetUtility()($typeColumn);
                } else {
                    $record = $component->getRecord();

                    $typeKey = (($record instanceof Model) && $record->exists)
                        ? $record->getAttribute($typeColumn)
                        : $typeSelect->getDefaultState();
                }

                return (filled($typeKey) && (is_string($typeKey) || is_int($typeKey))) ? ($types[$typeKey] ?? null) : null;
            };

            $component->selectedTypeResolver = $getSelectedType;

            $keySelect = Select::make($keyColumn)
                ->label(static fn (): ?string => $getSelectedType()?->getLabel())
                ->hiddenLabel()
                ->options(static fn (Select $component): ?array => $component->evaluate($getSelectedType()?->getOptionsUsing))
                ->dynamicOptions(static fn (Select $component): ?bool => $component->isPreloaded() ? null : false)
                ->getSearchResultsUsing(static fn (Select $component, $search): ?array => $component->evaluate($getSelectedType()?->getSearchResultsUsing, ['search' => $search]))
                ->getOptionLabelUsing(static fn (Select $component, $value): ?string => $component->evaluate($getSelectedType()?->getOptionLabelUsing, ['value' => $value]))
                ->native($component->isNative())
                ->required(static fn (): bool => filled($getSelectedType()))
                ->hidden(static fn (): bool => blank($getSelectedType()))
                // Clearing the type clears the key, if the type is saved.
                ->dehydratedWhenHidden(static fn (): bool => blank($getSelectedType()) && $typeSelect->isDehydrated())
                ->searchable($component->isSearchable())
                ->searchDebounce($component->getSearchDebounce())
                ->searchPrompt($component->getSearchPrompt())
                ->searchingMessage($component->getSearchingMessage())
                ->noOptionsMessage($component->getNoOptionsMessage())
                ->noSearchResultsMessage($component->getNoSearchResultsMessage())
                ->loadingMessage($component->getLoadingMessage())
                ->allowHtml($component->isHtmlAllowed())
                ->optionsLimit($component->getOptionsLimit())
                ->preload($component->isPreloaded())
                ->when(
                    $component->isLive(),
                    fn (Select $select) => $select->live(onBlur: $component->isLiveOnBlur()),
                )
                ->afterStateUpdated(static function () use ($component): void {
                    $component->callAfterStateUpdatedForChildComponent();
                })
                ->actionSchemaModel(static fn (): ?string => $getSelectedType()?->getModel());

            if (($callback = $component->getModifyKeySelectUsingCallback()) instanceof Closure) {
                $keySelect = $component->evaluate($callback, [
                    'select' => $keySelect,
                ]) ?? $keySelect;
            }

            if (($callback = $getSelectedType()?->getModifyKeySelectUsingCallback()) instanceof Closure) {
                $keySelect = $component->evaluate($callback, [
                    'select' => $keySelect,
                ]) ?? $keySelect;
            }

            // When the key select is not saved, the stored type is kept with it.
            if ($typeSelect instanceof Field) {
                $isStoredTypeLocked = static fn (): bool => (($record = $component->getRecord()) instanceof Model) && $record->exists && $typeSelect->isDehydrated() && (! $keySelect->isDehydrated());

                $typeSelect
                    ->rule(static fn (): In => Rule::in([$component->getRecord()->getAttribute($typeColumn)]), $isStoredTypeLocked)
                    ->rule('required', static fn (): bool => $isStoredTypeLocked() && filled($component->getRecord()->getAttribute($typeColumn)));
            }

            return [$typeSelect, $keySelect];
        });
    }

    /**
     * @return array<Schema>
     */
    public function getDefaultChildSchemas(): array
    {
        $childSchemas = parent::getDefaultChildSchemas();

        $this->selectedTypeOfCachedDefaultChildSchemas = [$this->selectedTypeResolver, ($this->selectedTypeResolver)()?->getAlias()];

        return $childSchemas;
    }

    /**
     * The selected type's `modifyKeySelectUsing()` callback is applied when the
     * child schema is built, so the cache is stale once the selected type changes.
     */
    protected function areCachedDefaultChildSchemasFresh(): bool
    {
        if ($this->selectedTypeOfCachedDefaultChildSchemas === null) {
            return true;
        }

        [$resolveSelectedType, $selectedType] = $this->selectedTypeOfCachedDefaultChildSchemas;

        return $resolveSelectedType()?->getAlias() === $selectedType;
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function modifyTypeSelectUsing(?Closure $callback): static
    {
        $this->modifyTypeSelectUsing = $callback;

        return $this;
    }

    public function modifyKeySelectUsing(?Closure $callback): static
    {
        $this->modifyKeySelectUsing = $callback;

        return $this;
    }

    public function getModifyTypeSelectUsingCallback(): ?Closure
    {
        return $this->modifyTypeSelectUsing;
    }

    public function getModifyKeySelectUsingCallback(): ?Closure
    {
        return $this->modifyKeySelectUsing;
    }

    public function typeSelectToggleButtons(bool | Closure $condition = true): static
    {
        $this->hasTypeSelectToggleButtons = $condition;

        return $this;
    }

    public function hasTypeSelectToggleButtons(): bool
    {
        return (bool) $this->evaluate($this->hasTypeSelectToggleButtons);
    }

    public function optionsLimit(int | Closure $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    public function required(bool | Closure $condition = true): static
    {
        $this->isRequired = $condition;

        return $this;
    }

    /**
     * @param  array<Type> | Closure  $types
     */
    public function types(array | Closure $types): static
    {
        $this->types = $types;

        return $this;
    }

    public function getRelationship(): MorphTo
    {
        $record = $this->getModelInstance();

        $relationshipName = $this->getName();

        if ($record->hasAttribute($relationshipName) || (! $record->isRelation($relationshipName))) {
            throw new LogicException("The relationship [{$relationshipName}] does not exist on the model [{$this->getModel()}].");
        }

        return $record->{$relationshipName}();
    }

    /**
     * @return array<string, Type>
     */
    public function getTypes(): array
    {
        $types = [];

        foreach ($this->evaluate($this->types) as $type) {
            $types[$type->getAlias()] = $type;
        }

        return $types;
    }

    public function isRequired(): bool
    {
        return (bool) $this->evaluate($this->isRequired);
    }

    public function getOptionsLimit(): int
    {
        return $this->evaluate($this->optionsLimit);
    }

    public function getLabel(): string | Htmlable | null
    {
        if (filled($label = $this->getBaseLabel())) {
            return $label;
        }

        $label = (string) str($this->getName())
            ->afterLast('.')
            ->kebab()
            ->replace(['-', '_'], ' ')
            ->ucfirst();

        return $this->shouldTranslateLabel ? __($label) : $label;
    }

    public function callAfterStateUpdatedForChildComponent(bool $shouldBubbleToParents = true): static
    {
        return parent::callAfterStateUpdated($shouldBubbleToParents);
    }

    public function callAfterStateUpdated(bool $shouldBubbleToParents = true): static
    {
        if ($shouldBubbleToParents) {
            $this->getContainer()->getParentComponent()?->callAfterStateUpdated();
        }

        return $this;
    }
}
