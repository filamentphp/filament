<?php

namespace Filament\Testing;

use Closure;
use Filament\Actions\Testing\TestsActions;
use Filament\Localization;
use Filament\Tables\Testing\TestsTables;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\Assert;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Orchestra\Testbench\TestCase as Testbench;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @phpstan-type TableAction array{component:string, key?:string, selection?:?string, ...<string, mixed>}
 * @phpstan-type Node array{type:string, key?:string, hidden?:bool, hiddenWhen?:array<string,mixed>, lazyLoaded?:array{target?:string, fields?:list<string>}, expressions?:array<string,array<string,mixed>>, props:array<string,mixed>, schema?:list<array<string,mixed>>, surfaces?:array<string,array<string,mixed>>}
 */
class TestPage
{
    use TestsActions;
    use TestsTables;

    /** @var TestResponse<Response> */
    public TestResponse $response;

    protected string $methodsUrl;

    /** @var array<string, string> */
    protected array $translations = [];

    /** @var array<string, string> */
    protected array $pluralLocales = [];

    /** @var list<Node> */
    protected array $schema = [];

    /** @var array<string, Node> */
    protected array $forms = [];

    /** @var array<string, array<string, mixed>> */
    protected array $changes = [];

    /** @var array<string, array<string, string|list<string>>> */
    protected array $errors = [];

    protected ?int $failedStatus = null;

    public function __construct(
        protected TestCase | Testbench $test,
        protected string $url,
    ) {
        $this->response = $test->get($url, ['X-Inertia' => 'true']);

        if ($this->response->status() === 409 && $this->response->headers->has('X-Inertia-Location')) {
            $this->response = $test->get($url);
        }

        if (! $this->response->isOk()) {
            $this->failOnServerError();

            return;
        }

        /** @var array{localization: array{locale: string, translations: array<string, string>, pluralLocales?: array<string, string>}, page: array{methodsUrl:string, schema:list<Node>, header?:list<Node>, headingSchema?:list<Node>, subheadingSchema?:list<Node>, headerActions?:list<Node>, footer?:list<Node>}} $props */
        $props = $this->response->headers->has('X-Inertia')
            ? $this->response->json('props')
            : AssertableInertia::fromTestResponse($this->response)->toArray()['props'];
        $localization = $props['localization'];
        $this->pluralLocales = ($localization['pluralLocales'] ?? []) + array_fill_keys(array_keys($localization['translations']), $localization['locale']);
        $this->translations = $localization['translations'] + Localization::getBrowserDefaults();
        $page = $props['page'];
        $this->methodsUrl = $page['methodsUrl'];
        $this->loadSchema([
            ...($page['header'] ?? []),
            ...($page['headingSchema'] ?? []),
            ...($page['subheadingSchema'] ?? []),
            ...($page['headerActions'] ?? []),
            ...$page['schema'],
            ...($page['footer'] ?? []),
        ]);
    }

    /** @param list<Node> $schema */
    protected function loadSchema(array $schema): void
    {
        $this->schema = $schema;
        $this->tableKey = null;
        $this->tableSelections = [];
        $this->forms = [];
        $this->changes = [];
        $this->errors = [];

        foreach ($this->components($this->schema, []) as $component) {
            if ($component['type'] === 'form' && ! ($component['hidden'] ?? false) && isset($component['key'], $component['props']['state'])) {
                $this->forms[$component['key']] = $component;
            }
        }
    }

    public function assertOk(): static
    {
        $this->response->assertOk();

        return $this;
    }

    public function assertRedirect(?string $url = null): static
    {
        if ($this->actionRedirect !== null) {
            if ($url !== null) {
                Assert::assertSame(url($url), url($this->actionRedirect));
            } else {
                Assert::assertNotEmpty($this->actionRedirect);
            }

            return $this;
        }

        $this->response->assertRedirect($url);

        return $this;
    }

    public function assertSchemaExists(string $name): static
    {
        Assert::assertArrayHasKey($name, $this->forms, "Form [{$name}] not found.");

        return $this;
    }

    protected function formKey(?string $form): string
    {
        // The browser keeps an unconfirmed draft after a failed request, so later steps would test the wrong state.
        if ($this->failedStatus !== null) {
            Assert::fail("The last form request failed with HTTP {$this->failedStatus}.");
        }

        $form ??= $this->mountedAction['applyForm'] ?? null;

        if ($form === null) {
            if (count($this->forms) !== 1) {
                Assert::fail('Expected a single form. Specify the form key if the page has several.');
            }
            $form = array_keys($this->forms)[0];
        }

        if (! isset($this->forms[$form])) {
            Assert::fail("Form [{$form}] not found.");
        }

        return $form;
    }

    /** @return array<string, mixed> */
    protected function state(string $form): array
    {
        /** @var array<string, mixed> */
        return $this->forms[$form]['props']['state'];
    }

    /**
     * @param  list<Node>  $schema
     * @param  array<string, mixed>  $state
     * @return iterable<Node>
     */
    protected function components(array $schema, array $state, bool $hidden = false, bool $stopAtTables = false): iterable
    {
        foreach ($schema as $component) {
            if ($stopAtTables && $component['type'] === 'table') {
                continue;
            }

            $component['hidden'] = $hidden || ($component['hidden'] ?? false) || (isset($component['hiddenWhen']) && RenderedExpression::resolve($component['hiddenWhen'], $state) === true);

            foreach ($component['expressions'] ?? [] as $name => $expression) {
                $component['props'][$name] = RenderedExpression::resolve($expression, $state);
            }
            yield $component;

            if ($component['type'] !== 'form') {
                /** @var list<Node> $children */
                $children = $component['schema'] ?? [];
                yield from $this->components($children, $state, $component['hidden'], $stopAtTables);
            }
        }
    }

    /** @return iterable<Node> */
    protected function nodes(string $form): iterable
    {
        /** @var list<Node> $children */
        $children = $this->forms[$form]['schema'] ?? [];

        return $this->components($children, $this->shown($form));
    }

    /**
     * The browser retains unsent edits, but expressions only see rendered fields.
     *
     * @return array<string, mixed>
     */
    protected function shown(string $form): array
    {
        /** @var list<Node> $children */
        $children = $this->forms[$form]['schema'] ?? [];

        return $this->shownValues($children, $this->state($form));
    }

    /**
     * @param  list<Node>  $schema
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    protected function shownValues(array $schema, array $values): array
    {
        $shown = [];

        foreach ($this->fieldNames($schema) as $name) {
            if (array_key_exists($name, $values)) {
                $shown[$name] = $values[$name];
            }
        }

        return $shown;
    }

    /**
     * @param  list<Node>  $schema
     * @return iterable<string>
     */
    protected function fieldNames(array $schema): iterable
    {
        foreach ($schema as $node) {
            if ($node['hidden'] ?? false) {
                continue;
            }

            if (($node['lazyLoaded']['target'] ?? null) === 'schema') {
                yield from $node['lazyLoaded']['fields'] ?? [];
            }

            /** @var list<Node> $children */
            $children = $node['schema'] ?? [];
            /** @var array{name?:string, itemIdentity?:string} $props */
            $props = $node['props'];

            if (isset($props['name'])) {
                yield $props['name'];

                if (isset($props['itemIdentity'])) {
                    foreach ($children as $child) {
                        /** @var string|null $item */
                        $item = $child['props']['item'] ?? null;

                        if ($item !== null) {
                            yield "{$props['name']}.{$item}.{$props['itemIdentity']}";
                        }
                    }
                }
            }

            yield from $this->fieldNames($children);
        }
    }

    /**
     * Translate positions only under repeaters, never in ordinary numeric paths.
     *
     * @param  Node  $form
     */
    protected function path(string $path, array $form): string
    {
        /** @var array<string, mixed> $state */
        $state = $form['props']['state'];
        /** @var list<Node> $children */
        $children = $form['schema'] ?? [];
        $parts = explode('.', $path);
        $prefix = '';

        foreach ($parts as $index => $part) {
            if (ctype_digit($part) && is_array($state[$prefix] ?? null)) {
                foreach ($this->components($children, $state) as $node) {
                    if ($node['type'] === 'repeater' && ($node['props']['name'] ?? null) === $prefix) {
                        $item = $state[$prefix][(int) $part] ?? null;

                        if (! is_string($item)) {
                            return '';
                        }
                        $parts[$index] = $item;

                        break;
                    }
                }
            }
            $prefix = implode('.', array_slice($parts, 0, $index + 1));
        }

        return $prefix;
    }

    /**
     * A field lookup may fall back to a hidden field's own name, which can't prove a field is absent.
     *
     * @return Node|null
     */
    protected function find(string $key, ?string $form, bool $field = false, bool $byOwnName = true): ?array
    {
        if (! isset($this->methodsUrl)) {
            $this->response->assertOk();
        }

        if (! $field && $form === null) {
            foreach ($this->components($this->schema, []) as $component) {
                if (($component['key'] ?? null) === $key) {
                    return $component;
                }
            }

            if ($this->forms === []) {
                return null;
            }
        }

        $form = $this->formKey($form);
        $path = $this->path($key, $this->forms[$form]);

        if ($path === '') {
            return null;
        }

        $hidden = [];
        $byName = [];
        // Keys ignore layouts' state paths, so a hidden `brief.summary` may only have the key `summary`.
        $ownName = $byOwnName && str_contains($path, '.') && $path === $key ? '.' . substr($path, strrpos($path, '.') + 1) : null;

        foreach ($this->nodes($form) as $component) {
            $name = $component['props']['name'] ?? null;
            $id = $component['key'] ?? null;

            // A server-hidden field renders without props, so only its key identifies it.
            if ($field && $name === null && ! (($component['hidden'] ?? false) && $component['props'] === [])) {
                continue;
            }

            if ($name === $path || $id === "{$form}.{$path}" || $id === $key) {
                return $component;
            }

            // Keyed layouts add their keys before the field's name.
            if ($field && $name === null && is_string($id) && str_starts_with($id, "{$form}.")) {
                if (str_ends_with($id, ".{$path}")) {
                    $hidden[] = $component;
                } elseif ($ownName !== null && str_ends_with($id, $ownName)) {
                    $byName[] = $component;
                }
            }
        }

        if (count($hidden) > 1) {
            Assert::fail("Several hidden fields match [{$key}]. Prefix it with the key of its layout.");
        }

        if ($hidden === [] && count($byName) > 1) {
            Assert::fail("Several hidden fields match [{$key}]. Give its layout a `key()`.");
        }
        $hidden = $hidden ?: $byName;

        return $hidden[0] ?? null;
    }

    /** @return Node */
    protected function component(string $key, ?string $form, bool $field = false): array
    {
        return $this->find($key, $form, $field) ?? Assert::fail("Component [{$key}] not found.");
    }

    public function assertSchemaComponentExists(string $key, ?string $schema = null, ?Closure $checkComponentUsing = null): static
    {
        $component = $this->find($key, $schema);
        Assert::assertNotNull($component, "Component [{$key}] not found.");

        if ($checkComponentUsing) {
            Assert::assertTrue($checkComponentUsing($component['props']), "Component [{$key}] failed the check.");
        }

        return $this;
    }

    public function assertSchemaComponentDoesNotExist(string $key, ?string $schema = null): static
    {
        Assert::assertNull($this->find($key, $schema), "Unexpected component [{$key}].");

        return $this;
    }

    public function assertSchemaComponentVisible(string $key, ?string $schema = null): static
    {
        Assert::assertFalse($this->component($key, $schema)['hidden'] ?? false, "Component [{$key}] is hidden.");

        return $this;
    }

    public function assertSchemaComponentHidden(string $key, ?string $schema = null): static
    {
        Assert::assertTrue($this->component($key, $schema)['hidden'] ?? false, "Component [{$key}] is visible.");

        return $this;
    }

    public function assertFormFieldExists(string $key, string | Closure | null $form = null, ?Closure $checkFieldUsing = null): static
    {
        if ($form instanceof Closure) {
            $checkFieldUsing = $form;
            $form = null;
        }
        $field = $this->find($key, $form, true);
        Assert::assertNotNull($field, "Field [{$key}] not found.");

        if ($checkFieldUsing) {
            Assert::assertTrue($checkFieldUsing($field['props']), "Field [{$key}] failed the check.");
        }

        return $this;
    }

    public function assertFormFieldDoesNotExist(string $key, ?string $form = null): static
    {
        Assert::assertNull($this->find($key, $form, true, byOwnName: false), "Unexpected field [{$key}].");

        return $this;
    }

    public function assertFormFieldVisible(string $key, ?string $form = null): static
    {
        Assert::assertFalse($this->component($key, $form, true)['hidden'] ?? false, "Field [{$key}] is hidden.");

        return $this;
    }

    public function assertFormFieldHidden(string $key, ?string $form = null): static
    {
        Assert::assertTrue($this->component($key, $form, true)['hidden'] ?? false, "Field [{$key}] is visible.");

        return $this;
    }

    public function assertFormFieldDisabled(string $key, ?string $form = null): static
    {
        Assert::assertTrue($this->component($key, $form, true)['props']['disabled'] ?? null, "Field [{$key}] is not disabled.");

        return $this;
    }

    public function assertFormFieldEnabled(string $key, ?string $form = null): static
    {
        Assert::assertFalse($this->component($key, $form, true)['props']['disabled'] ?? null, "Field [{$key}] is not enabled.");

        return $this;
    }

    public function assertFormFieldReadOnly(string $key, ?string $form = null): static
    {
        Assert::assertTrue($this->component($key, $form, true)['props']['readOnly'] ?? false, "Field [{$key}] is not read-only.");

        return $this;
    }

    protected function value(string $key, ?string $schema): mixed
    {
        $component = $this->component($key, $schema);
        $props = $component['props'];

        if (is_string($props['name'] ?? null)) {
            $state = $this->state($this->formKey($schema));
            Assert::assertArrayHasKey($props['name'], $state);

            return $state[$props['name']];
        }

        if (isset($props['items']) && is_array($props['items']) && $component['type'] === 'text-entry') {
            $values = array_column($props['items'], 'text');

            return count($values) === 1 ? $values[0] : $values;
        }
        Assert::assertArrayHasKey('state', $props, "Component [{$key}] has no state.");

        return $props['state'];
    }

    public function assertSchemaComponentStateSet(string $key, mixed $state, ?string $schema = null): static
    {
        Assert::assertSame($state, $this->value($key, $schema), "Unexpected state for [{$key}].");

        return $this;
    }

    public function assertSchemaComponentStateNotSet(string $key, mixed $state, ?string $schema = null): static
    {
        Assert::assertNotSame($state, $this->value($key, $schema), "Unexpected state for [{$key}].");

        return $this;
    }

    /** @param array<string, mixed>|Closure $state */
    public function assertSchemaStateSet(array | Closure $state, ?string $schema = null): static
    {
        if ($state instanceof Closure) {
            $state = $state($this->state($this->formKey($schema)));
        }

        if (is_array($state)) {
            foreach ($state as $key => $value) {
                $this->assertSchemaComponentStateSet((string) $key, $value, $schema);
            }
        }

        return $this;
    }

    /** @param array<string, mixed>|Closure $state */
    public function fillForm(array | Closure $state, ?string $form = null): static
    {
        $form = $this->formKey($form);

        if ($state instanceof Closure) {
            $state = $state($this->state($form));
        }
        Assert::assertIsArray($state);

        foreach ($state as $key => $value) {
            $key = (string) $key;
            $field = $this->editableField($key, $form);
            Assert::assertNotContains($field['type'], ['hidden', 'repeater', 'file-upload'], "Cannot fill [{$key}] directly.");
            $name = $field['props']['name'] ?? null;
            Assert::assertIsString($name);
            $old = $this->state($form)[$name] ?? null;

            if ($old === $value) {
                continue;
            }

            if (array_key_exists($name, $this->changes[$form] ?? [])) {
                $old = $this->changes[$form][$name];
                unset($this->changes[$form][$name]);
            }

            if ($old !== $value) {
                $this->changes[$form][$name] = $old;
            }
            $values = $this->state($form);
            $values[$name] = $value;
            $this->forms[$form]['props']['state'] = $values;

            if (isset($field['props']['live']) && ! ($this->forms[$form]['props']['submitDirectly'] ?? false) && ! empty($this->changes[$form])) {
                $this->call($form, $form, 'afterStateUpdated');

                if (! $this->response->isOk()) {
                    break;
                }
            }
        }

        return $this;
    }

    /** @return Node */
    protected function editableField(string $key, string $form): array
    {
        $field = $this->component($key, $form, true);
        Assert::assertFalse($field['hidden'] ?? false, "Field [{$key}] is hidden.");
        Assert::assertFalse($field['props']['disabled'] ?? null, "Field [{$key}] is disabled.");
        Assert::assertFalse($field['props']['readOnly'] ?? false, "Field [{$key}] is read-only.");

        return $field;
    }

    public function addRepeaterItem(string $key, ?string $form = null): static
    {
        return $this->editRepeater($key, null, $this->formKey($form));
    }

    public function removeRepeaterItem(string $key, int $index, ?string $form = null): static
    {
        return $this->editRepeater($key, $index, $this->formKey($form));
    }

    protected function editRepeater(string $key, ?int $index, string $form): static
    {
        $field = $this->editableField($key, $form);
        Assert::assertSame('repeater', $field['type'], "[{$key}] is not a repeater.");
        $name = $field['props']['name'] ?? null;
        Assert::assertIsString($name);
        $items = $this->state($form)[$name] ?? [];
        Assert::assertIsArray($items);
        $arguments = [];

        if ($index === null) {
            Assert::assertTrue($field['props']['addable'] ?? false, "Cannot add to [{$key}].");
            Assert::assertLessThan($field['props']['maxItems'] ?? PHP_INT_MAX, count($items), "[{$key}] is full.");
        } else {
            Assert::assertArrayHasKey($index, $items, "Repeater [{$key}] has no item at position [{$index}].");
            $arguments['item'] = $items[$index];
            /** @var list<Node> $children */
            $children = $field['schema'] ?? [];
            $rows = array_values(array_filter($children, static fn (array $row): bool => ($row['props']['item'] ?? null) === $arguments['item']));

            foreach ($this->components($rows, $this->shown($form)) as $row) {
                Assert::assertNotFalse($row['props']['deletable'] ?? null, "Item [{$index}] cannot be deleted.");

                break;
            }
        }
        $this->call($form, $field['key'] ?? $key, $index === null ? 'add' : 'delete', $arguments);

        if ($this->response->isOk()) {
            $updated = $this->state($form)[$name];
            Assert::assertIsArray($updated);
            Assert::assertCount(count($items) + ($index === null ? 1 : -1), $updated, "Repeater [{$key}] did not change.");
        }

        return $this;
    }

    public function submitForm(?string $form = null): static
    {
        $form = $this->formKey($form);

        if ($form === ($this->mountedAction['applyForm'] ?? null)) {
            return $this->callMountedAction();
        }

        $this->resetActionResult();
        unset($this->errors[$form]);

        if (! ($this->forms[$form]['props']['submitDirectly'] ?? false)) {
            $this->call($form, $form, 'submit');

            return $this;
        }

        $state = $this->state($form);
        $data = [];

        foreach ($this->nodes($form) as $field) {
            $name = $field['props']['name'] ?? null;

            if (is_string($name) && ! ($field['hidden'] ?? false) && ! ($field['props']['disabled'] ?? false)) {
                $data[$name] = $state[$name] ?? null;

                if (($field['props']['type'] ?? null) === 'password') {
                    $state[$name] = null;
                }
            }
        }
        $this->forms[$form]['props']['state'] = $state;
        unset($this->changes[$form]);
        $this->response = $this->test->json('POST', $this->methodsUrl, $data, [
            'X-Filament-Form' => rawurlencode($form),
            'X-Inertia' => 'true',
            'Accept' => 'text/html',
            'Referer' => $this->url,
        ]);
        $this->failOnServerError();

        if (! $this->response->isRedirect()) {
            return $this;
        }

        // Laravel restores JSON session error bags when the session starts again.
        if (! session()->isStarted()) {
            session()->start();
        }
        $errors = session('errors');
        /** @var array<string, list<string>> $messages */
        $messages = $errors instanceof ViewErrorBag ? $errors->getBag('default')->getMessages() : [];
        $this->errors[$form] = $messages;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  TableAction|null  $table
     * @return array<string, mixed>|null
     */
    protected function call(?string $form, string $component, string $method, array $arguments = [], string $mode = 'write', ?array $table = null): ?array
    {
        $this->actionRedirect = null;
        $old = $form === null ? [] : ($this->changes[$form] ?? []);

        if ($method === 'submit' && $form !== null && ($this->forms[$form]['props']['requiresRequestId'] ?? false)) {
            $arguments['requestId'] = bin2hex(random_bytes(16));
        }

        $request = [
            'component' => $component,
            'method' => $method,
            'arguments' => (object) $arguments,
            'state' => (object) ($form === null ? [] : $this->state($form)),
        ];

        if ($table !== null) {
            $request['table'] = $table;
        }

        if ($form !== null && $mode === 'write') {
            $request['updated'] = array_keys($old);
            $request['old'] = (object) $old;

            if (isset($this->forms[$form]['props']['editBaseline'])) {
                $request['editBaseline'] = $this->forms[$form]['props']['editBaseline'];
            }
        }

        if ($this->mountedAction !== null) {
            $result = $this->callInModal($request, $mode);
        } else {
            if ($form !== null && $component !== $form) {
                $request['form'] = $form;
            }

            $this->response = $this->test->postJson($this->methodsUrl, $request);
            $this->failOnServerError();
            $result = $this->response->isOk() ? $this->response->json() : null;
        }

        if (! $this->response->isOk()) {
            $this->failedStatus = $this->response->status();

            return null;
        }

        Assert::assertIsArray($result);
        Assert::assertArrayHasKey('result', $result);

        /** @var array<string, mixed> $result */
        if ($form !== null && $mode === 'write') {
            // Completion refreshes this table with the selection the action leaves behind.
            if (isset($table['selection']) && is_array(data_get($result, $method === 'applySurface' ? 'result.result.bulkResults' : 'result.bulkResults'))) {
                unset($this->tableSelections[$form][$table['component']]);
            }

            $this->applyResponse($form, $method, $result);
        }

        if ($table !== null && ! isset($table['selection']) && $mode === 'write' && in_array($method, ['action', 'applySurface'], true) && ! isset($result['schema'])) {
            $action = $method === 'applySurface' ? $result['result'] : $result;

            if (is_array($action) && array_key_exists('result', $action) && empty($action['errors']) && empty($action['formErrors']) && ! isset($action['conflict']) && in_array($action['outcome'] ?? 'success', ['success', 'partialSuccess'], true)) {
                $this->refreshTableRecords($table);
            }
        }

        return $result;
    }

    protected function failOnServerError(): void
    {
        if (! $this->response->isServerError()) {
            return;
        }

        $exception = $this->response->exception;

        Assert::fail("The request failed with HTTP {$this->response->status()}" . ($exception instanceof Throwable ? ': ' . $exception::class . ': ' . $exception->getMessage() : '.'));
    }

    /** @param array<string, mixed> $result */
    protected function applyResponse(string $form, string $method, array $result): void
    {
        /** @var array{errors?:array<string,string|list<string>>, formErrors?:list<string>, submitted?:array{state:array<string,mixed>,schema:list<Node>,editBaseline?:string}, state?:array<string,mixed>,schema?:list<Node>,nodes?:array<string,Node>,editBaseline?:string} $result */
        $current = &$this->forms[$form];
        $this->changes[$form] = [];

        if ($method === 'submit' && (isset($result['submitted']) || ! empty($result['errors']) || ! empty($result['formErrors']))) {
            $this->errors[$form] = $result['errors'] ?? [];

            if (! empty($result['formErrors'])) {
                $this->errors[$form][''] = $result['formErrors'];
            }
        }

        if (isset($result['submitted'])) {
            $current['props']['state'] = $result['submitted']['state'];
            $current['schema'] = $result['submitted']['schema'];
            $current['props']['editBaseline'] = $result['submitted']['editBaseline'] ?? null;
            $this->refreshFormTables($form);

            return;
        }

        $this->merge($form, $result['state'] ?? []);

        if (isset($result['editBaseline'])) {
            $current['props']['editBaseline'] = $result['editBaseline'];
        }

        if (isset($result['schema'])) {
            $current['schema'] = $result['schema'];
            $this->refreshFormTables($form);
        } elseif (isset($result['nodes'])) {
            /** @var list<Node> $children */
            $children = $current['schema'] ?? [];
            $current['schema'] = $this->replaceNodes($children, $result['nodes']);
            $this->refreshFormTables($form, $result['nodes']);
        }
    }

    /**
     * A response may only return the new item order, so drop the values and errors of removed items.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function merge(string $form, array $changes): void
    {
        $state = $this->state($form);
        $merged = array_replace($state, $changes);
        $errors = $this->errors[$form] ?? null;

        foreach ($changes as $name => $value) {
            if (! is_array($state[$name] ?? null)) {
                continue;
            }

            foreach ($state[$name] as $item) {
                if (is_string($item) && (! is_array($value) || ! in_array($item, $value, true))) {
                    $kept = static fn (string $path): bool => ! str_starts_with($path, "{$name}.{$item}.");
                    $merged = array_filter($merged, $kept, ARRAY_FILTER_USE_KEY);
                    $errors = $errors === null ? null : array_filter($errors, $kept, ARRAY_FILTER_USE_KEY);
                }
            }
        }
        $this->forms[$form]['props']['state'] = $merged;

        if ($errors !== null) {
            $this->errors[$form] = $errors;
        }
    }

    /**
     * @param  list<Node>  $schema
     * @param  array<string, Node>  $nodes
     * @return list<Node>
     */
    protected function replaceNodes(array $schema, array $nodes): array
    {
        foreach ($schema as $index => $component) {
            if (isset($component['key'], $nodes[$component['key']])) {
                $schema[$index] = $nodes[$component['key']];
            } elseif (isset($component['schema'])) {
                /** @var list<Node> $children */
                $children = $component['schema'];
                $schema[$index]['schema'] = $this->replaceNodes($children, $nodes);
            }
        }

        return $schema;
    }

    /** @param array<int|string, string|list<string>> $keys */
    public function assertHasFormErrors(array $keys = [], ?string $form = null): static
    {
        return $this->checkErrors($keys, $this->formKey($form), true);
    }

    /** @param array<int|string, string|list<string>> $keys */
    public function assertHasNoFormErrors(array $keys = [], ?string $form = null): static
    {
        return $this->checkErrors($keys, $this->formKey($form), false);
    }

    /** @param array<int|string, string|list<string>> $keys */
    protected function checkErrors(array $keys, string $form, bool $expected): static
    {
        Assert::assertArrayHasKey($form, $this->errors, "Form [{$form}] has not been submitted.");

        return $this->assertErrors($keys, $this->errors[$form], $expected, $this->forms[$form]);
    }

    /**
     * @param  array<int|string, string|list<string>>  $keys
     * @param  array<string, string|list<string>>  $errors
     * @param  Node|null  $form
     */
    protected function assertErrors(array $keys, array $errors, bool $expected, ?array $form): static
    {
        if ($keys === []) {
            $target = isset($form['key']) ? "Form [{$form['key']}]" : 'Action';
            Assert::assertSame($expected, $errors !== [], "{$target} errors: " . json_encode($errors));
        }

        foreach ($keys as $key => $messages) {
            if (is_int($key)) {
                Assert::assertIsString($messages);
                $key = $messages;
                $messages = [];
            }
            $path = $form === null ? $key : $this->path($key, $form);
            Assert::assertNotSame('', $path, "Invalid field position [{$key}].");

            if ($messages === []) {
                Assert::assertSame($expected, isset($errors[$path]), "Unexpected validation result for [{$key}]. Errors: " . json_encode($errors));
            }

            foreach ((array) $messages as $message) {
                Assert::assertSame($expected, in_array($message, (array) ($errors[$path] ?? []), true), "Unexpected validation result for [{$key}]: {$message}");
            }
        }

        return $this;
    }
}
