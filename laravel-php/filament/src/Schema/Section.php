<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;

class Section extends Component
{
    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $description = null;

    public function __construct(protected string | Closure $heading) {}

    public static function make(string | Closure $heading): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    public function heading(string | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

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
        $description = $this->evaluate($this->description, $context);

        return [
            'heading' => $this->evaluate($this->heading, $context),
            'description' => $description === '' ? null : $description,
        ];
    }
}
