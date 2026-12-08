<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;

class Section extends Component
{
    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $description = null;

    /** @param string | Expression<string> | Closure $heading */
    public function __construct(protected string | Expression | Closure $heading) {}

    /** @param string | Expression<string> | Closure $heading */
    public static function make(string | Expression | Closure $heading): static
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

    public function getType(): string
    {
        return 'section';
    }

    public function getProps(Context $context): array
    {
        $description = $context->prop('description', $this->description, $this);

        return [
            'heading' => $context->prop('heading', $this->heading, $this),
            'description' => $description === '' ? null : $description,
        ];
    }
}
