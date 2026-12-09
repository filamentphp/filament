<?php

namespace Filament\Laravel;

use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\State;
use Filament\Laravel\Forms\Tree;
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

    /**
     * @param  array{component: string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return array<string, mixed>
     */
    public function call(Context $context, array $request): array
    {
        $state = new State;
        $tree = new Tree($this->getSchema(), $context, $state);

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Form && ($request['component'] === $entry->key || str_starts_with($request['component'], $entry->key . '.'))) {
                abort_if($entry->isHidden($context, $state), 404);
                abort_if($entry->isDisabled($context, $state), 403, 'This component is disabled.');

                return $entry->component->call($context, $entry->key, $request);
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
            $here = $here->writingRecords();
        }

        return ['result' => $method->call($here, $request['arguments'], $entry->component)];
    }

    /** @return array{title: string, methodsUrl: string, schema: list<array<string, mixed>>} */
    public function getProps(Context $context, string $url): array
    {
        return [
            'title' => $this->getTitle(),
            'methodsUrl' => $url,
            'schema' => Schema::render($this->getSchema(), $context),
        ];
    }
}
