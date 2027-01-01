<?php

namespace Filament\Schemas;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Actions\FooterAction;
use Filament\Context;
use Filament\Expression;
use Filament\Expression\Operand;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Validator;
use LogicException;

/** Separately mounted schema content, owned by a component. */
abstract class Surface
{
    /** @var list<Component | string | Htmlable> | Schema | Closure(mixed ...): (list<Component | string | Htmlable> | Schema) */
    protected array | Schema | Closure $schema = [];

    protected ?Schema $footer = null;

    protected ?string $key = null;

    protected ?bool $isLazy = null;

    protected bool $shouldCloseAfterSubmit = true;

    protected ?bool $hasUnsavedChangesAlert = null;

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

    /** @param list<Component | string | Htmlable> | Schema | Closure $components */
    public function schema(array | Schema | Closure $components): static
    {
        $this->schema = $components instanceof Closure ? $components : Schema::from($components);

        return $this;
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function footerActions(array | Schema $components): static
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

    /**
     * Returns the content and footer components without running callbacks, or `null` when a callback builds the content.
     *
     * @return list<Component> | null
     *
     * @internal
     */
    public function getFixedComponents(): ?array
    {
        if ($this->schema instanceof Closure) {
            return null;
        }

        return [...Schema::from($this->schema)->getComponents(), ...($this->footer?->getComponents() ?? [])];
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

    public function unsavedChangesAlert(?bool $condition = true): static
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

    public function validate(Component $owner, bool $protectsEditorsByDefault = false): void
    {
        if ($this->key === '') {
            throw new LogicException('A surface key cannot be empty.');
        }

        $body = $this->resolveSchema($owner)->getComponents();
        $footer = $this->footerSlot($owner);
        $targets = new FormTargets($this->applyForm, $footer->getKey(), $protectsEditorsByDefault);

        if ($this->schema instanceof Closure) {
            $targets->deferChildren('');
        }

        Schema::validate([...$body, $footer], isPage: false, targets: $targets);
        $this->validateForms([...$body, $footer]);

        $checked = [];

        foreach ($footer->getSchema()->getComponents() as $component) {
            $form = $component instanceof ActionTrigger ? $component->getParentForm($this->applyForm) : null;

            if ($form === null) {
                $this->validateWithoutForm($component);

                continue;
            }

            if ($this->schema instanceof Closure || isset($checked[$form])) {
                continue;
            }

            if (! $this->canContainForm($body, $form)) {
                throw new LogicException("parentForm() must address a local form [{$form}].");
            }

            $checked[$form] = true;
        }
    }

    /** @param list<Component> $components */
    private function validateForms(array $components): void
    {
        foreach ($components as $component) {
            if ($component instanceof Form && $component->shouldSubmitDirectly()) {
                throw new LogicException('Only page forms can use submitDirectly().');
            }

            $this->validateForms([...$component->getSlots(), ...$component->getSchema()->getComponents()]);
        }
    }

    private function validateWithoutForm(Component $component): void
    {
        if ($component instanceof Form) {
            return;
        }

        if ($component instanceof Action && $component->shouldValidateParentForm()) {
            throw new LogicException('validateParentForm() requires a writing action inside a form.');
        }

        foreach ([...$component->getSlots(), ...$component->getSchema()->getComponents()] as $child) {
            $this->validateWithoutForm($child);
        }
    }

    /** @param list<Component> $components */
    private function canContainForm(array $components, string $target, string $prefix = ''): bool
    {
        foreach ($components as $component) {
            $key = $prefix . $component->getKey();

            if ($component instanceof Form) {
                if ($key === $target) {
                    return true;
                }

                continue;
            }

            $childPrefix = $key === $prefix ? $prefix : $key . '.';

            if (! str_starts_with($target, $childPrefix)) {
                continue;
            }

            if ($component->hasDynamicSchema() || $this->canContainForm([...$component->getSlots(), ...$component->getSchema()->getComponents()], $target, $childPrefix)) {
                return true;
            }
        }

        return false;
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

    /** @return array{props: array<string, mixed>, expressions: object, key: string, applyForm: ?string, unsavedChangesAlert?: bool, content?: array<string, mixed>} */
    public function definition(Context $context, string $name, Component $owner): array
    {
        $isLazy = $this->isLazy ?? ($this->schema instanceof Closure || Schema::from($this->schema)->getComponents() !== []);

        return [
            ...$this->presentation($context),
            'key' => $this->key ?? $name,
            'applyForm' => $this->applyForm,
            ...($this->hasUnsavedChangesAlert === null ? [] : ['unsavedChangesAlert' => $this->hasUnsavedChangesAlert]),
            ...($isLazy ? [] : ['content' => $this->prepare($context, null, $owner, $name)]),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{Context, Tree, Schema}
     */
    protected function mount(Context $context, array $arguments, Component $owner, ?string $name = null): array
    {
        $context = $context->withArguments($arguments);
        $schema = $this->resolveSchema($owner, $context);
        $schema->protectsEditorsByDefault = $context->formTargets->protectsEditorsByDefault ?? false;
        $context = $context->forSurface($name);
        $footer = $this->footerSlot($owner);
        $layout = $footer->getSchema();
        $components = $layout->getComponents();
        $actions = [];

        foreach ($components as $index => $component) {
            if (! $component instanceof ActionTrigger || ($form = $component->getParentForm($this->applyForm)) === null) {
                continue;
            }

            $actions[$form][] = $component;
            $components[$index] = app(FooterAction::class, ['form' => $form, 'action' => $component]);
        }

        $footer->schema($layout->components($components));
        $schema->components([...$schema->getComponents(), $footer]);
        $tree = new Tree($schema, $context, $context->state, primaryForm: $this->applyForm);

        // Attach to the resolved form only: the same declaration may serve other mounts.
        foreach ($actions as $key => $children) {
            $entry = $tree->find((string) $key);

            if (! $entry?->component instanceof Form) {
                throw new LogicException("parentForm() must address a local form [{$key}].");
            }

            $formSchema = $entry->component->getSchema();
            $slot = app(Slot::class, ['name' => 'modalFooter', 'owner' => $owner])->statePath('')->schema($children);
            $entry->component = (clone $entry->component)->schema($formSchema->components([...$formSchema->getComponents(), $slot]));
        }

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Form && $entry->component->shouldSubmitDirectly()) {
                throw new LogicException('Only page forms can use submitDirectly().');
            }

            if ($entry->component instanceof Field) {
                throw new LogicException('Surface fields must belong to an explicit form.');
            }
        }

        if ($this->applyForm !== null && ! $tree->find($this->applyForm)?->component instanceof Form) {
            throw new LogicException('applyUsing() must address a form in the surface schema.');
        }

        return [$context, $tree, $schema];
    }

    /**
     * @param  array<string, mixed> | null  $arguments  Opening arguments, or `null` for the initial definition.
     * @return array<string, mixed>
     */
    public function prepare(Context $context, ?array $arguments, Component $owner, string $name): array
    {
        $container = $context->getContainer();
        [$context, $tree, $schema] = $this->mount($context, $arguments ?? [], $owner, $name);
        $fill = [];

        foreach ($this->fill as $key => $values) {
            $entry = $tree->find($key);

            if (! $entry?->component instanceof Form || $entry->isHidden($context, $context->state)) {
                throw new LogicException("Surface fill() must address a visible local form [{$key}].");
            }

            // The browser applies opening bindings before mounting the modal.
            $entry->revealLazyAncestors();

            $fill[$key] = (object) array_map(
                static fn (mixed $value): array => ($value instanceof Operand ? $value : Expression::value($value))->toArray($container),
                $values,
            );
        }

        return [
            'schema' => $tree->render($context, $context->state, formFill: array_map(array_keys(...), $this->fill)),
            ...$schema->getLayoutProps($context, $owner),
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

        /** @var array{component: string, form?: ?string, method: string, state: array<string, mixed>, arguments: array<string, mixed>, updated?: list<string>, old?: array<string, mixed>} $request */
        $request = $arguments['request'];
        $request['updated'] ??= [];
        $request['old'] ??= [];
        $mount = $this->mountArguments($arguments);
        [$mounted, $tree] = $this->mount($context, $mount, $owner, $name);
        $form = $request['form'] ?? null;

        if ($form !== null && $form !== '') {
            $entry = $tree->find($form);
            abort_unless($entry?->component instanceof Form && ($request['component'] === $form || str_starts_with($request['component'], $form . '.')), 404);
        } else {
            $entry = in_array($request['method'], ['filament:refresh', 'filament:load'], true) && $form === ''
                ? null
                : $tree->formFor($request['component']);
        }

        if ($entry?->component instanceof Form) {
            abort_if($entry->isHidden($mounted, $mounted->state), 404);
            $isSubmit = $request['component'] === $entry->key && $request['method'] === 'submit';
            $isApply = $isSubmit && $entry->key === $this->applyForm;
            abort_if($isApply && ! $applying, 403, Localization::get('filament-schemas::errors.owner_write_required'));
            abort_if($applying && ! $isApply, 403, Localization::get('filament-schemas::errors.not_applying'));

            $mounted->hasDynamicSurfaceSchema = $this->schema instanceof Closure || $entry->isFromDynamicSchema()
                || $context->hasDynamicSurfaceSchema || $context->getResolvedComponent()?->isFromDynamicSchema();

            $response = $entry->component->call(
                $mounted,
                $entry->key,
                $request,
                $entry->isDisabled($mounted, $mounted->state),
                $readOnly,
                $isApply ? function (array $data, mixed $result, Closure $save) use ($context, $mount, $owner, $entry, $request): mixed {
                    $action = clone $context;
                    $action->actionForm = ['schema' => $entry->component->getSchema(), 'save' => $save, 'inputPaths' => array_keys($request['state'])];

                    return $this->applyUsing?->call($action, $mount, $owner, ['data' => $data, 'result' => $result]);
                } : null,
                isMounted: true,
                closeAfterSubmit: $this->shouldCloseAfterSubmit && $isApply,
            );

            if ($isSubmit && isset($response['submitted'])) {
                $response['completion'] = ['close' => $this->shouldCloseAfterSubmit && ($this->applyForm === null || $isApply)];
            }

            return $response;
        }

        abort_if($applying, 403);

        if ($request['method'] === 'filament:load') {
            return ['result' => $tree->load($request['component'], $mounted, $mounted->state, $request['arguments'])];
        }

        if ($request['method'] === 'filament:refresh') {
            return ['result' => $tree->refresh($request['component'], $mounted, $mounted->state, $request['arguments'])];
        }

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
