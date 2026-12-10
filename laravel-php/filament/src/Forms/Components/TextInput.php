<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use LogicException;

class TextInput extends Field
{
    protected mixed $default = '';

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $inputType = 'text';

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $prefix = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $suffix = null;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $maxLength = 0;

    /** @var array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null */
    protected array | Expression | Closure | null $datalist = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isRevealable = false;

    public function getType(): string
    {
        return 'text-input';
    }

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure || Schema::from($components)->getComponents() !== []) {
            throw new LogicException('A text input cannot contain child components. Put them in a section.');
        }

        return parent::schema($components);
    }

    /** @param string | Expression<string> | Closure $type */
    public function inputType(string | Expression | Closure $type): static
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

    /** @param string | Expression<string> | Closure | null $text */
    public function placeholder(string | Expression | Closure | null $text): static
    {
        $this->placeholder = $text;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function prefix(string | Expression | Closure | null $text): static
    {
        $this->prefix = $text;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function suffix(string | Expression | Closure | null $text): static
    {
        $this->suffix = $text;

        return $this;
    }

    /** @param int | Expression<int> | Closure $length */
    public function maxLength(int | Expression | Closure $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /** @param array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null $values */
    public function datalist(array | Expression | Closure | null $values): static
    {
        $this->datalist = $values;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function revealable(bool | Expression | Closure $condition = true): static
    {
        $this->isRevealable = $condition;

        return $this;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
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
            'tel' => [...$rules, 'regex:/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r .\/0-9]*$/D'],
            default => $rules,
        };
    }

    public function getValidationMessages(Context $context): array
    {
        return [
            ...($this->getInputType($context) === 'tel' ? ['regex' => 'The :attribute field must be a valid phone number.'] : []),
            ...parent::getValidationMessages($context),
        ];
    }

    public function getProps(Context $context): array
    {
        if ($this->inputType instanceof Expression) {
            $context->prop('type', $this->inputType, $this);
        }

        return [
            ...parent::getProps($context),
            'type' => $this->getInputType($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'prefix' => $this->evaluateText($this->prefix, $context, 'prefix'),
            'suffix' => $this->evaluateText($this->suffix, $context, 'suffix'),
            'maxLength' => max(0, $context->prop('maxLength', $this->maxLength, $this)) ?: null,
            'datalist' => array_map(strval(...), array_values($context->prop('datalist', $this->datalist, $this) ?? [])),
            'revealable' => $this->evaluateBoolean($this->isRevealable, $context, 'revealable'),
        ];
    }
}
