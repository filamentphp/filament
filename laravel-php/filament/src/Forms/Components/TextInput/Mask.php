<?php

namespace Filament\Forms\Components\TextInput;

use JsonSerializable;

/** A dynamic mask that the frontend registers by name, which works out the pattern from what the user types. */
class Mask implements JsonSerializable
{
    /** @var array<string, mixed> */
    protected array $arguments = [];

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    /** Groups whole digits and limits decimals, such as `1,234.56`. The frontend uses `.` decimals, 2 of them, and groups with `.` when the decimal separator is `,`, or `,` otherwise, unless you set them. */
    public static function money(?string $decimalSeparator = null, ?string $thousandsSeparator = null, ?int $precision = null): static
    {
        return static::make('money')->arguments(array_filter([
            'decimalSeparator' => $decimalSeparator,
            'thousandsSeparator' => $thousandsSeparator,
            'precision' => $precision,
        ], static fn (mixed $argument): bool => $argument !== null));
    }

    /** @param array<string, mixed> $arguments JSON values the frontend passes to the registered mask. */
    public function arguments(array $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed> */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /** @return array{name: string, arguments?: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            ...($this->arguments === [] ? [] : ['arguments' => $this->arguments]),
        ];
    }
}
