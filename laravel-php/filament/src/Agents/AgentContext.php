<?php

namespace Filament\Agents;

use Closure;
use Filament\Context;
use LogicException;

class AgentContext
{
    /** @var array<string, mixed> | Closure */
    protected array | Closure $defaultPage = [];

    /** @var list<string> | Closure */
    protected array | Closure $defaultRecord = [];

    /** @var array<string, list<string> | Closure> */
    protected array $defaultDrafts = [];

    protected bool $isTableDefault = false;

    /** @var array<string, mixed> | Closure */
    protected array | Closure $page = [];

    /** @var list<string> | Closure */
    protected array | Closure $record = [];

    /** @var array<string, list<string> | Closure> */
    protected array $drafts = [];

    /** @var array<string, list<string> | Closure> */
    protected array $editableDrafts = [];

    /** @var list<int|string> | Closure */
    protected array | Closure $selection = [];

    /** @var list<string> | Closure */
    protected array | Closure $selectionAttributes = [];

    protected ?string $table = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param array<string, mixed> | Closure $values */
    public function page(array | Closure $values): static
    {
        $this->page = $values;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getPage(Context $context): array
    {
        return $this->namedValues($context, $this->page);
    }

    /** @param array<string, mixed> | Closure $values */
    public function defaultPage(array | Closure $values): static
    {
        $this->defaultPage = $values;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getDefaultPage(Context $context): array
    {
        return $this->namedValues($context, $this->defaultPage);
    }

    /**
     * @param  array<string, mixed> | Closure  $values
     * @return array<string, mixed>
     */
    private function namedValues(Context $context, array | Closure $values): array
    {
        $values = $context->evaluate($values);

        if (! is_array($values)) {
            throw new LogicException('Agent page context needs named values.');
        }

        $named = [];

        foreach ($values as $key => $value) {
            if (! is_string($key)) {
                throw new LogicException('Agent page context needs named values.');
            }

            $named[$key] = $value;
        }

        return $named;
    }

    /** @param list<string> | Closure $attributes */
    public function record(array | Closure $attributes): static
    {
        $this->record = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getRecord(Context $context): array
    {
        return $this->fields($context, $this->record);
    }

    /** @param list<string> | Closure $attributes */
    public function defaultRecord(array | Closure $attributes): static
    {
        $this->defaultRecord = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getDefaultRecord(Context $context): array
    {
        return $this->fields($context, $this->defaultRecord);
    }

    /**
     * @param  list<int|string> | Closure  $keys
     * @param  list<string> | Closure  $attributes
     */
    public function selection(array | Closure $keys, array | Closure $attributes): static
    {
        $this->selection = $keys;
        $this->selectionAttributes = $attributes;

        return $this;
    }

    /** @return list<int|string> */
    public function getSelection(Context $context): array
    {
        $keys = $context->evaluate($this->selection);

        if (! is_array($keys) || ! array_is_list($keys)) {
            throw new LogicException('An agent selection needs a list of record keys.');
        }

        $selection = [];

        foreach ($keys as $key) {
            if (! is_string($key) && ! is_int($key)) {
                throw new LogicException('An agent selection needs record keys.');
            }

            $selection[] = $key;
        }

        return $selection;
    }

    /** @return list<string> */
    public function getSelectionAttributes(Context $context): array
    {
        return $this->fields($context, $this->selectionAttributes);
    }

    public function table(?string $key): static
    {
        $this->table = $key;
        $this->isTableDefault = false;

        return $this;
    }

    public function getTable(): ?string
    {
        return $this->table;
    }

    public function defaultTable(?string $key): static
    {
        $this->table = $key;
        $this->isTableDefault = $key !== null;

        return $this;
    }

    public function isTableDefault(): bool
    {
        return $this->isTableDefault;
    }

    /** @param list<string> | Closure $fields */
    public function draft(string $form, array | Closure $fields): static
    {
        $this->drafts[$form] = $fields;

        return $this;
    }

    /** @return array<string, list<string>> */
    public function getDrafts(Context $context): array
    {
        return array_map(fn (array | Closure $fields): array => $this->fields($context, $fields), $this->drafts);
    }

    /** @param list<string> | Closure $fields */
    public function editableDraft(string $form, array | Closure $fields): static
    {
        $this->editableDrafts[$form] = $fields;

        return $this;
    }

    /** @return array<string, list<string>> */
    public function getEditableDrafts(Context $context): array
    {
        return array_map(fn (array | Closure $fields): array => $this->fields($context, $fields), $this->editableDrafts);
    }

    /** @param list<string> | Closure $fields */
    public function defaultDraft(string $form, array | Closure $fields): static
    {
        $this->defaultDrafts[$form] = $fields;

        return $this;
    }

    /** @return array<string, list<string>> */
    public function getDefaultDrafts(Context $context): array
    {
        return array_map(fn (array | Closure $fields): array => $this->fields($context, $fields), $this->defaultDrafts);
    }

    /**
     * @param  list<string> | Closure  $fields
     * @return list<string>
     */
    private function fields(Context $context, array | Closure $fields): array
    {
        $names = $context->evaluate($fields);

        if (! is_array($names) || ! array_is_list($names)) {
            throw new LogicException('Agent context needs a list of field names.');
        }

        $fields = [];

        foreach ($names as $name) {
            if (! is_string($name)) {
                throw new LogicException('Agent context needs a list of field names.');
            }

            $fields[] = $name;
        }

        return $fields;
    }
}
