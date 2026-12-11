<?php

namespace Filament;

use InvalidArgumentException;
use JsonSerializable;

/** A typed color choice whose values are defined by the application's stylesheet. */
class Color implements JsonSerializable
{
    /** @param list<int> $shades */
    protected function __construct(
        protected string $name,
        protected string $format,
        protected array $shades = [],
    ) {
        if (! preg_match('/^[a-z][a-z0-9-]*$/D', $name)) {
            throw new InvalidArgumentException('Invalid color name: ' . $name);
        }
    }

    public static function single(string $name): self
    {
        return new self($name, 'single');
    }

    public static function pair(string $name): self
    {
        return new self($name, 'pair');
    }

    public static function palette(string $name, int ...$shades): self
    {
        if ($shades === [] || count(array_unique($shades)) !== count($shades)) {
            throw new InvalidArgumentException('A palette needs distinct shades.');
        }

        foreach ($shades as $shade) {
            if ($shade < 0 || $shade > 1000) {
                throw new InvalidArgumentException('Palette shades must be integers from 0 to 1000.');
            }
        }

        return new self($name, 'palette', array_values($shades));
    }

    public function jsonSerialize(): string
    {
        return $this->name;
    }

    /** @return array{name: string, format: string, shades?: list<int>} */
    public function registration(): array
    {
        return ['name' => $this->name, 'format' => $this->format]
            + ($this->format === 'palette' ? ['shades' => $this->shades] : []);
    }
}
