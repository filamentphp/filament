<?php

namespace Filament;

use Filament\Forms\Components\Form;
use Filament\Forms\State;
use Filament\Schema\Components\Component;
use Filament\Schema\Tree;
use Illuminate\Support\Str;
use InvalidArgumentException;

class Page
{
    protected ?string $title = null;

    /** @var list<Component> | Schema */
    protected array | Schema $schema = [];

    /** @var list<Color> */
    protected array $colors = [];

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

    /** @param list<Component> | Schema $components */
    public function schema(array | Schema $components): static
    {
        $this->schema = Schema::from($components);

        return $this;
    }

    public function getSchema(): Schema
    {
        return Schema::from($this->schema);
    }

    public function colors(Color ...$colors): static
    {
        $names = array_map(static fn (Color $color): string => $color->jsonSerialize(), $colors);
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException('Duplicate color registration.');
        }

        $this->colors = array_values($colors);

        return $this;
    }

    public function validate(): void
    {
        Schema::validate($this->getSchema());
    }

    /**
     * @param  array{component: string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return array<string, mixed>
     */
    public function call(Context $context, array $request): array
    {
        $context = clone $context;
        $context->colorNames = array_map(static fn (Color $color): string => $color->jsonSerialize(), $this->colors);
        $state = new State;
        $tree = new Tree($this->getSchema(), $context, $state);

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Form && ($request['component'] === $entry->key || str_starts_with($request['component'], $entry->key . '.'))) {
                abort_if($entry->isHidden($context, $state), 404);

                return $entry->component->call($context, $entry->key, $request, $entry->isDisabled($context, $state));
            }
        }

        $entry = $tree->find($request['component']);
        $method = $entry?->component->getMethods()[$request['method']] ?? null;

        if ($entry === null || $method === null || $entry->isHidden($context, $state)) {
            abort(404);
        }

        abort_if($method->isWriting() && $entry->isDisabled($context, $state), 403, 'This component is disabled.');

        $here = $entry->context($context, $state);

        if ($method->isWriting()) {
            $here = $here->writingSubjects();
        }

        return ['result' => $method->call($here, $request['arguments'], $entry->component)];
    }

    /** @return array{title: string, methodsUrl: string, schema: list<array<string, mixed>>, schemaColumns?: int, colors?: list<array{name: string, format: string, shades?: list<int>}>} */
    public function getProps(Context $context, string $url): array
    {
        $context = clone $context;
        $context->colorNames = array_map(static fn (Color $color): string => $color->jsonSerialize(), $this->colors);
        $schema = $this->getSchema();

        return [
            'title' => $this->getTitle(),
            'methodsUrl' => $url,
            'schema' => Schema::render($schema, $context),
            ...($schema->getColumns() === 1 ? [] : ['schemaColumns' => $schema->getColumns()]),
        ] + ($this->colors !== [] ? ['colors' => array_map(static fn (Color $color): array => $color->registration(), $this->colors)] : []);
    }
}
