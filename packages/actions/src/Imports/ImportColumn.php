<?php

namespace Filament\Actions\Imports;

use BackedEnum;
use Closure;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Forms\Components\Concerns\HasEnum;
use Filament\Forms\Components\Select;
use Filament\Support\Components\Component;
use Filament\Support\Services\RelationshipJoiner;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

use function Filament\Support\lcfirst_preserving_acronyms;

class ImportColumn extends Component
{
    use HasEnum;

    protected string $name;

    protected string | Closure | null $label = null;

    protected bool | Closure $isMappingRequired = false;

    protected bool | Closure $isMappingRequiredForNewRecordsOnly = false;

    protected int | Closure | null $decimalPlaces = null;

    protected bool | Closure $isNumeric = false;

    protected bool $shouldCastToInteger = false;

    protected bool | Closure $isBoolean = false;

    protected bool | Closure $isBlankStateIgnored = false;

    protected string | Closure | null $arraySeparator = null;

    /**
     * @var array<string> | Closure
     */
    protected array | Closure $guesses = [];

    protected ?Closure $fillRecordUsing = null;

    protected ?Closure $saveRelationshipsUsing = null;

    protected ?Closure $castStateUsing = null;

    /**
     * @var array<mixed> | Closure
     */
    protected array | Closure $dataValidationRules = [];

    /**
     * @var array<mixed> | Closure
     */
    protected array | Closure $nestedRecursiveDataValidationRules = [];

    protected ?Importer $importer = null;

    /**
     * @var array<mixed> | Closure | null
     */
    protected array | Closure | null $examples = null;

    protected string | Closure | null $exampleHeader = null;

    protected string | Closure | null $relationship = null;

    /**
     * @var string | array<string> | Closure | null
     */
    protected string | array | Closure | null $resolveRelationshipUsing = null;

    /**
     * @var array<Model | array{records: ?Collection, hasAllRelatedRecords: ?bool} | null>
     */
    protected array $resolvedRelatedRecords = [];

    protected string | Closure | null $validationAttribute = null;

    protected string $evaluationIdentifier = 'column';

    protected string | Htmlable | Closure | null $helperText = null;

    protected bool | Closure $isSensitive = false;

    final public function __construct(string $name)
    {
        $this->name($name);
    }

    public static function make(?string $name = null): static
    {
        $importColumnClass = static::class;

        $name ??= static::getDefaultName();

        if (blank($name)) {
            throw new InvalidArgumentException("Import column of class [{$importColumnClass}] must have a unique name, passed to the [make()] method.");
        }

        $static = app($importColumnClass, ['name' => $name]);
        $static->configure();

        return $static;
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function getSelect(): Select
    {
        return Select::make($this->getName())
            ->label($this->getLabel())
            ->placeholder(__('filament-actions::import.modal.form.columns.placeholder'))
            ->required($this->isMappingRequired())
            ->belowContent($this->helperText);
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function example(mixed $example): static
    {
        $this->examples($example);

        return $this;
    }

    public function examples(mixed $examples): static
    {
        if (
            (! is_array($examples)) &&
            (! $examples instanceof Closure)
        ) {
            $examples = Arr::wrap($examples);
        }

        $this->examples = $examples;

        return $this;
    }

    public function exampleHeader(string | Closure | null $header): static
    {
        $this->exampleHeader = $header;

        return $this;
    }

    public function requiredMapping(bool | Closure $condition = true): static
    {
        $this->isMappingRequired = $condition;

        return $this;
    }

    public function requiredMappingForNewRecordsOnly(bool | Closure $condition = true): static
    {
        $this->isMappingRequiredForNewRecordsOnly = $condition;

        return $this;
    }

    public function numeric(bool | Closure $condition = true, int | Closure | null $decimalPlaces = null): static
    {
        $this->isNumeric = $condition;
        $this->decimalPlaces = $decimalPlaces;
        $this->shouldCastToInteger = false;

        return $this;
    }

    public function helperText(string | Htmlable | Closure | null $text): static
    {
        $this->helperText = $text;

        return $this;
    }

    public function integer(bool | Closure $condition = true): static
    {
        $this->numeric($condition, decimalPlaces: 0);
        $this->shouldCastToInteger = true;

        return $this;
    }

    public function boolean(bool | Closure $condition = true): static
    {
        $this->isBoolean = $condition;

        return $this;
    }

    public function ignoreBlankState(bool | Closure $condition = true): static
    {
        $this->isBlankStateIgnored = $condition;

        return $this;
    }

    /**
     * @param  array<mixed> | Closure  $rules
     */
    public function rules(array | Closure $rules): static
    {
        $this->dataValidationRules = $rules;

        return $this;
    }

    /**
     * @param  array<mixed> | Closure  $rules
     */
    public function nestedRecursiveRules(array | Closure $rules): static
    {
        $this->nestedRecursiveDataValidationRules = $rules;

        return $this;
    }

    public function array(string | Closure | null $separator = ','): static
    {
        $this->multiple($separator);

        return $this;
    }

    public function multiple(string | Closure | null $separator = ','): static
    {
        $this->arraySeparator = $separator;

        return $this;
    }

    /**
     * @deprecated Use `guesses()` instead.
     *
     * @param  array<string> | Closure  $guesses
     */
    public function guess(array | Closure $guesses): static
    {
        return $this->guesses($guesses);
    }

    /**
     * @param  array<string> | Closure  $guesses
     */
    public function guesses(array | Closure $guesses): static
    {
        $this->guesses = $guesses;

        return $this;
    }

    public function importer(?Importer $importer): static
    {
        $this->importer = $importer;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getGuesses(): array
    {
        $guesses = $this->evaluate($this->guesses);

        array_unshift($guesses, $this->getName());

        if (filled($label = $this->getLabel())) {
            array_unshift($guesses, $this->getLabel());
        }

        return array_reduce($guesses, function (array $carry, string $guess): array {
            $carry[] = Str::lower($guess);

            $guess = (string) str($guess)
                ->lower()
                ->replace('-', ' ')
                ->replace('_', ' ');
            $carry[] = $guess;

            if (str($guess)->contains(' ')) {
                $carry[] = (string) str($guess)->replace(' ', '-');
                $carry[] = (string) str($guess)->replace(' ', '_');
            }

            return $carry;
        }, []);
    }

    public function castStateUsing(?Closure $callback): static
    {
        $this->castStateUsing = $callback;

        return $this;
    }

    public function fillRecordUsing(?Closure $callback): static
    {
        $this->fillRecordUsing = $callback;

        return $this;
    }

    public function saveRelationshipsUsing(?Closure $callback): static
    {
        $this->saveRelationshipsUsing = $callback;

        return $this;
    }

    public function castState(mixed $state): mixed
    {
        $originalState = $state;

        if (filled($arraySeparator = $this->getArraySeparator())) {
            $state = collect(explode($arraySeparator, strval($state)))
                ->map(fn (mixed $stateItem): mixed => $this->castStateItem($stateItem))
                ->filter(fn (mixed $stateItem): bool => filled($stateItem))
                ->values()
                ->all();
        } else {
            $state = $this->castStateItem($state);
        }

        if ($this->castStateUsing instanceof Closure) {
            return $this->evaluate($this->castStateUsing, [
                'originalState' => $originalState,
                'state' => $state,
            ]);
        }

        return $state;
    }

    public function fillRecord(mixed $state): void
    {
        if ($this->fillRecordUsing instanceof Closure) {
            $this->evaluate($this->fillRecordUsing, [
                'state' => $state,
            ]);

            return;
        }

        $relationship = $this->getRelationship();

        if ($relationship instanceof BelongsTo) {
            $relationship->associate($this->resolveRelatedRecord($state));

            return;
        }

        if ($relationship instanceof BelongsToMany) {
            return;
        }

        $record = $this->getRecord();

        data_set($record, $this->getName(), $state);
    }

    public function saveRelationships(mixed $state): void
    {
        if ($this->saveRelationshipsUsing instanceof Closure) {
            $this->evaluate($this->saveRelationshipsUsing, [
                'state' => $state,
            ]);

            return;
        }

        $relationship = $this->getRelationship();

        if (! $relationship instanceof BelongsToMany) {
            return;
        }

        $keysToAttach = $this->resolveRelatedRecords($state)?->pluck($relationship->getRelatedKeyName());
        $pivotQuery = $relationship->newPivotQuery();
        $grammar = $pivotQuery->getGrammar();
        $relatedPivotKeyName = $relationship->getRelatedPivotKeyName();
        $wrappedPivotKey = $grammar->wrap($relatedPivotKeyName);

        // Allow two bindings per key (`whereIn()` and `CASE`) within SQLite's legacy 999-parameter limit.
        $batchSize = max(1, intdiv(999 - count($pivotQuery->getBindings()), 2));

        foreach ($keysToAttach?->chunk($batchSize) ?? [] as $batch) {
            // Let the database compare keys, but remove matches by position to preserve duplicate new records.
            $counts = $batch->keys()->map(
                static fn (int $index): string => "COUNT(CASE WHEN {$wrappedPivotKey} = ? THEN 1 END) AS " . $grammar->wrap((string) $index),
            );

            $matches = (clone $pivotQuery)
                ->whereIn($relatedPivotKeyName, $batch->all())
                ->selectRaw($counts->implode(', '), $batch->values()->all())
                ->first();

            $keysToAttach->forget(collect($matches)->filter()->keys());
        }

        $relationship->attach($keysToAttach?->all());
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getExampleHeader(): string
    {
        return $this->evaluate($this->exampleHeader) ?? $this->getName();
    }

    /**
     * @return array<mixed>
     */
    public function getDataValidationRules(): array
    {
        $rules = $this->evaluate($this->dataValidationRules);

        if ($this->hasRelationship()) {
            $rules[] = function (string $attribute, mixed $state, Closure $fail): void {
                if (blank($state)) {
                    return;
                }

                if ($this->isMultiple()) {
                    $records = $this->resolveRelatedRecords($state);
                    $values = array_filter($state, filled(...));

                    // Custom casters and resolvers may use non-scalar values.
                    if (count(array_filter($values, is_scalar(...))) === count($values)) {
                        $values = array_unique($values);
                    }

                    if (
                        ($records?->count() >= count($values)) &&
                        ($this->resolvedRelatedRecords[json_encode($state)]['hasAllRelatedRecords'] ?? true)
                    ) {
                        return;
                    }

                    $fail('validation.exists')->translate();

                    return;
                }

                $record = $this->resolveRelatedRecord($state);

                if ($record instanceof Model) {
                    return;
                }

                $fail('validation.exists')->translate();
            };
        }

        if ((! $this->isMultiple()) && filled($enum = $this->getBackedEnum())) {
            $rules[] = 'nullable';
            $rules[] = Rule::enum($enum);
        }

        return $rules;
    }

    public function resolveRelatedRecord(mixed $state): ?Model
    {
        if (array_key_exists($state, $this->resolvedRelatedRecords)) {
            return $this->resolvedRelatedRecords[$state];
        }

        /** @var BelongsTo $relationship */
        $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): ?Relation => $this->getRelationship());
        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        if (blank($this->resolveRelationshipUsing)) {
            // A blank state means there is no related record. Looking it up would match records where the column is `NULL`.
            if (blank($state)) {
                return $this->resolvedRelatedRecords[$state] = null;
            }

            return $this->resolvedRelatedRecords[$state] = $relationshipQuery
                ->where($relationship->getQualifiedOwnerKeyName(), $state)
                ->first();
        }

        $resolveUsing = $this->evaluate($this->resolveRelationshipUsing, [
            'state' => $state,
        ]);

        if (blank($resolveUsing)) {
            return $this->resolvedRelatedRecords[$state] = null;
        }

        if ($resolveUsing instanceof Model) {
            return $this->resolvedRelatedRecords[$state] = $resolveUsing;
        }

        if (! is_array($resolveUsing) && ! is_string($resolveUsing)) {
            return null;
        }

        // A `resolveUsing` function may return a record for a blank state, but a blank state is never looked up in a column.
        if (blank($state)) {
            return $this->resolvedRelatedRecords[$state] = null;
        }

        $resolveUsing = Arr::wrap($resolveUsing);

        $relationshipQuery->where(function (Builder $query) use ($resolveUsing, $state): void {
            $isFirst = true;

            foreach ($resolveUsing as $columnToResolve) {
                $whereClause = $isFirst ? 'where' : 'orWhere';

                $query->{$whereClause}(
                    $columnToResolve,
                    $state,
                );

                $isFirst = false;
            }
        });

        return $this->resolvedRelatedRecords[$state] = $relationshipQuery->first();
    }

    /**
     * @param  array<mixed>  $state
     */
    public function resolveRelatedRecords(array $state): ?Collection
    {
        $encodedState = json_encode($state);

        if (array_key_exists($encodedState, $this->resolvedRelatedRecords)) {
            return $this->resolvedRelatedRecords[$encodedState]['records'];
        }

        /** @var BelongsToMany $relationship */
        $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): ?Relation => $this->getRelationship());
        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        $resolveUsing = blank($this->resolveRelationshipUsing)
            ? $relationship->getQualifiedRelatedKeyName()
            : $this->evaluate($this->resolveRelationshipUsing, [
                'state' => $state,
            ]);

        if (blank($resolveUsing)) {
            $this->resolvedRelatedRecords[$encodedState] = [
                'records' => null,
                'hasAllRelatedRecords' => null,
            ];

            return null;
        }

        if ($resolveUsing instanceof Collection) {
            $this->resolvedRelatedRecords[$encodedState] = [
                'records' => $resolveUsing,
                'hasAllRelatedRecords' => null,
            ];

            return $resolveUsing;
        }

        if (! is_array($resolveUsing) && ! is_string($resolveUsing)) {
            return null;
        }

        $resolveUsing = Arr::wrap($resolveUsing);

        $applyLookup = static function (Builder $query, array $values) use ($resolveUsing): void {
            $query->where(static function (Builder $query) use ($resolveUsing, $values): void {
                $isFirst = true;

                foreach ($resolveUsing as $columnToResolve) {
                    $whereClause = $isFirst ? 'whereIn' : 'orWhereIn';

                    $query->{$whereClause}(
                        $columnToResolve,
                        $values,
                    );

                    $isFirst = false;
                }
            });
        };

        $recordsQuery = clone $relationshipQuery;
        $applyLookup($recordsQuery, $state);
        // The query is distinct by its order columns too, so a record may be returned more than once.
        $records = $recordsQuery->get()->unique();
        $values = array_filter($state, filled(...));
        $hasAllRelatedRecords = null;

        if (count(array_filter($values, is_scalar(...))) === count($values)) {
            $hasAllRelatedRecords = true;

            foreach (collect($values)->uniqueStrict() as $value) {
                $query = clone $relationshipQuery;
                $applyLookup($query, [$value]);

                if ($query->getQuery()->getGrammar() instanceof SqlServerGrammar) {
                    // SQL Server's `exists()` replaces the projection, invalidating ordered `DISTINCT` queries.
                    // Preserve it without running the result callbacks that `first()` would invoke.
                    $query = $query->toBase();
                    $query->applyBeforeQueryCallbacks();

                    if ($query->groupLimit === null) {
                        $query->limit(1);
                    }

                    $hasRelatedRecord = $query->getConnection()->selectOne(
                        $query->toSql(),
                        $query->getBindings(),
                        ! $query->useWritePdo,
                    ) !== null;
                } else {
                    $hasRelatedRecord = $query->exists();
                }

                if ($hasRelatedRecord) {
                    continue;
                }

                $hasAllRelatedRecords = false;

                break;
            }
        }

        $this->resolvedRelatedRecords[$encodedState] = [
            'records' => $records,
            'hasAllRelatedRecords' => $hasAllRelatedRecords,
        ];

        return $records;
    }

    public function clearResolvedRelatedRecords(): void
    {
        $this->resolvedRelatedRecords = [];
    }

    /**
     * @return array<mixed>
     */
    public function getNestedRecursiveDataValidationRules(): array
    {
        $rules = $this->evaluate($this->nestedRecursiveDataValidationRules);

        if ($this->isMultiple() && filled($enum = $this->getBackedEnum())) {
            $rules[] = Rule::enum($enum);
        }

        return $rules;
    }

    public function isNumeric(): bool
    {
        return (bool) $this->evaluate($this->isNumeric);
    }

    public function isBoolean(): bool
    {
        return (bool) $this->evaluate($this->isBoolean);
    }

    public function isBlankStateIgnored(): bool
    {
        return (bool) $this->evaluate($this->isBlankStateIgnored);
    }

    public function getDecimalPlaces(): ?int
    {
        return $this->evaluate($this->decimalPlaces);
    }

    public function getArraySeparator(): ?string
    {
        return $this->evaluate($this->arraySeparator);
    }

    public function isMultiple(): bool
    {
        return filled($this->getArraySeparator());
    }

    public function getImporter(): ?Importer
    {
        return $this->importer;
    }

    /**
     * @deprecated Use `getExamples()` instead.
     */
    public function getExample(): mixed
    {
        return Arr::first($this->getExamples());
    }

    /**
     * @return array<mixed>
     */
    public function getExamples(): array
    {
        if ($this->examples !== null) {
            return Arr::wrap($this->evaluate($this->examples));
        }

        if ($this->enum instanceof Closure) {
            return [];
        }

        if (blank($enum = $this->getBackedEnum())) {
            return [];
        }

        return array_map(
            static fn (BackedEnum $case): string | int => $case->value,
            $enum::cases(),
        );
    }

    /**
     * @return class-string<BackedEnum> | null
     */
    protected function getBackedEnum(): ?string
    {
        if (blank($enum = $this->getEnum())) {
            return null;
        }

        if (! is_a($enum, BackedEnum::class, allow_string: true)) {
            throw new InvalidArgumentException("Enum [{$enum}] must be a backed enum.");
        }

        return $enum;
    }

    /**
     * @param  string | array<string> | Closure | null  $resolveUsing
     */
    public function relationship(string | Closure | null $name = null, string | array | Closure | null $resolveUsing = null): static
    {
        $this->relationship = $name ?? $this->getName();
        $this->resolveRelationshipUsing = $resolveUsing;

        return $this;
    }

    public function getRelationship(): BelongsTo | BelongsToMany | null
    {
        $name = $this->getRelationshipName();

        if (blank($name)) {
            return null;
        }

        return $this->getRecord()->{$name}();
    }

    public function getRelationshipName(): ?string
    {
        return $this->evaluate($this->relationship);
    }

    public function getRecord(): ?Model
    {
        return $this->getImporter()?->getRecord();
    }

    public function isMappingRequired(): bool
    {
        return (bool) $this->evaluate($this->isMappingRequired);
    }

    public function isMappingRequiredForNewRecordsOnly(): bool
    {
        return (bool) $this->evaluate($this->isMappingRequiredForNewRecordsOnly);
    }

    public function hasRelationship(): bool
    {
        return filled($this->getRelationshipName());
    }

    public function validationAttribute(string | Closure | null $label): static
    {
        $this->validationAttribute = $label;

        return $this;
    }

    public function getValidationAttribute(): ?string
    {
        return $this->evaluate($this->validationAttribute) ?? (filled($label = $this->getLabel()) ? lcfirst_preserving_acronyms($label) : null);
    }

    public function getLabel(): ?string
    {
        return $this->evaluate($this->label);
    }

    protected function castStateItem(mixed $state): mixed
    {
        if (is_string($state)) {
            $state = trim($state);
        }

        if (blank($state)) {
            return null;
        }

        if ($this->isBoolean()) {
            return $this->castBooleanStateItem($state);
        }

        if ($this->isNumeric()) {
            return $this->castNumericStateItem($state);
        }

        return $state;
    }

    protected function castBooleanStateItem(mixed $state): bool
    {
        // Narrow down the possible values of the state to make comparison easier.
        $state = strtolower(strval($state));

        return match ($state) {
            '1', 'true', 'yes', 'y', 'on' => true,
            '0', 'false', 'no', 'n', 'off' => false,
            default => (bool) $state,
        };
    }

    protected function castNumericStateItem(mixed $state): int | float
    {
        if ($this->shouldCastToInteger) {
            return $this->castIntegerStateItem($state)
                ?? throw new RowImportFailedException(__('validation.integer', ['attribute' => $this->getValidationAttribute() ?? $this->getName()]));
        }

        if (is_string($state)) {
            if ($this->isStateWithoutNumber($state)) {
                throw new RowImportFailedException(__('validation.numeric', ['attribute' => $this->getValidationAttribute() ?? $this->getName()]));
            }

            $state = $this->normalizeNegativeNumber($state);
        }

        // Numbers in scientific notation, such as `1.5E+12`, would lose their exponent.
        if (! is_numeric($state)) {
            $state = preg_replace('/[^0-9.-]/', '', $state);
        }

        $state = floatval($state);

        if (! is_finite($state)) {
            throw new RowImportFailedException(__('validation.numeric', ['attribute' => $this->getValidationAttribute() ?? $this->getName()]));
        }

        $decimalPlaces = $this->getDecimalPlaces();

        return $decimalPlaces === null ? $state : round($state, $decimalPlaces);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function isStateWithoutNumber(string $state): bool
    {
        if (preg_match('/[0-9]/', $state)) {
            // The digit in the spreadsheet error `#DIV/0!` is not a value.
            return (bool) preg_match('/^#.*DIV\/0!$/iu', $state);
        }

        // Accounting formats write zero as a dash with a currency on one side, such as `R$ -` or `- kr`. Text such as `N-A` or `N - A` is not a dash.
        return ! preg_match('/^\s*(?:(?:\p{L}*\p{Sc}\s*|\p{L}+\.?\s+)?[\p{Pd}\x{2212}]|[\p{Pd}\x{2212}](?:\s*\p{Sc}\p{L}*|\s+\p{L}+\.?))\s*$/u', $state);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function castIntegerStateItem(string | int | float $state): ?int
    {
        if (is_int($state)) {
            return $state;
        }

        if (is_float($state)) {
            $rounded = round($state);

            return (($rounded >= PHP_INT_MIN) && ($rounded < (PHP_INT_MAX + 1))) ? (int) $rounded : null;
        }

        if ($this->isStateWithoutNumber($state) || preg_match('/[0-9.]e[+-]?[0-9]/i', $state)) {
            return null;
        }

        $state = preg_replace('/[^0-9.-]/', '', $this->normalizeNegativeNumber($state));

        // Round using the first fractional digit without converting the whole number to a float.
        preg_match('/^(-?)0*([0-9]*)(?:\.([0-9]))?/', $state, $parts);
        $integer = filter_var($parts[1] . ($parts[2] ?: '0'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if (($integer === null) || (($parts[3] ?? '0') < '5')) {
            return $integer;
        }

        if (($integer === PHP_INT_MIN) || ($integer === PHP_INT_MAX)) {
            return null;
        }

        return $parts[1] === '-' ? $integer - 1 : $integer + 1;
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function normalizeNegativeNumber(string $state): string
    {
        // Some locales, such as `sv_SE`, use the Unicode minus sign instead of a hyphen.
        $state = str_replace("\u{2212}", '-', $state);

        // Accounting formats write negative numbers as `(1,234.50)` or `1,234.50-`.
        if (
            preg_match('/^[^0-9-]*\([^0-9-]*?(\.?[0-9][^()-]*)\)[^0-9-]*$/', $state, $matches) ||
            preg_match('/^([^-]*[0-9])\s*-(?:\s[^0-9-]*)?$/', $state, $matches)
        ) {
            return "-{$matches[1]}";
        }

        return $state;
    }

    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'data' => [$this->getImporter()->getData()],
            'importer' => [$this->getImporter()],
            'options' => [$this->getImporter()->getOptions()],
            'originalData' => [$this->getImporter()->getOriginalData()],
            'record' => [$this->getRecord()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }

    protected function resolveDefaultClosureDependencyForEvaluationByType(string $parameterType): array
    {
        $record = is_a($parameterType, Model::class, allow_string: true) ? $this->getRecord() : null;

        return match ($parameterType) {
            Importer::class => [$this->getImporter()],
            Model::class, $record instanceof Model ? $record::class : null => [$record],
            default => parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType),
        };
    }

    public function sensitive(bool | Closure $condition = true): static
    {
        $this->isSensitive = $condition;

        return $this;
    }

    public function isSensitive(): bool
    {
        return (bool) $this->evaluate($this->isSensitive);
    }
}
