<?php

namespace Filament\Laravel\Forms;

use Closure;
use Filament\Laravel\Context;
use LogicException;

class TextInput extends Field
{
    /** @var string | Closure(mixed ...): string */
    protected string | Closure $inputType = 'text';

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $placeholder = null;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $prefix = null;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $suffix = null;

    /** @var int | Closure(mixed ...): int */
    protected int | Closure $maxLength = 0;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isRevealable = false;

    public function getType(): string
    {
        return 'text-input';
    }

    public function inputType(string | Closure $type): static
    {
        $this->inputType = $type;

        return $this;
    }

    public function getInputType(Context $context): string
    {
        $type = $this->evaluate($this->inputType, $context);

        if (! in_array($type, ['text', 'email', 'password', 'tel', 'url'], true)) {
            throw new LogicException("Unsupported text input type [{$type}].");
        }

        return $type;
    }

    public function email(): static
    {
        return $this->inputType('email');
    }

    public function password(): static
    {
        return $this->inputType('password');
    }

    public function tel(): static
    {
        return $this->inputType('tel');
    }

    public function url(): static
    {
        return $this->inputType('url');
    }

    public function placeholder(string | Closure | null $text): static
    {
        $this->placeholder = $text;

        return $this;
    }

    public function prefix(string | Closure | null $text): static
    {
        $this->prefix = $text;

        return $this;
    }

    public function suffix(string | Closure | null $text): static
    {
        $this->suffix = $text;

        return $this;
    }

    public function maxLength(int | Closure $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    public function revealable(bool | Closure $condition = true): static
    {
        $this->isRevealable = $condition;

        return $this;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    protected function getTypeRules(Context $context): array
    {
        return ['string'];
    }

    public function getRules(Context $context): array
    {
        $rules = parent::getRules($context);
        $length = $this->evaluate($this->maxLength, $context);

        if ($length > 0) {
            $rules[] = 'max:' . $length;
        }

        return match ($this->getInputType($context)) {
            'email' => [...$rules, 'email'],
            'url' => [...$rules, 'url:http,https'],
            'tel' => [...$rules, 'regex:/^\+?[0-9\s.\-\/()]+$/D'],
            default => $rules,
        };
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'type' => $this->getInputType($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context),
            'prefix' => $this->evaluateText($this->prefix, $context),
            'suffix' => $this->evaluateText($this->suffix, $context),
            'maxLength' => max(0, $this->evaluate($this->maxLength, $context)) ?: null,
            'revealable' => $this->evaluate($this->isRevealable, $context),
        ];
    }
}
