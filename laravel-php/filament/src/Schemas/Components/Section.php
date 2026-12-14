<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schemas\HeadingLevel;
use LogicException;

class Section extends Component
{
    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $description = null;

    /** @var HeadingLevel | Expression<HeadingLevel | string> | Closure(mixed ...): HeadingLevel */
    protected HeadingLevel | Expression | Closure $headingLevel = HeadingLevel::H2;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isAside = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCollapsible = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCollapsed = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $collapsePersistenceKey = null;

    /** @param string | Expression<string> | Closure $heading */
    public function __construct(protected string | Expression | Closure $heading = '') {}

    /** @param string | Expression<string> | Closure $heading */
    public static function make(string | Expression | Closure $heading = ''): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Expression<string> | Closure $heading */
    public function heading(string | Expression | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $description */
    public function description(string | Expression | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    /** @param HeadingLevel | Expression<HeadingLevel | string> | Closure $level */
    public function headingLevel(HeadingLevel | Expression | Closure $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function aside(bool | Expression | Closure $condition = true): static
    {
        $this->isAside = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function collapsible(bool | Expression | Closure $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function collapsed(bool | Expression | Closure $condition = true): static
    {
        $this->isCollapsed = $condition;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $key */
    public function collapsePersistenceKey(string | Expression | Closure | null $key): static
    {
        $this->collapsePersistenceKey = $key;

        return $this;
    }

    public function getType(): string
    {
        return 'section';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    /** @param list<Component> | Schema | Closure $components */
    public function header(array | Schema | Closure $components): static
    {
        return $this->slot('header', $components);
    }

    /** @param list<Component> | Schema | Closure $components */
    public function footer(array | Schema | Closure $components): static
    {
        return $this->slot('footer', $components);
    }

    public function getProps(Context $context): array
    {
        $description = $context->prop('description', $this->description, $this);
        $headingLevel = $context->prop('headingLevel', $this->headingLevel, $this);
        $headingLevel = $headingLevel instanceof HeadingLevel ? $headingLevel->value : $headingLevel;

        if (HeadingLevel::tryFrom($headingLevel) === null) {
            throw new LogicException("Unsupported section heading level [{$headingLevel}].");
        }

        $props = [
            'heading' => $context->prop('heading', $this->heading, $this),
            'description' => $description === '' ? null : $description,
        ];

        if ($this->headingLevel !== HeadingLevel::H2) {
            $props['headingLevel'] = $headingLevel;
        }

        if ($this->isAside !== false) {
            $props['aside'] = $this->evaluateBoolean($this->isAside, $context, 'aside');
        }

        if ($this->isCollapsible !== false) {
            $props['collapsible'] = $this->evaluateBoolean($this->isCollapsible, $context, 'collapsible');
        }

        if ($this->isCollapsed !== false) {
            $props['collapsed'] = $this->evaluateBoolean($this->isCollapsed, $context, 'collapsed');
        }

        if ($this->collapsePersistenceKey !== null) {
            $props['collapsePersistenceKey'] = $context->prop('collapsePersistenceKey', $this->collapsePersistenceKey, $this);
        }

        return $props;
    }
}
