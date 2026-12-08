<?php

namespace Filament\Laravel;

use Filament\Laravel\Schema\Component;
use Illuminate\Support\Str;

class Page
{
    protected ?string $title = null;

    /** @var list<Component> */
    protected array $schema = [];

    public function __construct(protected ?string $slug = null) {}

    public static function make(?string $slug = null): static
    {
        return app(static::class, ['slug' => $slug]);
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title ?? $this->getSlug();
    }

    public function getSlug(): string
    {
        return $this->slug ?? Str::kebab(class_basename(static::class));
    }

    /** @param list<Component> $components */
    public function schema(array $components): static
    {
        $this->schema = $components;

        return $this;
    }

    /** @return list<Component> */
    public function getSchema(): array
    {
        return $this->schema;
    }

    public function validate(): void
    {
        Schema::validate($this->getSchema());
    }

    /** @return array{title: string, methodsUrl: string, schema: list<array<string, mixed>>} */
    public function getProps(Context $context, string $url): array
    {
        return [
            'title' => $this->getTitle(),
            'methodsUrl' => $url . '/methods',
            'schema' => Schema::render($this->getSchema(), $context),
        ];
    }
}
