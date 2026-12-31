<?php

namespace Filament\Tables\Columns\Layout;

use Closure;
use Filament\Context;
use Filament\Resources\Record;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Concerns\HasLayout;
use Filament\Tables\Table;

abstract class Component
{
    use HasLayout;

    /** @var list<Column | Component> */
    protected array $components = [];

    protected bool $isCollapsible = false;

    protected bool | Closure $isCollapsed = true;

    /** @var list<array<string, scalar | null> | Closure> */
    protected array $extraAttributes = [];

    public function __clone(): void
    {
        $this->components = array_map(static fn (Column | Component $component) => clone $component, $this->components);
    }

    /** @param list<Column | Component> $schema */
    public function schema(array $schema): static
    {
        return $this->components($schema);
    }

    /** @param list<Column | Component> $components */
    public function components(array $components): static
    {
        $this->components = $components;

        return $this;
    }

    /** @return list<Column | Component> */
    public function getComponents(): array
    {
        return $this->components;
    }

    public function collapsible(bool $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    public function collapsed(bool | Closure $condition = true): static
    {
        $this->isCollapsed = $condition;

        return $this->collapsible();
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraAttributes = [];
        }

        $this->extraAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, mixed> */
    public function render(Context $context, Table $table, Record $record, ?object $rowLoop): array
    {
        $parameters = $this->layoutParameters($table, $record, $rowLoop);
        $attributes = $table->getLayoutAttributes($this->extraAttributes, $context, $parameters);

        return [
            ...$this->getLayoutProps($context, $table, $record, $rowLoop),
            ...$this->getProps($context, $table, $parameters),
            ...$attributes !== [] ? ['extraAttributes' => $attributes] : [],
            ...$this->isCollapsible ? ['collapsed' => $context->evaluateBoolean($this->isCollapsed, $table, parameters: $parameters)] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    abstract protected function getProps(Context $context, Table $table, array $parameters): array;
}
