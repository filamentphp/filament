<?php

namespace Filament\Schema;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Expression\Operand;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Schema;
use Filament\Schema\Components\Component;
use Illuminate\Support\Facades\Validator;
use LogicException;

/** Separately mounted schema content, owned by a component. */
abstract class Surface
{
    /** @var list<Component> | Schema | Closure(mixed ...): (list<Component> | Schema) */
    protected array | Schema | Closure $schema = [];

    protected ?Schema $footer = null;

    protected ?string $key = null;

    protected ?bool $isLazy = null;

    protected bool $shouldCloseAfterSubmit = true;

    protected bool $hasUnsavedChangesAlert = false;

    protected ?string $applyForm = null;

    protected ?Method $applyUsing = null;

    /** @var array<string, array<string, mixed>> */
    protected array $fill = [];

    /** @param array<string, array<string, mixed>> $forms */
    public function fill(array $forms): static
    {
        $this->fill = $forms;

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function schema(array | Schema | Closure $components): static
    {
        $this->schema = $components instanceof Closure ? $components : Schema::from($components);

        return $this;
    }

    /** @param list<Component> | Schema $components */
    public function footer(array | Schema $components): static
    {
        $this->footer = Schema::from($components);

        return $this;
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

    public function lazy(bool $condition = true): static
    {
        $this->isLazy = $condition;

        return $this;
    }

    public function closeAfterSubmit(bool $condition = true): static
    {
        $this->shouldCloseAfterSubmit = $condition;

        return $this;
    }

    public function unsavedChangesAlert(bool $condition = true): static
    {
        $this->hasUnsavedChangesAlert = $condition;

        return $this;
    }

    public function applyUsing(string $form, Closure $callback): static
    {
        $this->applyForm = $form;
        $this->applyUsing = Method::write($callback);

        return $this;
    }

    public function validate(Component $owner): void
    {
        if ($this->key === '') {
            throw new LogicException('A surface key cannot be empty.');
        }

        Schema::validate([...$this->resolveSchema($owner)->getComponents(), $this->footerSlot($owner)]);
    }

    protected function resolveSchema(Component $owner, ?Context $context = null): Schema
    {
        if ($this->schema instanceof Closure) {
            return $context === null ? Schema::make() : Schema::from($context->inside('')->evaluate($this->schema, $owner));
        }

        return Schema::from($this->schema);
    }

    protected function footerSlot(Component $owner): Slot
    {
        return app(Slot::class, ['name' => 'footer', 'owner' => $owner])->statePath('')->schema($this->footer ?? $this->defaultFooter());
    }

    protected function defaultFooter(): Schema
    {
        return Schema::make();
    }

    /** @return array{props: array<string, mixed>, expressions: object} */
    abstract protected function presentation(Context $context): array;

    /** @return array{props: array<string, mixed>, expressions: object, key: string, applyForm: ?string, unsavedChangesAlert: bool, content?: array<string, mixed>} */
    public function definition(Context $context, string $name, Component $owner): array
    {
        $isLazy = $this->isLazy ?? ($this->schema instanceof Closure || Schema::from($this->schema)->getComponents() !== []);

        return [
            ...$this->presentation($context),
            'key' => $this->key ?? $name,
            'applyForm' => $this->applyForm,
            'unsavedChangesAlert' => $this->hasUnsavedChangesAlert,
            ...($isLazy ? [] : ['content' => $this->prepare($context, [], $owner)]),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{Context, Tree, int}
     */
    protected function mount(Context $context, array $arguments, Component $owner): array
    {
        $context = $context->withArguments($arguments);
        $schema = $this->resolveSchema($owner, $context);
        $context = $context->forSurface();
        $tree = new Tree([...$schema->getComponents(), $this->footerSlot($owner)], $context, $context->state);

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Field) {
                throw new LogicException('Surface fields must belong to an explicit form.');
            }
        }

        if ($this->applyForm !== null && ! $tree->find($this->applyForm)?->component instanceof Form) {
            throw new LogicException('applyUsing() must address a form in the surface schema.');
        }

        return [$context, $tree, $schema->getColumns()];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function prepare(Context $context, array $arguments, Component $owner): array
    {
        $container = $context->getContainer();
        [$context, $tree, $columns] = $this->mount($context, $arguments, $owner);
        $fill = [];

        foreach ($this->fill as $key => $values) {
            $entry = $tree->find($key);

            if (! $entry?->component instanceof Form || $entry->isHidden($context, $context->state)) {
                throw new LogicException("Surface fill() must address a visible local form [{$key}].");
            }
            $fill[$key] = (object) array_map(
                static fn (mixed $value): array => ($value instanceof Operand ? $value : Expression::value($value))->toArray($container),
                $values,
            );
        }

        return [
            'schema' => $tree->render($context, $context->state, formFill: array_map(array_keys(...), $this->fill)),
            'schemaColumns' => $columns,
            ...($fill === [] ? [] : ['fill' => (object) $fill]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function call(Context $context, array $arguments, Component $owner, string $name, bool $readOnly = false, bool $applying = false): array
    {
        Validator::make($arguments, [
            'key' => ['required', 'string'],
            'request' => ['required', 'array'],
            'request.state' => ['present', 'array'],
            'request.arguments' => ['present', 'array'],
            'mount' => ['sometimes', 'array'],
        ])->validate();
        abort_unless($arguments['key'] === ($this->key ?? $name), 404);

        /** @var array{component: string, method: string, state: array<string, mixed>, arguments: array<string, mixed>, updated?: list<string>, old?: array<string, mixed>} $request */
        $request = $arguments['request'];
        $request['updated'] ??= [];
        $request['old'] ??= [];
        $mount = $this->mountArguments($arguments);
        [$mounted, $tree] = $this->mount($context, $mount, $owner);
        $entry = $tree->formFor($request['component']);

        if ($entry?->component instanceof Form) {
            abort_if($entry->isHidden($mounted, $mounted->state), 404);
            $isSubmit = $request['component'] === $entry->key && $request['method'] === 'submit';
            $isApply = $isSubmit && $entry->key === $this->applyForm;
            abort_if($isApply && ! $applying, 403, 'Applying requires the owner write boundary.');
            abort_if($applying && ! $isApply, 403, 'This request does not apply the surface.');

            $response = $entry->component->call(
                $mounted,
                $entry->key,
                $request,
                $entry->isDisabled($mounted, $mounted->state),
                $readOnly,
                $isApply ? fn (array $data, mixed $result): mixed => $this->applyUsing?->call($context, $mount, $owner, ['data' => $data, 'result' => $result]) : null,
                isMounted: true,
            );

            if ($isSubmit && isset($response['submitted'])) {
                $response['completion'] = ['close' => $this->shouldCloseAfterSubmit];
            }

            return $response;
        }

        abort_if($applying, 403);

        return $tree->callComponent($mounted, $mounted->state, $request, $readOnly);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @internal
     */
    public function mountArguments(array $arguments): array
    {
        $mount = $arguments['mount'] ?? [];

        if (! is_array($mount)) {
            abort(422);
        }
        $parameters = [];

        foreach ($mount as $name => $value) {
            if (! is_string($name)) {
                abort(422);
            }
            $parameters[$name] = $value;
        }

        return $parameters;
    }
}
