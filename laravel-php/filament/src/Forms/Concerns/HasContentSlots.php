<?php

namespace Filament\Forms\Concerns;

use Closure;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Slot;

trait HasContentSlots
{
    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function aboveLabel(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('aboveLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function belowLabel(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('belowLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function beforeLabel(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('beforeLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function afterLabel(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('afterLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function aboveContent(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('aboveContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function belowContent(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('belowContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function beforeContent(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('beforeContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function afterContent(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('afterContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function aboveErrorMessage(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('aboveErrorMessage', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure | null $components */
    public function belowErrorMessage(array | Schema | Component | string | Closure | null $components): static
    {
        return $this->contentSlot('belowErrorMessage', $components);
    }

    /** @param list<Component | string> | Schema | Component | string | Closure(mixed ...): (list<Component | string> | Schema | Component | string | null) | null $components */
    protected function contentSlot(string $name, array | Schema | Component | string | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this])
            ->key("@{$name}")
            ->statePath('')
            ->smallActionTriggers()
            ->schema($components instanceof Closure
                ? fn (Context $context): Schema => static::toContentSchema($this->evaluate($components, $context->forComponent($this)))
                : static::toContentSchema($components));

        return $this;
    }

    /** @param list<Component | string> | Schema | Component | string | null $components */
    protected static function toContentSchema(array | Schema | Component | string | null $components): Schema
    {
        if ($components instanceof Schema) {
            return $components;
        }

        return Schema::make()->components(array_map(
            static fn (Component | string $component): Component => is_string($component) ? Text::make($component) : $component,
            is_array($components) ? $components : ($components === null ? [] : [$components]),
        ));
    }
}
