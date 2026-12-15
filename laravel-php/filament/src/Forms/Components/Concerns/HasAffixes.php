<?php

namespace Filament\Forms\Components\Concerns;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Slot;
use Illuminate\Support\Arr;
use LogicException;

trait HasAffixes
{
    /** @var array<string, list<Action | Closure>> */
    protected array $affixActions = [];

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $prefixLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $suffixLabel = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $prefixIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $suffixIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $prefixIconColor = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $suffixIconColor = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isPrefixInline = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSuffixInline = false;

    /**
     * @param  string | Expression<string> | Closure | null  $label
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function prefix(string | Expression | Closure | null $label, bool | Expression | Closure $isInline = false): static
    {
        $this->prefixLabel = $label;
        $this->inlinePrefix($isInline);

        return $this;
    }

    /**
     * @param  string | Expression<string> | Closure | null  $label
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function suffix(string | Expression | Closure | null $label, bool | Expression | Closure $isInline = false): static
    {
        $this->suffixLabel = $label;
        $this->inlineSuffix($isInline);

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $isInline */
    public function prefixAction(Action | Closure $action, bool | Expression | Closure $isInline = false): static
    {
        return $this->prefixActions([$action], $isInline);
    }

    /**
     * @param  list<Action | Closure>  $actions
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function prefixActions(array $actions, bool | Expression | Closure $isInline = false): static
    {
        $this->addAffixActions('prefixActions', $actions);
        $this->inlinePrefix($isInline);

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $isInline */
    public function suffixAction(Action | Closure $action, bool | Expression | Closure $isInline = false): static
    {
        return $this->suffixActions([$action], $isInline);
    }

    /**
     * @param  list<Action | Closure>  $actions
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function suffixActions(array $actions, bool | Expression | Closure $isInline = false): static
    {
        $this->addAffixActions('suffixActions', $actions);
        $this->inlineSuffix($isInline);

        return $this;
    }

    /** @param list<Action | Closure> $actions */
    protected function addAffixActions(string $name, array $actions): void
    {
        if ($actions === []) {
            return;
        }

        $this->affixActions[$name] = [...($this->affixActions[$name] ?? []), ...$actions];
        $this->slots[$name] ??= app(Slot::class, ['name' => $name, 'owner' => $this])
            ->key($this->getActionSlotKey($name))
            ->smallActionTriggers()
            ->statePath('')
            ->schema(function (Context $context) use ($name): array {
                $resolved = [];
                $context = $context->forComponent($this);

                foreach ($this->affixActions[$name] as $action) {
                    foreach (Arr::wrap($this->evaluate($action, $context)) as $item) {
                        $resolved[] = $item;
                    }
                }

                return $resolved;
            });
    }

    /** @param bool | Expression<bool> | Closure $isInline */
    public function inlinePrefix(bool | Expression | Closure $isInline = true): static
    {
        $this->isPrefixInline = $isInline;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $isInline */
    public function inlineSuffix(bool | Expression | Closure $isInline = true): static
    {
        $this->isSuffixInline = $isInline;

        return $this;
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $icon
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function prefixIcon(string | BackedEnum | Expression | Closure | null $icon, bool | Expression | Closure $isInline = false): static
    {
        $this->prefixIcon = $icon;
        $this->inlinePrefix($isInline);

        return $this;
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $icon
     * @param  bool | Expression<bool> | Closure  $isInline
     */
    public function suffixIcon(string | BackedEnum | Expression | Closure | null $icon, bool | Expression | Closure $isInline = false): static
    {
        $this->suffixIcon = $icon;
        $this->inlineSuffix($isInline);

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function prefixIconColor(string | BackedEnum | Expression | Closure | null $color = null): static
    {
        $this->prefixIconColor = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function suffixIconColor(string | BackedEnum | Expression | Closure | null $color = null): static
    {
        $this->suffixIconColor = $color;

        return $this;
    }

    /** @return array{prefix: ?string, suffix: ?string, prefixIcon: ?string, suffixIcon: ?string, prefixIconColor: string, suffixIconColor: string, inlinePrefix: bool, inlineSuffix: bool} */
    protected function getAffixProps(Context $context): array
    {
        return [
            'prefix' => $this->evaluateText($this->prefixLabel, $context, 'prefix'),
            'suffix' => $this->evaluateText($this->suffixLabel, $context, 'suffix'),
            'prefixIcon' => $this->evaluateAffixName($this->prefixIcon, $context, 'prefixIcon'),
            'suffixIcon' => $this->evaluateAffixName($this->suffixIcon, $context, 'suffixIcon'),
            'prefixIconColor' => $this->evaluateAffixColor($this->prefixIconColor, $context, 'prefixIconColor'),
            'suffixIconColor' => $this->evaluateAffixColor($this->suffixIconColor, $context, 'suffixIconColor'),
            'inlinePrefix' => $this->evaluateBoolean($this->isPrefixInline, $context, 'inlinePrefix'),
            'inlineSuffix' => $this->evaluateBoolean($this->isSuffixInline, $context, 'inlineSuffix'),
        ];
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $value */
    private function evaluateAffixName(string | BackedEnum | Expression | Closure | null $value, Context $context, string $name): ?string
    {
        $result = $context->prop($name, $value, $this);

        if ($result instanceof BackedEnum) {
            $result = $result->value;
        }

        if ($result !== null && ! is_string($result)) {
            throw new LogicException('An affix icon must be a string or a string-backed enum.');
        }

        return $result === '' ? null : $result;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $value */
    private function evaluateAffixColor(string | BackedEnum | Expression | Closure | null $value, Context $context, string $name): string
    {
        return Color::resolveName($context->prop($name, $value instanceof Expression ? $value->orIfNull('gray') : $value, $this) ?? 'gray', 'affix icon');
    }
}
