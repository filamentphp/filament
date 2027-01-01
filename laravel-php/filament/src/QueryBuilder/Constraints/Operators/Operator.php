<?php

namespace Filament\QueryBuilder\Constraints\Operators;

use Closure;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Resources\Filters\FilterForm;
use Filament\Resources\InvalidSelection;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

class Operator
{
    use EvaluatesResourceCallbacks;

    protected const bool ONLY_ADDS_WHERE_CLAUSES = false;

    protected ?Constraint $constraint = null;

    protected bool $isInverse = false;

    /** @var array<array-key, mixed> */
    protected array $settings = [];

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $label = null;

    protected ?string $translationKey = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $summary = null;

    protected bool | Closure $isHidden = false;

    protected bool | Closure $isVisible = true;

    /** @var list<Component> | Closure(mixed ...): list<Component> | null */
    protected array | Closure | null $formSchema = null;

    protected ?Closure $modifyQueryUsing = null;

    protected ?Closure $modifyBaseQueryUsing = null;

    public function __construct(
        protected ?string $name = null,
    ) {}

    public static function make(?string $name = null): static
    {
        $operator = app(static::class, ['name' => $name]);
        $operator->setUp();

        return $operator;
    }

    protected function setUp(): void {}

    public function name(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getName(): string
    {
        if (blank($this->name) || str_ends_with($this->name, '.inverse')) {
            throw new LogicException('An operator needs a name without the reserved .inverse suffix.');
        }

        return $this->name;
    }

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;
        $this->translationKey = null;

        return $this;
    }

    public function getLabel(): string
    {
        if ($this->translationKey !== null) {
            return Localization::get($this->translationKey . ($this->isInverse() ? '.label.inverse' : '.label.direct'));
        }

        $label = $this->label instanceof Closure ? $this->evaluate($this->label, $this->parameters()) : $this->label;

        return $label ?? Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($this->getName())));
    }

    public function summary(string | Closure | null $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function getSummary(): string
    {
        $summary = $this->summary instanceof Closure ? $this->evaluate($this->summary, $this->parameters()) : $this->summary;

        return $summary ?? $this->getDefaultSummary();
    }

    protected function getDefaultSummary(): string
    {
        return $this->getConstraint()->getAttributeLabel() . ' ' . Str::lcfirst($this->getLabel());
    }

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    public function isHidden(): bool
    {
        $parameters = ['operator' => $this, 'constraint' => $this->constraint];

        return ($this->isHidden instanceof Closure ? $this->evaluate($this->isHidden, $parameters) : $this->isHidden)
            || ! ($this->isVisible instanceof Closure ? $this->evaluate($this->isVisible, $parameters) : $this->isVisible);
    }

    public function isVisible(): bool
    {
        return ! $this->isHidden();
    }

    /** @param list<Component> | Closure | null $schema */
    public function form(array | Closure | null $schema): static
    {
        $this->formSchema = $schema;

        return $this;
    }

    /** @return list<Component> */
    public function getFormSchema(): array
    {
        return $this->formSchema instanceof Closure ? $this->evaluate($this->formSchema, ['operator' => $this, 'constraint' => $this->constraint]) : ($this->formSchema ?? []);
    }

    /** @internal */
    public function getForm(): ?FilterForm
    {
        $schema = $this->getFormSchema();

        return $schema === [] ? null : FilterForm::make('settings')->submitAction(false)->submitDirectly()->schema($schema);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public function validatedSettings(array $input): array
    {
        $form = $this->getForm();

        if ($form === null && $input !== []) {
            throw new InvalidSelection('settings');
        }

        return $form?->validatedData($input) ?? [];
    }

    /**
     * Describes the rule to data sources other than models, alongside its validated settings.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function describe(): array
    {
        return [];
    }

    public function query(?Closure $callback): static
    {
        return $this->modifyQueryUsing($callback);
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    public function baseQuery(?Closure $callback): static
    {
        return $this->modifyBaseQueryUsing($callback);
    }

    public function modifyBaseQueryUsing(?Closure $callback): static
    {
        $this->modifyBaseQueryUsing = $callback;

        return $this;
    }

    /**
     * Whether the operator can compare a related value, which only a base query callback receives as a query instead of a column.
     *
     * @internal
     */
    public function comparesRelated(): bool
    {
        return $this->modifyBaseQueryUsing !== null;
    }

    /** @internal */
    public function requiresScopedQuery(): bool
    {
        return ! static::ONLY_ADDS_WHERE_CLAUSES || $this->modifyBaseQueryUsing !== null || $this->modifyQueryUsing !== null;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function applyToBaseQuery(Builder $query): Builder
    {
        $column = $query->qualifyColumn($this->getConstraint()->getAttribute());
        $callback = $this->modifyBaseQueryUsing ?? $this->modifyQueryUsing;

        if ($callback === null) {
            return $this->apply($query, $column);
        }

        $result = $this->evaluate($callback, $this->parameters() + ['query' => $query, 'column' => $column, 'qualifiedColumn' => $column]) ?? $query;

        if (! $result instanceof Builder) {
            throw new LogicException('An operator query must return an Eloquent builder or nothing.');
        }

        return $result;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        throw new LogicException('An operator on a model needs a query.');
    }

    public function constraint(?Constraint $constraint): static
    {
        $this->constraint = $constraint;

        return $this;
    }

    public function getConstraint(): Constraint
    {
        return $this->constraint ?? throw new LogicException('The operator has no constraint.');
    }

    /** @param array<array-key, mixed> | null $settings */
    public function settings(?array $settings): static
    {
        $this->settings = $settings ?? [];

        return $this;
    }

    /** @return array<array-key, mixed> */
    public function getSettings(): array
    {
        return $this->settings;
    }

    public function inverse(?bool $condition = true): static
    {
        $this->isInverse = $condition ?? false;

        return $this;
    }

    public function isInverse(): bool
    {
        return $this->isInverse;
    }

    /** @return array<string, mixed> */
    private function parameters(): array
    {
        return ['operator' => $this, 'constraint' => $this->constraint, 'settings' => $this->settings, 'isInverse' => $this->isInverse];
    }
}
