<?php

namespace Filament;

use Carbon\CarbonImmutable;
use Closure;
use Filament\Contracts\HasAttribute;
use Filament\Forms\SelectOption;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use UnitEnum;

class Attribute
{
    use EvaluatesResourceCallbacks;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $label = null;

    /** @var list<array{string | list<mixed> | Closure, bool | Expression<bool> | Closure}> */
    protected array $rules = [];

    protected Response | Closure | null $viewAuthorization = null;

    protected Response | Closure | null $updateAuthorization = null;

    /** @var array<array-key, string | Htmlable | UnitEnum | SelectOption | array<array-key, string | Htmlable | UnitEnum | SelectOption>> | class-string<UnitEnum> | Expression<mixed> | Closure | null */
    protected array | string | Expression | Closure | null $options = null;

    /** @var list<string> */
    protected array $dependencies = [];

    protected bool | Closure $isSortable = false;

    protected bool | Closure $isSearchable = false;

    protected string | Closure | null $description = null;

    public function __construct(
        protected HasAttribute $case,
    ) {
        if (! is_string($case->value) || $case->value === '') {
            throw new InvalidArgumentException('An attribute case must have a non-empty string value.');
        }
    }

    public static function make(HasAttribute $case): static
    {
        return app(static::class, ['case' => $case]);
    }

    public function getName(): string
    {
        return (string) $this->case->value;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @return string | Expression<string> | Closure | null */
    public function getLabel(): string | Expression | Closure | null
    {
        return $this->label;
    }

    /**
     * @param  string | list<mixed> | Closure  $rules
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function rules(string | array | Closure $rules, bool | Expression | Closure $condition = true): static
    {
        $this->rules[] = [$rules, $condition];

        return $this;
    }

    /** @return list<array{string | list<mixed> | Closure, bool | Expression<bool> | Closure}> */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function authorizeView(Response | Closure | null $authorization): static
    {
        $this->viewAuthorization = $authorization;

        return $this;
    }

    public function authorizeUpdate(Response | Closure | null $authorization): static
    {
        $this->updateAuthorization = $authorization;

        return $this;
    }

    /**
     * Whether the view decision is a callback, which may depend on the record.
     *
     * @internal
     */
    public function hasViewAuthorizationCallback(): bool
    {
        return $this->viewAuthorization instanceof Closure;
    }

    /** @param object | array<array-key, mixed> | null $record */
    public function getViewAuthorizationResponse(object | array | null $record = null): Response
    {
        return $this->authorizationResponse($this->viewAuthorization, $record);
    }

    /** @param object | array<array-key, mixed> | null $record */
    public function getUpdateAuthorizationResponse(object | array | null $record = null): Response
    {
        return $this->authorizationResponse($this->updateAuthorization, $record);
    }

    /** @param object | array<array-key, mixed> | null $record */
    private function authorizationResponse(Response | Closure | null $authorization, object | array | null $record): Response
    {
        if (! $authorization instanceof Closure) {
            return $authorization ?? Response::allow();
        }

        // Outside a panel request, such as in a queued import, there's no panel.
        $parameters = [
            'record' => $record,
            'panel' => (app()->bound('request') && (request()->route('filamentPanel') !== null)) ? Panel::fromRequest(request()) : null,
        ];

        $response = $this->evaluate($authorization, $parameters);

        if (! $response instanceof Response) {
            throw new LogicException('An attribute authorization callback must return a Laravel access response.');
        }

        return $response;
    }

    /** @param array<array-key, string | Htmlable | UnitEnum | SelectOption | array<array-key, string | Htmlable | UnitEnum | SelectOption>> | Arrayable<array-key, string | Htmlable | UnitEnum | SelectOption | array<array-key, string | Htmlable | UnitEnum | SelectOption>> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    public function options(array | Arrayable | string | Expression | Closure | null $options): static
    {
        $this->options = (($options instanceof Arrayable) && (! $options instanceof Expression)) ? $options->toArray() : $options;

        return $this;
    }

    /**
     * @param  object | class-string | null  $record
     * @return array<array-key, string | Htmlable | UnitEnum | SelectOption | array<array-key, string | Htmlable | UnitEnum | SelectOption>> | class-string<UnitEnum> | Expression<mixed> | Closure | null
     */
    public function getOptions(object | string | null $record = null): array | string | Expression | Closure | null
    {
        if ($this->options !== null || $record === null) {
            return $this->options;
        }

        $type = $this->getType($record);

        return $type !== null && enum_exists($type) ? $type : null;
    }

    public function dependsOn(string | HasAttribute ...$fields): static
    {
        $this->dependencies = array_map(static fn (string | HasAttribute $field): string => is_string($field) ? $field : (string) $field->value, array_values($fields));

        return $this;
    }

    /** @return list<string> */
    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    public function sortable(bool | Closure $condition = true): static
    {
        $this->isSortable = $condition;

        return $this;
    }

    /** @internal */
    public function getSortableCondition(): bool | Closure
    {
        return $this->isSortable;
    }

    public function isSortable(Context $context): bool
    {
        return $this->isSortable instanceof Closure
            ? $context->inside('')->evaluate($this->isSortable) === true
            : $this->isSortable;
    }

    public function searchable(bool | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function isSearchable(Context $context): bool
    {
        return $this->isSearchable instanceof Closure
            ? $context->inside('')->evaluate($this->isSearchable) === true
            : $this->isSearchable;
    }

    public function description(string | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getDescription(Context $context): ?string
    {
        $description = $this->description instanceof Closure
            ? $context->inside('')->evaluate($this->description)
            : $this->description;

        if ($description !== null && ! is_string($description)) {
            throw new LogicException('An attribute description must be a string or null.');
        }

        return $description;
    }

    /** @param object | class-string $record */
    public function getType(object | string $record): ?string
    {
        $propertyType = $this->propertyType($record);

        if ($propertyType !== null) {
            return $propertyType instanceof ReflectionNamedType ? $propertyType->getName() : null;
        }

        if (is_string($record) && is_a($record, Model::class, true)) {
            $record = app($record);
        }

        $name = $this->getName();

        if (! $record instanceof Model || $record->hasAnyGetMutator($name) || ! is_string($cast = $record->getCasts()[$name] ?? null)) {
            return null;
        }

        $type = explode(':', str_starts_with($cast, 'encrypted:') ? substr($cast, 10) : $cast, 2)[0];

        return match (strtolower($type)) {
            'integer', 'int', 'timestamp' => 'int',
            'boolean', 'bool' => 'bool',
            'float', 'double', 'real' => 'float',
            'decimal', 'string', 'hashed', 'encrypted' => 'string',
            'array', 'json' => 'array',
            'object' => 'object',
            'collection' => Collection::class,
            'date', 'datetime' => Carbon::class,
            'immutable_date', 'immutable_datetime' => CarbonImmutable::class,
            default => enum_exists($type) ? $type : null,
        };
    }

    /** @param object | class-string $record */
    public function isNullable(object | string $record): ?bool
    {
        return $this->propertyType($record)?->allowsNull();
    }

    /** @param object | class-string $record */
    private function propertyType(object | string $record): ?ReflectionType
    {
        if (! property_exists($record, $this->getName())) {
            return null;
        }

        $property = new ReflectionProperty($record, $this->getName());

        return $property->isPublic() && ! $property->isStatic() ? $property->getType() : null;
    }
}
