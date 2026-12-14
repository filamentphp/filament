<?php

namespace Filament;

use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Tree;
use Illuminate\Support\Str;

class Page
{
    protected ?string $title = null;

    /** @var list<Component> | Schema */
    protected array | Schema $schema = [];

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

    public function validate(): void
    {
        Schema::validate($this->getSchema());
    }

    /**
     * @param  array{component: string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, wireState?: array<array-key, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return array<string, mixed>
     */
    public function call(Context $context, array $request): array
    {
        $state = new FormState;
        $tree = new Tree($this->getSchema(), $context, $state);

        // Prefer an exact form key. A dotted field key can also start with a sibling form's key.
        $form = null;

        foreach ($tree->entries as $entry) {
            if (! $entry->component instanceof Form) {
                continue;
            }

            if ($request['component'] === $entry->key) {
                $form = $entry;

                break;
            }

            if ($form === null && str_starts_with($request['component'], $entry->key . '.')) {
                $form = $entry;
            }
        }

        if ($form?->component instanceof Form) {
            abort_if($form->isHidden($context, $state), 404);

            return $form->component->call($context, $form->key, $request, $form->isDisabled($context, $state));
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

    /** @return array{title: string, methodsUrl: string, schema: list<array<string, mixed>>, schemaLayout?: array{columns?: array<string, int>, gap?: string}} */
    public function getProps(Context $context, string $url): array
    {
        $schema = $this->getSchema();

        return [
            'title' => $this->getTitle(),
            'methodsUrl' => $url,
            'schema' => Schema::render($schema, $context),
            ...$schema->getLayoutProps(),
        ];
    }
}
