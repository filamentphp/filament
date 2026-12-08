<?php

namespace Filament\Laravel\Forms;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Schema\Component;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationRuleParser;
use LogicException;

class Form extends Component
{
    use Concerns\HasItemLimit;

    public const DEFAULT_MAX_ITEMS = 500;

    public const MAX_HOOKED_CHANGES = 100;

    /** @var Closure(mixed ...): (array<string, mixed> | null) | null */
    protected ?Closure $fillUsing = null;

    /** @var Closure(mixed ...): void | null */
    protected ?Closure $submitUsing = null;

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $submitLabel = 'Save';

    public function __construct(string $key)
    {
        $this->key = $key;
    }

    public static function make(string $key): static
    {
        return app(static::class, ['key' => $key]);
    }

    public function getType(): string
    {
        return 'form';
    }

    public function schema(array | Closure $components): static
    {
        if ($components instanceof Closure) {
            throw new LogicException('A form schema must be fixed. Put dynamic components in a section.');
        }

        return parent::schema($components);
    }

    public function fillUsing(Closure $callback): static
    {
        $this->fillUsing = $callback;

        return $this;
    }

    public function submitUsing(Closure $callback): static
    {
        $this->submitUsing = $callback;

        return $this;
    }

    /** @param string | Expression<string> | Closure $label */
    public function submitLabel(string | Expression | Closure $label): static
    {
        $this->submitLabel = $label;

        return $this;
    }

    protected function tree(Context $context, State $state, string $key, bool $isDisabled = false, bool $isBrowserInput = false): Tree
    {
        return new Tree($this->getSchema(), $context, $state, $key, $isDisabled, $this->getMaxItems($context), $isBrowserInput);
    }

    /** @return array{props: array{state: object, submitLabel: string}, schema: list<array<string, mixed>>} */
    public function render(Context $context, string $key, bool $isDisabled = false): array
    {
        $state = $this->initialState($context, $key);
        $tree = $this->tree($context, $state, $key, $isDisabled);
        $label = $this->evaluate($this->submitLabel, $context->at(clone $state)
            ->withExpressionValues(fn (string $path): mixed => $tree->expressionValue($context, $state, $path)));

        return [
            'props' => ['state' => (object) $tree->flat($context, $state), 'submitLabel' => $label],
            'schema' => $tree->render($context, $state),
        ];
    }

    protected function initialState(Context $context, string $key): State
    {
        $filled = $this->fillUsing === null ? [] : ($this->evaluate($this->fillUsing, $context->at(new State)) ?? []);
        $state = new State;
        $this->complete($context, $state, $key, $filled, true);

        return $state;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $defaults
     */
    protected function complete(Context $context, State $state, string $key, array $source = [], bool $convert = false, bool $isBrowserInput = false, array &$defaults = []): void
    {
        $filled = [];
        $filledItems = [];
        $itemSources = new State;
        for ($pass = 0; $pass < 32; $pass++) {
            $tree = $this->tree($context, $state, $key, isBrowserInput: $isBrowserInput);
            $missing = [];
            $seen = [];

            foreach ($tree->fields() as $entry) {
                $fromFill = false;
                foreach ($filledItems as $parent) {
                    if (str_starts_with($entry->path, $parent . '.')) {
                        $fromFill = true;

                        break;
                    }
                }
                $filling = $convert || $fromFill;
                if (($filling ? isset($filled[$entry->path]) : $state->has($entry->path)) || isset($seen[$entry->path])) {
                    continue;
                }

                $seen[$entry->path] = true;
                // Place source values first, so defaults can read later filled fields.
                if ($fromFill) {
                    $has = $itemSources->has($entry->path);
                    $value = $itemSources->get($entry->path);
                } elseif ($convert) {
                    $has = Arr::has($source, $entry->path);
                    $value = Arr::get($source, $entry->path);
                } else {
                    $has = array_key_exists($entry->path, $source);
                    $value = $source[$entry->path] ?? null;
                }

                if ($has) {
                    $state->set($entry->path, $value);
                }

                $missing[] = [$entry, $has, $value, $filling];
            }

            if ($missing === []) {
                return;
            }

            foreach ($missing as [$entry, $has, $value, $filling]) {
                /** @var Field $field */
                $field = $entry->component;
                $here = $entry->context($context, $state);
                $value = $has
                    ? ($filling ? $field->fillValue($here, $value) : ($field->getItemSchema() === null ? $value : Items::browser($value)))
                    : (array_key_exists($entry->path, $defaults) ? $defaults[$entry->path] : ($defaults[$entry->path] = $field->getDefault($here)));
                $filled[$entry->path] = true;
                if (($filling || ! $has) && $field->getItemSchema() !== null) {
                    $filledItems[] = $entry->path;
                    $items = Items::keyed($value);
                    $itemSources->set($entry->path, $items);
                    $value = array_fill_keys(array_keys($items), []);
                }
                $state->set($entry->path, $value);
            }
        }

        throw new LogicException("The components of form [{$key}] kept changing as their values filled in.");
    }

    /** @return list<string> */
    protected function lockedPaths(Tree $tree, Context $context, State $state): array
    {
        $locked = [];

        foreach ($tree->fields() as $entry) {
            $path = $entry->path;
            $locked[$path] = ($locked[$path] ?? true) && ($entry->isServerHidden($context, $state) || $entry->isDisabled($context, $state));
        }

        return array_keys(array_filter($locked));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $defaults
     */
    protected function browserState(Context $context, string $key, array $input, ?State &$initial, bool $isBrowserInput, array &$defaults): State
    {
        $locked = [];
        $previousPaths = [];
        $browser = new State;
        $this->complete($context, $browser, $key, $input, isBrowserInput: $isBrowserInput, defaults: $defaults);

        for ($pass = 0; $pass < 32; $pass++) {
            $state = clone $browser;
            foreach ($locked as $path => $value) {
                $state->set($path, $value);
            }
            $this->complete($context, $state, $key, isBrowserInput: $isBrowserInput, defaults: $defaults);
            $tree = $this->tree($context, $state, $key);
            $paths = $this->lockedPaths($tree, $context, $state);

            if ($paths === $previousPaths) {
                return $state;
            }

            $initial ??= $this->initialState($context, $key);
            $locked = [];
            $previousPaths = $paths;

            foreach ($tree->fields() as $entry) {
                if (! in_array($entry->path, $paths, true) || array_key_exists($entry->path, $locked)) {
                    continue;
                }

                foreach (array_keys($locked) as $parent) {
                    if (str_starts_with($entry->path, $parent . '.')) {
                        continue 2;
                    }
                }

                /** @var Field $field */
                $field = $entry->component;
                if ($initial->has($entry->path)) {
                    $locked[$entry->path] = $initial->get($entry->path);
                } else {
                    if (! array_key_exists($entry->path, $defaults)) {
                        $defaults[$entry->path] = $field->getDefault($entry->context($context, $state));
                    }
                    $locked[$entry->path] = $defaults[$entry->path];
                }
            }
        }

        if ($isBrowserInput) {
            throw ValidationException::withMessages(['state' => "The form's protected values could not be resolved."]);
        }

        throw new LogicException("The protected fields of form [{$key}] kept changing.");
    }

    /**
     * @param  array{component: string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return array<string, mixed>
     */
    public function call(Context $context, string $key, array $request): array
    {
        $initial = null;
        $defaults = [];
        $state = $this->browserState($context, $key, $request['state'], $initial, true, $defaults);
        $tree = $this->tree($context, $state, $key);
        $entry = $tree->find($request['component']);
        $method = $entry?->component->getMethods()[$request['method']] ?? null;
        $isForm = $request['component'] === $key;

        abort_unless($isForm ? in_array($request['method'], ['submit', 'afterStateUpdated'], true) : $method !== null, 404);

        if (! $isForm) {
            if ($entry === null || $method === null || $entry->isHidden($context, $state)) {
                abort(404);
            }

            if (! $method->isWriting()) {
                return ['result' => $method->call($entry->context($context, $state), $request['arguments'], $entry->component)];
            }

            abort_if($entry->isDisabled($context, $state), 403, 'This component is disabled.');
        }

        $before = clone $state;
        $updated = array_values(array_unique(array_reverse($request['updated'])));
        $updated = array_reverse($updated);
        $updated = array_values(array_filter($updated, static fn (string $path): bool => count(array_filter($tree->fields(), static fn (ResolvedComponent $field): bool => $field->path === $path)) > 0));
        $hooked = 0;

        foreach ($updated as $path) {
            foreach ($tree->fields() as $field) {
                if ($field->path !== $path) {
                    continue;
                }

                foreach ([...$field->ancestors, $field] as $ancestor) {
                    if ($ancestor->component->getAfterStateUpdated() !== null) {
                        $hooked++;

                        continue 3;
                    }
                }
            }
        }

        if ($hooked > static::MAX_HOOKED_CHANGES) {
            throw ValidationException::withMessages(['updated' => 'Too many fields changed at once.']);
        }

        foreach ($updated as $path) {
            $resolved = $this->tree($context, $state, $key);

            foreach ($resolved->fields() as $field) {
                if ($field->path !== $path || $field->isHidden($context, $state) || $field->isDisabled($context, $state)) {
                    continue;
                }

                if ($hook = $field->component->getAfterStateUpdated()) {
                    /** @var Field $component */
                    $component = $field->component;
                    $old = isset($request['old'][$path]) ? $component->toBrowser($field->context($context, $state), $request['old'][$path]) : null;
                    $component->evaluate($hook, $field->context($context, $state, true, $old));
                }
            }
        }

        $result = null;
        $methodChangedState = false;

        if ($method !== null) {
            $entry = $this->tree($context, $state, $key)->find($request['component']);
            $method = $entry?->component->getMethods()[$request['method']] ?? null;
            if ($entry === null || $method === null || $entry->isHidden($context, $state)) {
                abort(404);
            }
            abort_if($entry->isDisabled($context, $state), 403, 'This component is disabled.');
            $beforeMethod = $state->all();
            $result = $method->call($entry->context($context, $state, true), $request['arguments'], $entry->component);
            $afterMethod = new Tree($this->getSchema(), $context, $state, $key, maxItems: PHP_INT_MAX);
            if ($afterMethod->getItemCount() > $this->getMaxItems($context)) {
                $state = new State($beforeMethod);
            }
            $methodChangedState = $state->all() !== $beforeMethod;
        }

        $this->bubble($context, $state, $key, $updated, $methodChangedState ? $request['component'] : null);
        $this->complete($context, $state, $key, defaults: $defaults);

        // Hooks and methods cannot overwrite protected values or introduce unknown paths.
        $afterTree = $this->tree($context, $state, $key);
        $state = $this->browserState($context, $key, $afterTree->flat($context, $state, true), $initial, false, $defaults);
        $afterTree = $this->tree($context, $state, $key);
        $locked = $this->lockedPaths($afterTree, $context, $state);
        $browserState = clone $state;

        foreach ($afterTree->fields() as $field) {
            if (in_array($field->path, $locked, true)) {
                continue;
            }

            $changed = $state->get($field->path) !== $before->get($field->path);

            if (! $changed && ! array_key_exists($field->path, $request['state'])) {
                continue;
            }

            /** @var Field $component */
            $component = $field->component;
            if ($component->getItemSchema() !== null) {
                continue;
            }
            $value = $component->toBrowser($field->context($context, $state), $state->get($field->path));
            $browserState->set($field->path, $value);

            // Validate browser input as received; only server writes need representation conversion.
            if ($changed) {
                $state->set($field->path, $value);
            }
        }

        $afterTree = $this->tree($context, $browserState, $key);
        $response = ['result' => $result];
        $changes = [];

        foreach ($afterTree->flat($context, $browserState) as $path => $value) {
            if (! array_key_exists($path, $request['state']) || ($value !== $request['state'][$path] && ! in_array($path, $locked, true))) {
                $changes[$path] = $value;
            }
        }

        if ($changes !== []) {
            $response['state'] = (object) $changes;
        }

        if ($isForm && $request['method'] === 'submit') {
            $errors = $this->handleSubmit($context, $state, $key);

            if ($errors === []) {
                $rendered = $this->render($context, $key);
                $response['submitted'] = ['state' => $rendered['props']['state'], 'schema' => $rendered['schema']];

                return $response;
            }

            $response['errors'] = (object) $errors;
        }

        return [...$response, ...$this->renderAfter($context, $browserState, $key, $updated, $method !== null ? $request['component'] : null)];
    }

    /** @param list<string> $updated */
    protected function bubble(Context $context, State $state, string $key, array $updated, ?string $methodKey): void
    {
        $ran = [];
        $limit = null;

        for ($runs = 0; ; $runs++) {
            $tree = $this->tree($context, $state, $key);
            $chains = [];

            foreach ($updated as $path) {
                $start = 0;

                foreach ($tree->fields() as $field) {
                    if ($field->path === $path && ! $field->isHidden($context, $state) && ! $field->isDisabled($context, $state)) {
                        $chains[$path . ':' . $start++] = $field->ancestors;
                    }
                }
            }

            if ($methodKey !== null && ($entry = $tree->find($methodKey))) {
                $chains['method'] = [...$entry->ancestors, $entry];
            }

            $pending = [];

            foreach ($chains as $change => $chain) {
                $chain = array_values(array_filter($chain, static fn (ResolvedComponent $entry): bool => $entry->component->getAfterStateUpdated() !== null));

                foreach ($chain as $level => $entry) {
                    $identity = $change . ':' . $level;

                    if (! isset($ran[$identity])) {
                        $pending[$entry->location]['entry'] = $entry;
                        $pending[$entry->location]['identities'][] = $identity;
                    }
                }
            }

            if ($pending === []) {
                return;
            }

            $limit ??= count($pending) + 32;

            if ($runs >= $limit) {
                throw new LogicException("The components of form [{$key}] kept changing as their hooks ran.");
            }

            uasort($pending, static fn (array $first, array $second): int => count($second['entry']->ancestors) <=> count($first['entry']->ancestors));
            $next = reset($pending);

            foreach ($next['identities'] as $identity) {
                $ran[$identity] = true;
            }

            $entry = $next['entry'];

            if (! $entry->isHidden($context, $state) && ! $entry->isDisabled($context, $state) && ($hook = $entry->component->getAfterStateUpdated())) {
                $entry->component->evaluate($hook, $entry->context($context, $state, true));
            }
        }
    }

    /** @return array<string, string> */
    protected function handleSubmit(Context $context, State $state, string $key): array
    {
        $tree = $this->tree($context, $state, $key);
        $locked = $this->lockedPaths($tree, $context, $state);
        $values = new State;
        $errors = [];
        $submitted = [];
        $validationValues = new State;
        $fields = [];
        $skipped = [];
        $excluded = [];

        foreach ($tree->fields() as $entry) {
            /** @var Field $field */
            $field = $entry->component;
            $here = $entry->context($context, $state);
            $hidden = $entry->isHidden($context, $state);
            $disabled = $entry->isDisabled($context, $state);
            $submitHidden = ! $hidden;
            $submitDisabled = ! $disabled;
            foreach ([...$entry->ancestors, $entry] as $ancestor) {
                if ($ancestor->component instanceof Field) {
                    $submitHidden = $submitHidden || $ancestor->component->isSubmittedWhenHidden($ancestor->context($context, $state));
                    $submitDisabled = $submitDisabled || $ancestor->component->isSubmittedWhenDisabled($ancestor->context($context, $state));
                }
            }

            foreach ($skipped as $parent) {
                if (str_starts_with($entry->path, $parent . '.')) {
                    continue 2;
                }
            }

            if (! $submitHidden || ! $submitDisabled) {
                $validationValues->set($entry->path, $state->get($entry->path));
                $skipped[] = $entry->path;

                continue;
            }

            $value = $field->toSubmitted($here, $state->get($entry->path));
            $validationValues->set($entry->path, $value);
            $fields[] = [$entry, $value];
        }

        foreach ($fields as [$entry, $value]) {
            /** @var Field $field */
            $field = $entry->component;
            $here = $entry->context($context, $state);

            if (! in_array($entry->path, $locked, true)) {
                $data = $validationValues->all();
                Arr::set($data, $entry->path, $value);
                $validator = Validator::make($data, [$entry->path => ['bail', ...$field->getRules($here)]], $field->getValidationMessages($here), [$entry->path => $field->getValidationAttribute($here)]);

                // Let Laravel expand conditional rules before moving exclusions ahead of required/type checks.
                $exclusions = [];
                $rules = [];

                foreach (Arr::wrap($validator->getRules()[$entry->path]) as $rule) {
                    if (is_string($rule) && in_array(ValidationRuleParser::parse($rule)[0], ['Exclude', 'ExcludeIf', 'ExcludeUnless', 'ExcludeWith', 'ExcludeWithout'], true)) {
                        $exclusions[] = $rule;
                    } else {
                        $rules[] = $rule;
                    }
                }

                if ($exclusions !== []) {
                    $validator->setRules([$entry->path => [...$exclusions, ...$rules]]);
                }

                if ($validator->fails()) {
                    $errors[$entry->path] = $validator->errors()->first($entry->path);

                    continue;
                }

                if (! Arr::has($validator->validated(), $entry->path)) {
                    $excluded[] = $entry->path;

                    continue;
                }
            }

            if ($field->isSubmitted($here)) {
                $submitted[] = [$entry, $value];
            } else {
                $excluded[] = $entry->path;
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $collections = [];
        foreach ($submitted as [$entry, $value]) {
            foreach ($excluded as $parent) {
                if (str_starts_with($entry->path, $parent . '.')) {
                    continue 2;
                }
            }
            /** @var Field $field */
            $field = $entry->component;
            if ($field->getItemSchema() !== null) {
                $values->set($entry->path, array_fill_keys(array_keys(Items::keyed($value)), []));
                $collections[] = $entry;
            } else {
                $values->set($entry->path, $field->submitValue($entry->context($context, $state), $value));
            }
        }

        foreach (array_reverse($collections) as $entry) {
            /** @var Field $field */
            $field = $entry->component;
            $values->set($entry->path, $field->submitValue($entry->context($context, $state), array_values(Items::keyed($values->get($entry->path)))));
        }

        try {
            if ($this->submitUsing !== null) {
                $this->evaluate($this->submitUsing, $context->at($values), ['data' => $values->all()]);
            }
        } catch (ValidationException $exception) {
            $messages = $exception->validator->errors();

            foreach ($messages->keys() as $path) {
                $errors[$path] = $messages->first($path);
            }

            return $errors;
        }

        return [];
    }

    /**
     * @param  list<string>  $updated
     * @return array<string, mixed>
     */
    protected function renderAfter(Context $context, State $state, string $key, array $updated, ?string $methodKey): array
    {
        if ($updated === [] && $methodKey === null) {
            return [];
        }

        $tree = $this->tree($context, $state, $key);
        $targets = [];
        $full = $methodKey !== null;
        $methodEntry = $methodKey === null ? null : $tree->find($methodKey);
        if ($methodEntry?->component instanceof Field && $methodEntry->component->getItemSchema() !== null) {
            $full = false;
            $targets[$methodEntry->key] = $methodEntry;
        }

        foreach ($tree->fields() as $entry) {
            if (! in_array($entry->path, $updated, true)) {
                continue;
            }

            /** @var Field $field */
            $field = $entry->component;
            $keys = $field->getRenderKeys($entry->context($context, $state));
            $full = $full || $keys === [];

            foreach ($keys as $target) {
                $relativeParent = substr($entry->parentKey, strlen($key) + 1);
                $target = $tree->find($key . '.' . State::relative($relativeParent, $target));

                if ($target === null) {
                    $full = true;
                } else {
                    $targets[$target->key] = $target;
                }
            }
        }

        if ($full || $targets === []) {
            return ['schema' => $tree->render($context, $state)];
        }

        $nodes = [];

        foreach ($targets as $target) {
            $nodes[$target->key] = $tree->renderNode($target, $context, $state);
        }

        return ['nodes' => (object) $nodes];
    }
}
