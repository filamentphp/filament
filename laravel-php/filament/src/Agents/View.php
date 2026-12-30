<?php

namespace Filament\Agents;

use LogicException;

class View
{
    /** @var array<string, list<string>> */
    protected array $inputs = [];

    public function __construct(
        protected string $name,
        protected bool $isResult = false,
    ) {
        if (blank($name) || is_numeric($name)) {
            throw new LogicException('Give the agent view a non-numeric name.');
        }
    }

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public static function result(string $name): static
    {
        return app(static::class, ['name' => $name, 'isResult' => true]);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isResult(): bool
    {
        return $this->isResult;
    }

    /** @param list<string> $options */
    public function input(string $name, array $options = []): static
    {
        if (blank($name) || is_numeric($name)) {
            throw new LogicException('Give the agent view input a non-numeric name.');
        }

        $this->inputs[$name] = $options;

        return $this;
    }

    /** @return array<string, list<string>> */
    public function getInputs(): array
    {
        return $this->inputs;
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     *
     * @phpstan-assert-if-true =array<string, string> $inputs
     *
     * @internal
     */
    public function accepts(array $inputs): bool
    {
        if (count($inputs) !== count($this->inputs)) {
            return false;
        }

        foreach ($this->inputs as $name => $options) {
            $value = $inputs[$name] ?? null;

            if (! is_string($value) || strlen($value) > 8000 || ($options && ! in_array($value, $options, true))) {
                return false;
            }
        }

        return true;
    }
}
