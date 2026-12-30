<?php

namespace Filament\Actions\Imports;

use BackedEnum;
use Closure;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Html;
use Filament\Localization;
use Filament\Schemas\Concerns\HasName;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use LogicException;

class ImportColumn
{
    use HasAttributeCase;
    use HasName;

    protected ?Importer $importer = null;

    protected string $name;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $helperText = null;

    protected bool | Closure $isMappingRequired = false;

    protected bool | Closure $isMappingRequiredForNewRecordsOnly = false;

    protected bool | Closure $isSensitive = false;

    /** @var list<string> | Closure(mixed ...): list<string> */
    protected array | Closure $guesses = [];

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $exampleHeader = null;

    /** @var array<mixed> | Closure | null */
    protected array | Closure | null $examples = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $enum = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $arraySeparator = null;

    protected bool | Closure | null $isBoolean = null;

    protected bool | Closure | null $isNumeric = null;

    protected bool $shouldCastToInteger = false;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $decimalPlaces = null;

    protected bool | Closure $isBlankStateIgnored = false;

    protected ?Closure $castStateUsing = null;

    protected ?Closure $fillRecordUsing = null;

    protected ?Closure $saveRelationshipsUsing = null;

    /** @var array<mixed> | Closure(mixed ...): array<mixed> */
    protected array | Closure $dataValidationRules = [];

    /** @var array<mixed> | Closure(mixed ...): array<mixed> */
    protected array | Closure $nestedRecursiveDataValidationRules = [];

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $validationAttribute = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $relationship = null;

    /** @var string | list<string> | Closure | null */
    protected string | array | Closure | null $resolveRelationshipUsing = null;

    private ?ImportRelationship $association = null;

    /** @var Collection<int, Model> | null */
    private ?Collection $resolvedRelatedRecords = null;

    private mixed $resolvedState = null;

    public function __construct(string $name)
    {
        $this->name($name);
    }

    public static function make(?string $name = null): static
    {
        return app(static::class, ['name' => $name ?? static::getDefaultName() ?? '']);
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function name(string $name): static
    {
        if (blank($name)) {
            throw new InvalidArgumentException('An import column must have a name.');
        }

        $this->name = $name;

        return $this;
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $column = static::make($attribute->getName());
        $column->attributeCase = $case;

        return $column->label($attribute->getLabel());
    }

    public function importer(?Importer $importer): static
    {
        $this->importer = $importer;

        return $this;
    }

    public function getImporter(): ?Importer
    {
        return $this->importer;
    }

    public function getRecord(): ?Model
    {
        return $this->importer?->getRecord();
    }

    /** @return array<string, mixed> */
    private function parameters(): array
    {
        return [
            'column' => $this,
            'importer' => $this->importer,
            'options' => $this->importer?->getOptions() ?? [],
            'record' => $this->getRecord(),
            'data' => $this->importer?->getData() ?? [],
            'originalData' => $this->importer?->getOriginalData() ?? [],
            'user' => Context::currentUser(),
        ];
    }

    /** @param string | Expression<string | null> | Closure(mixed ...): (string | null) | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        return $context->evaluate($this->label, parameters: $this->parameters()) ?? static::generateDefaultLabel($this->getName());
    }

    public function helperText(string | Htmlable | Closure | null $text): static
    {
        $this->helperText = $text;

        return $this;
    }

    public function getHelperText(Context $context): ?string
    {
        $text = $context->evaluate($this->helperText, parameters: $this->parameters());
        $text = $text === null ? null : Html::content($text);

        return is_array($text) ? $text['plain'] : $text;
    }

    public function requiredMapping(bool | Closure $condition = true): static
    {
        $this->isMappingRequired = $condition;

        return $this;
    }

    public function isRequiredMapping(Context $context): bool
    {
        return $context->evaluateBoolean($this->isMappingRequired, parameters: $this->parameters());
    }

    public function requiredMappingForNewRecordsOnly(bool | Closure $condition = true): static
    {
        $this->isMappingRequiredForNewRecordsOnly = $condition;

        return $this;
    }

    public function isMappingRequiredForNewRecordsOnly(Context $context): bool
    {
        return $context->evaluateBoolean($this->isMappingRequiredForNewRecordsOnly, parameters: $this->parameters());
    }

    public function sensitive(bool | Closure $condition = true): static
    {
        $this->isSensitive = $condition;

        return $this;
    }

    public function isSensitive(Context $context): bool
    {
        return $context->evaluateBoolean($this->isSensitive, parameters: $this->parameters());
    }

    /** @param list<string> | Closure $guesses */
    public function guesses(array | Closure $guesses): static
    {
        $this->guesses = $guesses;

        return $this;
    }

    /** @return list<string> */
    public function getGuesses(Context $context): array
    {
        $guesses = [$this->getLabel($context), $this->getName(), ...$context->evaluate($this->guesses, parameters: $this->parameters())];
        $headers = [];

        foreach (array_filter($guesses, filled(...)) as $guess) {
            $headers[] = $guess = Str::lower($guess);

            foreach ([' ', '-', '_'] as $separator) {
                $headers[] = str_replace([' ', '-', '_'], $separator, $guess);
            }
        }

        return array_values(array_unique($headers));
    }

    /**
     * @internal
     *
     * @param  array<array-key, string>  $headers
     * @return array<array-key, string>
     */
    public function matchingHeaders(Context $context, array $headers): array
    {
        $normalize = static fn (string $name): string => Str::lower(str_replace([' ', '-', '_'], '', $name));
        $guesses = array_map($normalize, $this->getGuesses($context));

        return array_filter($headers, static fn (string $header): bool => in_array($normalize($header), $guesses, true));
    }

    public function exampleHeader(string | Closure | null $header): static
    {
        $this->exampleHeader = $header;

        return $this;
    }

    public function getExampleHeader(Context $context): string
    {
        return $context->evaluate($this->exampleHeader, parameters: $this->parameters()) ?? $this->getName();
    }

    public function example(mixed $example): static
    {
        return $this->examples($example);
    }

    public function examples(mixed $examples): static
    {
        $this->examples = $examples instanceof Closure ? $examples : Arr::wrap($examples);

        return $this;
    }

    /** @return list<mixed> */
    public function getExamples(Context $context): array
    {
        if ($this->examples !== null) {
            return array_values(Arr::wrap($context->evaluate($this->examples, parameters: $this->parameters())));
        }

        if ($this->enum instanceof Closure || ($enum = $this->getEnum($context)) === null) {
            return [];
        }

        return array_map(static fn (BackedEnum $case): string | int => $case->value, $enum::cases());
    }

    public function enum(string | Closure | null $enum): static
    {
        $this->enum = $enum;

        return $this;
    }

    /** @return class-string<BackedEnum> | null */
    public function getEnum(Context $context): ?string
    {
        $enum = $context->evaluate($this->enum, parameters: $this->parameters());

        if ($this->enum === null && $this->attributeCase !== null && $this->importer !== null) {
            $type = $this->attributeCase->getAttribute()->getType($this->importer::getModel());
            $enum = $type !== null && enum_exists($type) ? $type : null;
        }

        if ($enum === null) {
            return null;
        }

        if (! is_subclass_of($enum, BackedEnum::class)) {
            throw new InvalidArgumentException('An import column requires a backed enum.');
        }

        return $enum;
    }

    public function array(string | Closure | null $separator = ','): static
    {
        return $this->multiple($separator);
    }

    public function multiple(string | Closure | null $separator = ','): static
    {
        $this->arraySeparator = $separator;

        return $this;
    }

    public function getArraySeparator(Context $context): ?string
    {
        return $context->evaluate($this->arraySeparator, parameters: $this->parameters());
    }

    public function isMultiple(Context $context): bool
    {
        return filled($this->getArraySeparator($context));
    }

    public function boolean(bool | Closure $condition = true): static
    {
        $this->isBoolean = $condition;

        return $this;
    }

    public function isBoolean(Context $context): bool
    {
        return $this->isBoolean !== null && $context->evaluateBoolean($this->isBoolean, parameters: $this->parameters());
    }

    public function numeric(bool | Closure $condition = true, int | Closure | null $decimalPlaces = null): static
    {
        $this->isNumeric = $condition;
        $this->decimalPlaces = $decimalPlaces;
        $this->shouldCastToInteger = false;

        return $this;
    }

    public function integer(bool | Closure $condition = true): static
    {
        $this->numeric($condition, decimalPlaces: 0);
        $this->shouldCastToInteger = true;

        return $this;
    }

    public function isNumeric(Context $context): bool
    {
        return $this->isNumeric !== null && $context->evaluateBoolean($this->isNumeric, parameters: $this->parameters());
    }

    public function getDecimalPlaces(Context $context): ?int
    {
        return $context->evaluate($this->decimalPlaces, parameters: $this->parameters());
    }

    public function ignoreBlankState(bool | Closure $condition = true): static
    {
        $this->isBlankStateIgnored = $condition;

        return $this;
    }

    public function isBlankStateIgnored(Context $context): bool
    {
        return $context->evaluateBoolean($this->isBlankStateIgnored, parameters: $this->parameters());
    }

    public function castStateUsing(?Closure $callback): static
    {
        $this->castStateUsing = $callback;

        return $this;
    }

    public function castState(Context $context, string $state): mixed
    {
        $originalState = $state;
        $type = match (true) {
            $this->isBoolean($context) => 'bool',
            $this->isNumeric($context) => $this->shouldCastToInteger ? 'int' : 'float',
            $this->isBoolean !== null, $this->isNumeric !== null, $this->castStateUsing !== null, $this->importer === null => null,
            default => $this->attributeCase?->getAttribute()->getType($this->importer::getModel()),
        };
        $separator = $this->getArraySeparator($context);

        if ($separator !== null && filled($separator)) {
            $items = array_map(fn (string $item): mixed => $this->castStateItem($context, $item, $type), explode($separator, $state));
            $state = array_values(array_filter($items, filled(...)));
        } else {
            $state = $this->castStateItem($context, $state, $type);
        }

        return $this->castStateUsing === null ? $state : $context->evaluate($this->castStateUsing, parameters: [
            ...$this->parameters(), 'state' => $state, 'originalState' => $originalState,
        ]);
    }

    protected function castStateItem(Context $context, string $state, ?string $type): mixed
    {
        $state = mb_trim($state);

        if ($state === '') {
            return null;
        }

        if ($type === 'bool') {
            return ! in_array(strtolower($state), ['0', 'false', 'no', 'n', 'off'], true);
        }

        if (! in_array($type, ['int', 'float'], true)) {
            return $state;
        }

        // Only strip currency and grouping from a complete amount. Dropping arbitrary characters can change a record key.
        if (! is_numeric($state) && preg_match(
            '/^(?:([+-]?)(\p{Sc})\s*)?' .
            '([+-]?(?:(?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.[0-9]*)?|\.[0-9]+))' .
            '(?:\s*(\p{Sc}))?$/uD',
            $state,
            $amount,
        ) && ($amount[2] === '' || ! isset($amount[4]))) {
            $state = $amount[1] . str_replace(',', '', $amount[3]);
        }

        if (! is_numeric($state)) {
            $number = null;
        } elseif ($type === 'int') {
            $number = $this->castIntegerStateItem($state);
        } else {
            $number = (float) $state;

            if (($precision = $this->getDecimalPlaces($context)) !== null) {
                $number = round($number, $precision);
            }
        }

        if ($number === null || (is_float($number) && ! is_finite($number))) {
            throw new RowImportFailedException(Localization::get('filament-actions::import.failure_csv.invalid_value', ['attribute' => $this->getValidationAttribute($context)]));
        }

        return $number;
    }

    protected function castIntegerStateItem(string $state): ?int
    {
        // Round using only the first fractional digit. A float would change large identifiers before lookup.
        if (! preg_match('/^([+-]?)0*([0-9]*)(?:\.([0-9])?[0-9]*)?$/D', $state, $parts)) {
            return null;
        }

        $integer = filter_var($parts[1] . ($parts[2] ?: '0'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if ($integer === null || ($parts[3] ?? '0') < '5') {
            return $integer;
        }

        if ($integer === PHP_INT_MIN || $integer === PHP_INT_MAX) {
            return null;
        }

        return $parts[1] === '-' ? $integer - 1 : $integer + 1;
    }

    /** @param array<mixed> | Closure $rules */
    public function rules(array | Closure $rules): static
    {
        $this->dataValidationRules = $rules;

        return $this;
    }

    /** @param array<mixed> | Closure $rules */
    public function nestedRecursiveRules(array | Closure $rules): static
    {
        $this->nestedRecursiveDataValidationRules = $rules;

        return $this;
    }

    public function validationAttribute(string | Closure | null $label): static
    {
        $this->validationAttribute = $label;

        return $this;
    }

    public function getValidationAttribute(Context $context): string
    {
        $attribute = $context->evaluate($this->validationAttribute, parameters: $this->parameters());

        if ($attribute !== null) {
            return $attribute;
        }

        $label = $this->getLabel($context);

        return preg_match('/^\p{Uppercase}/u', mb_substr($label, 1, 1)) ? $label : Str::lcfirst($label);
    }

    /** @return array<mixed> */
    public function getDataValidationRules(Context $context): array
    {
        $parameters = $this->parameters();
        $rules = [];

        foreach ($this->attributeCase?->getAttribute()->getRules() ?? [] as [$rule, $condition]) {
            if ($context->evaluateBoolean($condition, parameters: $parameters)) {
                $rules = [...$rules, ...Arr::wrap($context->evaluate($rule, parameters: $parameters))];
            }
        }

        $rules = [...$rules, ...$context->evaluate($this->dataValidationRules, parameters: $parameters)];

        if ($this->hasRelationship($context)) {
            $rules[] = function (string $attribute, mixed $state, Closure $fail) use ($context): void {
                if (filled($state) && $this->resolveRelatedRecords($context, $state) === null) {
                    $fail(Localization::get('filament-actions::import.failure_csv.relationship'));
                }
            };
        }

        if (! $this->isMultiple($context) && ($enum = $this->getEnum($context)) !== null) {
            $rules[] = 'nullable';
            $rules[] = Rule::enum($enum);
        }

        return $rules;
    }

    /** @return array<mixed> */
    public function getNestedRecursiveDataValidationRules(Context $context): array
    {
        $rules = $context->evaluate($this->nestedRecursiveDataValidationRules, parameters: $this->parameters());

        if ($this->isMultiple($context) && ($enum = $this->getEnum($context)) !== null) {
            $rules[] = Rule::enum($enum);
        }

        return $rules;
    }

    /** @param string | list<string> | Closure | null $resolveUsing */
    public function relationship(string | Closure | null $name = null, string | array | Closure | null $resolveUsing = null): static
    {
        $this->relationship = $name ?? $this->getName();
        $this->resolveRelationshipUsing = $resolveUsing;

        return $this;
    }

    public function getRelationshipName(Context $context): ?string
    {
        return $this->relationship === null ? null : $context->evaluate($this->relationship, parameters: $this->parameters());
    }

    public function hasRelationship(Context $context): bool
    {
        return filled($this->getRelationshipName($context));
    }

    /** @return BelongsTo<Model, Model> | BelongsToMany<Model, Model> | null */
    public function getRelationship(Context $context): BelongsTo | BelongsToMany | null
    {
        if ($this->association === null) {
            $name = $this->getRelationshipName($context);

            if ($name === null || blank($name)) {
                return null;
            }

            $this->association = ImportRelationship::make($name)->multiple($this->isMultiple($context));
        }

        return $this->association->getOptionRelationship($context, $this->getRecord() ?? throw new LogicException('Expected an import record.'));
    }

    public function resolveRelatedRecord(Context $context, mixed $state): ?Model
    {
        $records = $this->resolveRelatedRecords($context, $state) ?? throw new RowImportFailedException(Localization::get('filament-actions::import.failure_csv.relationship', ['attribute' => $this->getValidationAttribute($context)]));

        return $records->first();
    }

    /** @return Collection<int, Model> | null */
    public function resolveRelatedRecords(Context $context, mixed $state): ?Collection
    {
        if ($this->resolvedRelatedRecords !== null && $this->resolvedState === $state) {
            return $this->resolvedRelatedRecords;
        }

        $relationship = $this->getRelationship($context) ?? throw new LogicException('Expected an import relationship.');
        $resolveUsing = $this->resolveRelationshipUsing === null
            ? ($relationship instanceof BelongsTo ? $relationship->getOwnerKeyName() : $relationship->getRelatedKeyName())
            : $context->evaluate($this->resolveRelationshipUsing, parameters: [...$this->parameters(), 'state' => $state]);
        $this->resolvedState = $state;

        return $this->resolvedRelatedRecords = $this->association?->resolveRecords($context, $relationship, $state, $resolveUsing);
    }

    public function clearResolvedRelatedRecords(): void
    {
        $this->association = null;
        $this->resolvedRelatedRecords = null;
        $this->resolvedState = null;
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

    public function fillRecord(Context $context, mixed $state): void
    {
        if ($this->fillRecordUsing !== null) {
            $context->evaluate($this->fillRecordUsing, parameters: [...$this->parameters(), 'state' => $state]);

            return;
        }

        $relationship = $this->getRelationship($context);

        if ($relationship instanceof BelongsTo) {
            $relationship->associate($this->resolveRelatedRecord($context, $state));
        } elseif ($relationship === null) {
            $record = $this->getRecord() ?? throw new LogicException('Expected an import record.');
            $record->setAttribute(str_replace('.', '->', $this->getName()), $state);
        }
    }

    public function saveRelationships(Context $context, mixed $state): void
    {
        if ($this->saveRelationshipsUsing !== null) {
            $context->evaluate($this->saveRelationshipsUsing, parameters: [...$this->parameters(), 'state' => $state]);

            return;
        }

        $relationship = $this->getRelationship($context);

        if ($relationship instanceof BelongsToMany) {
            $records = $this->resolveRelatedRecords($context, $state) ?? throw new RowImportFailedException(Localization::get('filament-actions::import.failure_csv.relationship', ['attribute' => $this->getValidationAttribute($context)]));
            $this->association?->appendRecords($relationship, $records);
        }
    }
}
