<?php

namespace Filament;

use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Http\UploadRequest;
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
     * @param  UploadRequest | array{component: string, form?: ?string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return ($request is UploadRequest ? Upload : array<string, mixed>)
     */
    public function call(Context $context, array | UploadRequest $request): array | Upload
    {
        $state = new FormState;
        $tree = new Tree($this->getSchema(), $context, $state);
        $component = $request instanceof UploadRequest ? $request->component : $request['component'];
        $form = $request instanceof UploadRequest ? $request->form : ($request['form'] ?? null);

        // Dotted keys can share a prefix across forms. Resolve only the requested form.
        if ($form !== null && $form !== '') {
            $entry = $tree->find($form);
            abort_unless($entry?->component instanceof Form && ($component === $form || str_starts_with($component, $form . '.')), 404);
        } else {
            $entry = $tree->formFor($component);
        }

        if ($entry?->component instanceof Form) {
            abort_if($entry->isHidden($context, $state), 404);

            return $entry->component->call($context, $entry->key, $request, $entry->isDisabled($context, $state));
        }

        if ($request instanceof UploadRequest) {
            return $request->resolve($tree->find($component), $context, $state);
        }

        return $tree->callComponent($context, $state, $request);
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
