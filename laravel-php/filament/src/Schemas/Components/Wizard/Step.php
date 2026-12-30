<?php

namespace Filament\Schemas\Components\Wizard;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Concerns\HasIcon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

class Step extends Component
{
    use EntanglesStateWithSingularRelationship;
    use HasIcon;

    /** @var string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $label = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $description = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $completedIcon = null;

    protected ?Closure $beforeValidation = null;

    protected ?Closure $afterValidation = null;

    public function __construct(
        protected string $title,
    ) {
        $this->label($title);
    }

    public static function make(string $label): static
    {
        return app(static::class, ['title' => $label]);
    }

    public function getType(): string
    {
        return 'wizard-step';
    }

    public function getKey(): ?string
    {
        $slug = Str::slug(Str::transliterate($this->title, strict: true));
        $path = $this->getStatePath();

        return parent::getKey() ?? $slug . '::' . (filled($path) ? "{$path}::wizard-step" : 'wizard-step');
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public function label(string | Htmlable | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $description */
    public function description(string | Expression | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    public function completedIcon(string | BackedEnum | Expression | Closure | null $icon): static
    {
        $this->completedIcon = $icon;

        return $this;
    }

    public function beforeValidation(?Closure $callback): static
    {
        $this->beforeValidation = $callback;

        return $this;
    }

    public function afterValidation(?Closure $callback): static
    {
        $this->afterValidation = $callback;

        return $this;
    }

    public function callBeforeValidation(Context $context): void
    {
        $this->evaluate($this->beforeValidation, $context);
    }

    public function callAfterValidation(Context $context): void
    {
        $this->evaluate($this->afterValidation, $context);
    }

    public function getProps(Context $context): array
    {
        $label = $context->prop('label', $this->label, $this);
        $completedIcon = $context->prop('completedIcon', $this->completedIcon, $this);

        return [
            'label' => $label instanceof Htmlable ? (Html::content($label)['plain'] ?? '') : ($label ?? $this->title),
            ...($this->isLabelHidden === false ? [] : ['hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel')]),
            ...($this->description === null ? [] : ['description' => $context->prop('description', $this->description, $this)]),
            ...$this->getIconProps($context, $this),
            ...($this->completedIcon === null ? [] : ['completedIcon' => $this->normalizeIcon($completedIcon)]),
        ];
    }
}
