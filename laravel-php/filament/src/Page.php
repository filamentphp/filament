<?php

namespace Filament;

use BackedEnum;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Http\UploadRequest;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Tree;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use UnitEnum;

class Page
{
    protected ?string $title = null;

    protected ?string $heading = null;

    protected ?string $subheading = null;

    protected ?string $navigationLabel = null;

    protected string | BackedEnum | null $navigationIcon = null;

    protected string | BackedEnum | null $activeNavigationIcon = null;

    protected ?int $navigationSort = null;

    protected string | UnitEnum | null $navigationGroup = null;

    protected bool $shouldRegisterNavigation = true;

    protected bool $shouldSubmitFormDirectly = false;

    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $content = [];

    public function __construct(protected ?string $slug = null) {}

    public static function make(?string $slug = null): static
    {
        return app(static::class, ['slug' => $slug]);
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : ucwords(str_replace('-', ' ', $this->getSlug()));
    }

    public function getSlug(): string
    {
        return $this->slug ?? Str::kebab(class_basename(static::class));
    }

    public function heading(?string $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    public function getHeading(): string
    {
        return filled($this->heading) ? $this->heading : $this->getTitle();
    }

    public function subheading(?string $subheading): static
    {
        $this->subheading = $subheading;

        return $this;
    }

    public function getSubheading(): ?string
    {
        return filled($this->subheading) ? $this->subheading : null;
    }

    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : $this->getTitle();
    }

    public function navigationIcon(string | BackedEnum | null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->navigationIcon) ? $this->navigationIcon : null;
    }

    public function activeNavigationIcon(string | BackedEnum | null $icon): static
    {
        $this->activeNavigationIcon = $icon;

        return $this;
    }

    public function getActiveNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->activeNavigationIcon) ? $this->activeNavigationIcon : $this->getNavigationIcon();
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    public function navigationGroup(string | UnitEnum | null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string | UnitEnum | null
    {
        return filled($this->navigationGroup) ? $this->navigationGroup : null;
    }

    public function registerNavigation(bool $condition = true): static
    {
        $this->shouldRegisterNavigation = $condition;

        return $this;
    }

    public function shouldRegisterNavigation(): bool
    {
        return $this->shouldRegisterNavigation;
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function content(array | Schema $components): static
    {
        $this->content = Schema::from($components);

        return $this;
    }

    public function getContent(): Schema
    {
        return Schema::from($this->content);
    }

    public function validate(): void
    {
        Schema::validate($this->getContent());
    }

    public function submitFormDirectly(bool $condition = true): static
    {
        $this->shouldSubmitFormDirectly = $condition;

        return $this;
    }

    public function shouldSubmitFormDirectly(): bool
    {
        return $this->shouldSubmitFormDirectly;
    }

    protected function directFormTree(Schema $content, Context $context): Tree
    {
        $tree = new Tree($content, $context, $context->state);

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Form && $entry->component->getPersistence() !== null) {
                throw new LogicException('Use `submitUsing()` instead of model persistence when submitting a form directly.');
            }
        }

        return $tree;
    }

    /** @internal */
    public function submitForm(Request $request): ?RedirectResponse
    {
        $context = app(Context::class, ['request' => $request]);

        try {
            $selected = null;

            foreach ($this->directFormTree($this->getContent(), $context)->entries as $entry) {
                if (! $entry->component instanceof Form || $entry->isHidden($context, $context->state)) {
                    continue;
                }

                abort_if($selected !== null, 404);
                $selected = $entry;
            }

            if (! $selected?->component instanceof Form) {
                abort(404);
            }

            abort_if($selected->isDisabled($context, $context->state), 403);

            // Preserve JSON field values before Laravel's trimming and null conversion.
            $input = $request->isJson() ? json_decode($request->getContent(), associative: true, depth: 65) : $request->request->all();

            if (! is_array($input)) {
                abort(400);
            }

            $selected->component->submitOnce($context, $selected->key, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
        } catch (ValidationException $exception) {
            if ($request->expectsJson() || $exception->getResponse() !== null) {
                throw $exception;
            }

            // A direct submission may contain secrets under custom field names.
            return back()->withErrors($exception->errors(), $exception->errorBag);
        }

        return null;
    }

    /**
     * @param  UploadRequest | array{component: string, form?: ?string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return ($request is UploadRequest ? Upload : array<string, mixed>)
     */
    public function call(Context $context, array | UploadRequest $request): array | Upload
    {
        $state = new FormState;
        $tree = new Tree($this->getContent(), $context, $state);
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

    /** @return array<string, mixed> */
    public function getProps(Context $context, string $url): array
    {
        $content = $this->getContent();
        $subheading = $this->getSubheading();
        $direct = $this->shouldSubmitFormDirectly();

        return [
            'title' => $this->getTitle(),
            ...($this instanceof SimplePage ? ['simple' => true] : []),
            'heading' => $this->getHeading(),
            ...($subheading === null ? [] : ['subheading' => $subheading]),
            ($direct ? 'submitUrl' : 'methodsUrl') => $url,
            'schema' => $direct ? $this->directFormTree($content, $context)->render($context, $context->state) : Schema::render($content, $context),
            ...$content->getLayoutProps(),
        ];
    }
}
