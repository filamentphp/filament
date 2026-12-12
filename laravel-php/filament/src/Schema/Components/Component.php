<?php

namespace Filament\Schema\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Submission;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schema\Method;
use Filament\Schema\Slot;
use Filament\Schema\Surface;
use Filament\Subject;
use LogicException;

abstract class Component
{
    protected ?Subject $subjectBinding = null;

    protected bool $hasSubject = false;

    /** @var array{name: string, mapping: ModelPersistence | null} | null */
    protected ?array $relationship = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $relationshipCondition = true;

    /** @param bool | Expression<bool> | Closure $condition */
    public function relationship(string $name, ?ModelPersistence $persistence = null, bool | Expression | Closure $condition = true): static
    {
        if ($this instanceof Field && $condition !== true) {
            throw new LogicException('Only singular relationship layouts support a relationship condition.');
        }

        $this->relationship = ['name' => $name, 'mapping' => $persistence];
        $this->relationshipCondition = $condition;

        return $this;
    }

    /**
     * @param  class-string | null  $parentModel
     * @return ($parentModel is null ? array{name: string, mapping: ModelPersistence | null} | null : array{name: string, mapping: ModelPersistence} | null)
     */
    public function getRelationship(?string $parentModel = null): ?array
    {
        $relationship = $this->relationship;

        if ($relationship !== null && $parentModel !== null) {
            $relationship['mapping'] = ModelPersistence::related($parentModel, $relationship['name'], $relationship['mapping'], $this);
        }

        return $relationship;
    }

    public function getRelationshipCondition(Context $context): bool
    {
        return $this->evaluateBoolean($this->relationshipCondition, $context);
    }

    protected ?string $key = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isHidden = false;

    /** @var list<Component> | Schema | Closure(mixed ...): (list<Component> | Schema) */
    protected array | Schema | Closure $schema = [];

    /** @var array<string, Slot> */
    protected array $slots = [];

    protected ?string $statePath = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDisabled = false;

    /** @var Closure(mixed ...): void | null */
    protected ?Closure $afterStateUpdated = null;

    /** @var array<string, Method> */
    protected array $methods = [];

    /** @var array<string, Surface> */
    protected array $surfaces = [];

    public function surface(string $name, ?Surface $surface): static
    {
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name)) {
            throw new LogicException('A surface name must start with a letter and contain only letters, digits, underscores or hyphens.');
        }

        if ($surface === null) {
            unset($this->surfaces[$name]);
        } else {
            $this->surfaces[$name] = $surface;
        }

        return $this;
    }

    /** @return array<string, Surface> */
    public function getSurfaces(): array
    {
        $surfaces = $this->resolveSurfaces();

        if ($surfaces !== [] && $this->methods !== [] && array_intersect(['prepareSurface', 'surface', 'readSurface', 'applySurface'], array_keys($this->methods)) !== []) {
            throw new LogicException('A surface owner cannot override the surface transport methods.');
        }

        return $surfaces;
    }

    /** @return array<string, Surface> */
    protected function resolveSurfaces(): array
    {
        return $this->surfaces;
    }

    /** @return array<string, array<string, mixed>> */
    public function renderSurfaces(Context $context): array
    {
        $surfaces = $this->getSurfaces();

        if ($surfaces !== [] && ($this->key === null || $this->key === '')) {
            throw new LogicException('A surface owner needs a key.');
        }

        $definitions = [];

        foreach ($surfaces as $name => $surface) {
            $definitions[$name] = $surface->definition($context, $name, $this);
        }

        return $definitions;
    }

    /**
     * Binds the type or object this component is about, without loading or saving form state.
     *
     * @param  class-string | object | Closure(mixed ...): (class-string | object) | null  $subject
     */
    public function subject(string | object | null $subject): static
    {
        return $this->subjectBinding(Subject::make($subject));
    }

    /** @internal */
    public function subjectBinding(?Subject $subject): static
    {
        $this->hasSubject = true;
        $this->subjectBinding = $subject;

        return $this;
    }

    /** @internal */
    public function bindSubjectContext(Context $context, string $address): Context
    {
        if (($relationship = $this->getRelationship($context->getSubjectType())) !== null) {
            if ($this->hasSubject) {
                throw new LogicException('A relationship component cannot also configure a subject.');
            }

            if (! $this instanceof Field || $this->getItemSchema() === null) {
                if ($relationship['mapping'] === null) {
                    throw new LogicException('A relationship requires a parent model.');
                }

                return $relationship['mapping']->relatedSubject($relationship['name'])->resolve($context, $address);
            }
        }

        if (! $this->hasSubject) {
            return $context;
        }

        return $this->subjectBinding?->resolve($context, $address) ?? $context->withSubjectScope(null);
    }

    public function statePath(string $path): static
    {
        $this->statePath = $path;

        return $this;
    }

    public function getStatePath(): string
    {
        return $this->statePath ?? ($this instanceof Field ? '' : ($this->getRelationship()['name'] ?? ''));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function disabled(bool | Expression | Closure $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function isDisabled(Context $context): bool
    {
        return $this->evaluateBoolean($this->isDisabled, $context);
    }

    /** @return Expression<bool> | null */
    public function getDisabledExpression(): ?Expression
    {
        return $this->isDisabled instanceof Expression ? $this->isDisabled : null;
    }

    public function afterStateUpdated(Closure $callback): static
    {
        $this->afterStateUpdated = $callback;

        return $this;
    }

    /** @return Closure(mixed ...): void | null */
    public function getAfterStateUpdated(): ?Closure
    {
        return $this->afterStateUpdated;
    }

    /** @param array<string, Method> $methods */
    public function methods(array $methods): static
    {
        $this->methods = $methods;

        return $this;
    }

    /** @return array<string, Method> */
    public function getMethods(): array
    {
        $surfaces = $this->getSurfaces();

        if ($surfaces === []) {
            return $this->methods;
        }

        $resolve = function (array $arguments) use ($surfaces): array {
            $name = $arguments['surface'] ?? null;

            if (! is_string($name) || ! isset($surfaces[$name])) {
                abort(404);
            }
            $surfaces[$name]->validate($this);

            return [$name, $surfaces[$name]];
        };
        $call = function (Context $context, array $arguments, bool $reading = false, bool $applying = false) use ($resolve): array {
            [$name, $surface] = $resolve($arguments);

            return $surface->call($context, $arguments, $this, $name, $reading, $applying);
        };

        return [...$this->methods,
            'prepareSurface' => Method::make(function (Context $context, array $arguments) use ($resolve): array {
                [$name, $surface] = $resolve($arguments);
                abort_if(isset($arguments['key']) && $arguments['key'] !== ($surface->getKey() ?? $name), 404);

                return $surface->prepare($context, $surface->mountArguments($arguments), $this);
            }),
            'surface' => Method::isolated($call),
            'readSurface' => Method::make(static fn (Context $context, array $arguments): array => $call($context, $arguments, true)),
            'applySurface' => Method::write(static fn (Context $context, array $arguments): Submission => new Submission($call($context, $arguments, applying: true))),
        ];
    }

    public function key(?string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hidden(bool | Expression | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function visible(bool | Expression | Closure $condition = true): static
    {
        return $this->hidden(match (true) {
            $condition instanceof Expression => $condition->not(),
            $condition instanceof Closure => fn (Context $context): bool => ! $this->evaluate($condition, $context),
            default => ! $condition,
        });
    }

    public function isHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->isHidden, $context);
    }

    /** @return Expression<bool> | null */
    public function getHiddenExpression(): ?Expression
    {
        return $this->isHidden instanceof Expression ? $this->isHidden : null;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function schema(array | Schema | Closure $components): static
    {
        $this->schema = $components instanceof Closure ? $components : Schema::from($components);

        return $this;
    }

    public function getSchema(?Context $context = null): Schema
    {
        if ($this->schema instanceof Closure) {
            return $context === null ? Schema::make() : Schema::from($this->evaluate($this->schema, $context));
        }

        return Schema::from($this->schema);
    }

    /** @param list<Component> | Schema | Closure $components */
    public function slot(string $name, array | Schema | Closure $components): static
    {
        if ($this instanceof Field || $this instanceof Form || $this instanceof Text) {
            throw new LogicException('Named slots are supported on layout and custom components.');
        }

        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this])->schema($components);

        return $this;
    }

    /** @return list<Slot> */
    public function getSlots(): array
    {
        return array_values($this->slots);
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $context->evaluate($value, $this, $parameters);
    }

    /**
     * @param  bool | Expression<mixed> | Closure(mixed ...): bool  $value
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateBoolean(bool | Expression | Closure $value, Context $context, ?string $prop = null, array $parameters = []): bool
    {
        $result = $prop === null ? $this->evaluate($value, $context, $parameters) : $context->prop($prop, $value, $this, $parameters);

        if (($value instanceof Expression) && (! is_bool($result))) {
            throw new LogicException('A boolean setting expression must return a boolean.');
        }

        return (bool) $result;
    }

    abstract public function getType(): string;

    public function validate(): void {}

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [];
    }
}
