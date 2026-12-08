<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;

class Section extends Component
{
    /** @var string | Closure(Context): string | null */
    protected string | Closure | null $description = null;

    /** @param string | Closure(Context): string $heading */
    public function __construct(protected string | Closure $heading) {}

    /** @param string | Closure(Context): string $heading */
    public static function make(string | Closure $heading): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Closure(Context): string $heading */
    public function heading(string | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param string | Closure(Context): string | null $description */
    public function description(string | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getType(): string
    {
        return 'section';
    }

    public function getProps(Context $context): array
    {
        $description = $this->description instanceof Closure ? ($this->description)($context) : $this->description;

        return [
            'heading' => $this->heading instanceof Closure ? ($this->heading)($context) : $this->heading,
            'description' => $description === '' ? null : $description,
        ];
    }
}
