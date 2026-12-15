<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BoundArticle
{
    public function __construct(public string $title) {}
}

it('keeps passive subjects server-only and isolates overrides and form boundaries', function (): void {
    $subject = static fn (): BoundArticle => new BoundArticle('Private title');
    Panel::make('admin')->pages([Page::make('subject')->content([
        Section::make('Parent')->subject($subject)->schema([
            Text::make(static fn (BoundArticle $subject): string => $subject->title),
            Section::make('Override')->subject(BoundArticle::class)->schema([
                Text::make(static fn (?BoundArticle $subject): string => $subject?->title ?? 'No object'),
            ]),
            Section::make('Data')->subject(null)->schema([Text::make(static fn ($subjectType): string => $subjectType ?? 'No type')]),
            Form::make('independent')->schema([TextInput::make('title')->default(static fn ($subject): string => $subject?->title ?? 'Fresh')]),
        ]),
        Form::make('edit')->subject($subject)->schema([TextInput::make('title')]),
    ])])->register();
    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', 'Private title')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.content', 'No object')
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.props.content', 'No type')
        ->assertJsonPath('props.page.schema.0.schema.3.props.state.title', 'Fresh')
        ->assertJsonPath('props.page.schema.1.props.state.title', '');
});

it('accepts fixed and dynamic `subject()` classes and ordinary objects without implicitly filling fields', function (string $source): void {
    $subject = new BoundArticle('Service-backed');
    $subject = match ($source) {
        'class' => BoundArticle::class,
        'object' => $subject,
        'dynamic class' => static fn (): string => BoundArticle::class,
        'dynamic object' => static fn (): BoundArticle => $subject,
    };
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject($subject)->schema([
            TextInput::make('title'),
            Text::make(static fn (?BoundArticle $article, string $subjectType): string => $subjectType . ':' . ($article?->title ?? 'No object')),
        ]),
    ])])->register();

    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.title', '')
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', BoundArticle::class . ':' . (in_array($source, ['class', 'dynamic class']) ? 'No object' : 'Service-backed'));
})->with(['class', 'object', 'dynamic class', 'dynamic object']);

it('resolves schema subjects per request and isolates typed and cleared child scopes', function (): void {
    $calls = 0;
    $schema = Schema::make()->subject(static function (Request $request) use (&$calls): array {
        $calls++;

        return ['title' => $request->query('title'), 'notes' => 'Server only'];
    })->components([
        Section::make('Create')->schema(Schema::make()->subject(BoundArticle::class)->components([
            Text::make(static fn (string $subjectType, ?BoundArticle $subject, array $parentSubject): string => $subjectType . ':' . ($subject?->title ?? $parentSubject['title'])),
        ])),
        Section::make('Clear')->schema(Schema::make()->subject(null)->components([
            TextEntry::make('title')->default('Unbound'),
        ])),
        TextEntry::make('title')->tooltip(static fn (?string $subjectType, array $subject): string => $subjectType ?? $subject['title']),
    ]);
    Panel::make('admin')->pages([Page::make('subject')->content($schema)])->register();
    expect($calls)->toBe(0);

    foreach (['One', 'Two'] as $title) {
        $this->get('/admin/subject?title=' . $title, ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.schema.0.schema.0.props.content', BoundArticle::class . ':' . $title)
            ->assertJsonPath('props.page.schema.1.schema.0.props.state', 'Unbound')
            ->assertJsonPath('props.page.schema.2.props.tooltip', $title)
            ->assertDontSee('Server only');
    }
    expect($calls)->toBe(2);
});

it('keeps a type-only child on the current parent when a schema is rebuilt', function (): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->schema([
            TextInput::make('title')->default('Loaded'),
            Section::make('Details')->schema(static fn (Context $context): Schema => Schema::make()
                ->subject(['title' => $context->getString('title')])
                ->components([
                    Text::make(static fn (array $parentSubject): string => $parentSubject['title'])->subject(BoundArticle::class),
                ])),
        ]),
    ])])->register();

    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.content', 'Loaded');
});

it('scopes an array replacement to the current schema and request without changing field state', function (): void {
    $schema = Schema::make()->subject(['title' => 'Original'])->components([
        TextInput::make('title'),
        TextEntry::make('title')->key('article')->methods([
            'publish' => Method::write(static fn (Context $context) => $context->replaceSubject(['title' => 'Published'])),
        ])->tooltip(static fn (Context $context, BoundArticle $parentSubject): string => $parentSubject->title . ':' . $context->getString('title')),
    ]);
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(new BoundArticle('Owner'))->schema($schema),
    ])])->register();

    $this->postJson('/admin/subject', ['component' => 'edit.article', 'method' => 'publish', 'state' => ['title' => 'Draft']])
        ->assertOk()->assertJsonPath('schema.1.props.state', 'Published')->assertJsonPath('schema.1.props.tooltip', 'Owner:Draft')
        ->assertJsonMissingPath('state.title');
    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.state', 'Original')
        ->assertJsonPath('props.page.schema.0.props.state.title', '');
});

it('keeps a replacement on the same repeater item when a writing method reorders it', function (): void {
    $item = Schema::make()->subject(static fn (Context $context): array => ['title' => $context->getItemKey()])->components([
        TextEntry::make('title')->key('article')->methods([
            'promote' => Method::write(static function (Context $context): void {
                $context->replaceSubject(['title' => 'Promoted']);
                $context->set('/rows', array_reverse($context->get('/rows'), preserve_keys: true));
            }),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->schema([Repeater::make('rows')->schema($item)]),
    ])])->register();

    $this->postJson('/admin/subject', ['component' => 'edit.rows.b.article', 'method' => 'promote', 'state' => ['rows' => ['a', 'b']]])
        ->assertOk()->assertJsonPath('state.rows', ['b', 'a'])
        ->assertJsonPath('schema.0.schema.0.schema.0.props.state', 'Promoted')
        ->assertJsonPath('schema.0.schema.1.schema.0.props.state', 'a');
});

it('replaces a `subject()` callback with a fixed value without evaluating it', function (bool $withObject): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')
            ->subject(static fn (): never => throw new LogicException('Replaced callback ran'))
            ->subject($withObject ? new BoundArticle('Fixed') : BoundArticle::class)
            ->schema([Text::make(static fn (?BoundArticle $subject): string => $subject?->title ?? 'No object')]),
    ])])->register();

    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', $withObject ? 'Fixed' : 'No object');
})->with([false, true]);

it('rejects a missing edit subject instead of treating it as creation', function (): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(static fn () => null)->schema([TextInput::make('title')]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/subject', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'A subject resolver must return a class, object or array');

it('publishes successful replacements but retains input and the original subject on handler validation errors', function (): void {
    $subject = static fn (): BoundArticle => new BoundArticle('Original');
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject($subject)
            ->fillUsing(static fn (BoundArticle $subject): array => ['title' => $subject->title])
            ->submitUsing(static function (Context $context, array $data): void {
                $context->replaceSubject(new BoundArticle('Saved: ' . $data['title']));

                if ($data['title'] === 'reject') {
                    throw ValidationException::withMessages(['title' => 'Rejected']);
                }
            })->schema([
                TextInput::make('title')->live(),
                Text::make(static fn (BoundArticle $subject): string => $subject->title),
            ]),
    ])])->register();
    $this->postJson('/admin/subject', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'New']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Saved: New')->assertJsonPath('submitted.schema.1.props.content', 'Saved: New');
    $this->postJson('/admin/subject', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'reject'], 'updated' => ['title']])
        ->assertOk()->assertJsonPath('errors.title', 'Rejected')->assertJsonMissingPath('submitted')->assertJsonPath('schema.1.props.content', 'Original');
});

it('renders the whole form when a collection method replaces its subject', function (): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(static fn (): BoundArticle => new BoundArticle('Original'))->schema([
            Repeater::make('rows')->methods([
                'replace' => Method::write(static fn (Context $context) => $context->replaceSubject(new BoundArticle('Replacement'))),
            ]),
            Text::make(static fn (BoundArticle $subject): string => $subject->title),
        ]),
    ])])->register();
    $this->postJson('/admin/subject', ['component' => 'form.rows', 'method' => 'replace', 'state' => ['rows' => []]])
        ->assertOk()->assertJsonPath('schema.1.props.content', 'Replacement')->assertJsonMissingPath('nodes');
});

it('runs the hooks of components resolved for a subject that a writing method replaced', function (): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(static fn (): BoundArticle => new BoundArticle('Original'))->schema([
            TextInput::make('log'),
            Section::make('Details')->schema(static fn (BoundArticle $subject): array => [
                Section::make('Inner')->schema([TextInput::make('name')])
                    ->afterStateUpdated(static fn (Context $context) => $context->set('log', 'hook for ' . $subject->title)),
            ]),
            Text::make('Tools')->key('tools')->methods([
                'replace' => Method::write(static fn (Context $context) => $context->replaceSubject(new BoundArticle('Replacement'))),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/subject', ['component' => 'form.tools', 'method' => 'replace', 'updated' => ['name'], 'state' => ['log' => '', 'name' => 'Ada']])
        ->assertOk()->assertJsonPath('state.log', 'hook for Replacement');
});

it('resolves and authorizes subjects on every request before field callbacks', function (): void {
    $allowed = true;
    $fills = 0;
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(static function () use (&$allowed): BoundArticle {
            abort_unless($allowed, 404);

            return new BoundArticle('Allowed');
        })->fillUsing(static function () use (&$fills): array {
            $fills++;

            return [];
        })->schema([TextInput::make('title')]),
    ])])->register();
    $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk();
    $allowed = false;
    $this->postJson('/admin/subject', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Forged']])->assertNotFound();
    expect($fills)->toBe(1);
});

it('prevents denied repeater operation guards from publishing subject replacements', function (): void {
    $rejections = 0;
    $guard = static function (Context $context) use (&$rejections): bool {
        try {
            $context->replaceSubject(new BoundArticle('Must not be published'));
        } catch (LogicException) {
            $rejections++;
        }

        return false;
    };
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(static fn (): BoundArticle => new BoundArticle('Original'))->schema([
            Repeater::make('rows')->addable($guard)->deletable($guard)->schema([TextInput::make('name')]),
            Text::make(static fn (BoundArticle $subject): string => $subject->title),
        ]),
    ])])->register();

    foreach (['add', 'delete'] as $method) {
        $rejections = 0;
        $this->postJson('/admin/subject', ['component' => 'form.rows', 'method' => $method, 'arguments' => ['item' => 'kept'], 'state' => ['rows' => ['kept'], 'rows.kept.name' => 'Ada']])
            ->assertOk()->assertJsonMissingPath('schema')->assertJsonMissingPath('state');
        expect($rejections)->toBeGreaterThan(0);
    }
});

it('rejects subject replacement from reading methods and display callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('form')->subject(BoundArticle::class)->schema([
            TextInput::make('title')->methods(['replace' => Method::make(static fn (Context $context) => $context->replaceSubject(new BoundArticle('Forbidden')))]),
        ]),
    ])])->register();
    $this->withoutExceptionHandling()->postJson('/admin/subject', ['component' => 'form.title', 'method' => 'replace', 'state' => (object) []]);
})->throws(LogicException::class, 'Subjects may only be replaced');
