<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\EditConflict;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BoundArticle
{
    public function __construct(
        public string $title,
    ) {}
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
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', BoundArticle::class . ':' . (in_array($source, ['class', 'dynamic class'], true) ? 'No object' : 'Service-backed'));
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

it('rejects incomplete manual conflict protection before resolving the subject', function (string $missing): void {
    $form = Form::make('edit')->protectAgainstConflicts()
        ->subject($missing === 'resolver' ? new BoundArticle('Fixed') : static fn (): never => throw new RuntimeException('unexpected read'))
        ->subjectKey($missing === 'key' ? ' ' : 'articles.7')
        ->submitDirectly($missing === 'indirect submission');

    if ($missing !== 'fill') {
        $form->fillUsing(static fn (): array => []);
    }

    if ($missing !== 'submit') {
        $form->submitUsing(static fn () => null);
    }

    expect(fn () => $form->validate())->toThrow(LogicException::class, $missing === 'indirect submission'
        ? 'A form cannot combine `submitDirectly()` with `protectAgainstConflicts()`.'
        : 'Without model persistence, `protectAgainstConflicts()` requires');
})->with(['resolver', 'key', 'fill', 'submit', 'indirect submission']);

it('compares the original manual draft again after `EditConflict` without replaying `submitUsing()`', function (): void {
    $article = (object) ['account' => 1, 'id' => 7, 'version' => 1, 'title' => 'Original', 'summary' => 'Initial'];
    $writes = [];
    $reads = 0;
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')
            ->subject(static function () use ($article, &$reads): stdClass {
                $reads++;

                return clone $article;
            })
            ->subjectKey(static fn (stdClass $subject): string => "articles.{$subject->account}.{$subject->id}")
            ->fillUsing(static fn (stdClass $subject): array => ['title' => $subject->title, 'summary' => $subject->summary])
            ->protectAgainstConflicts()
            ->schema([TextInput::make('title'), TextInput::make('summary')->required()])
            ->submitUsing(static function (Context $context, stdClass $subject, array $data) use ($article, &$writes): void {
                $writes[] = [$subject->version, $data];

                if ($subject->version === 2) {
                    $article->version = 3;
                    $article->title = 'Published';
                    $article->summary = 'Third';

                    throw new EditConflict;
                }

                $article->title = strtoupper($data['title']);
                $article->summary = $data['summary'];
                $context->replaceSubject(clone $article);
            }),
    ])])->register();

    $baseline = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $submit = ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $baseline, 'state' => ['title' => 'Draft', 'summary' => 'Initial']];
    $article->account = 2;
    $this->postJson('/admin/subject', $submit)->assertOk()->assertJsonPath('conflict.reason', 'reload');
    $article->account = 1;
    $article->version = 2;
    $article->summary = '';
    $this->postJson('/admin/subject', $submit)->assertOk()->assertJsonStructure(['errors' => ['summary']]);
    expect($writes)->toBeEmpty();

    $article->summary = 'Second';
    $conflict = $this->postJson('/admin/subject', $submit)->assertOk()->assertJsonMissingPath('submitted')
        ->assertJsonCount(1, 'conflict.fields')->assertJsonPath('conflict.fields.0.draft', 'Draft')->assertJsonPath('conflict.fields.0.saved', 'Published');
    expect($writes)->toBe([[2, ['title' => 'Draft', 'summary' => 'Second']]]);

    $reads = 0;
    $submit['resolutions'] = ['title' => ['token' => $conflict->json('conflict.fields.0.token'), 'choice' => 'draft']];
    $this->postJson('/admin/subject', $submit)->assertOk()->assertJsonStructure(['submitted' => ['editBaseline']])
        ->assertJsonPath('submitted.state', ['title' => 'DRAFT', 'summary' => 'Third']);
    expect($writes[1])->toBe([3, ['title' => 'Draft', 'summary' => 'Third']])->and($reads)->toBe(1);
});

it('fills a newly visible manual field on refresh and checks later changes on save', function (): void {
    $article = (object) ['title' => 'Original', 'summary' => 'First'];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([
                TextInput::make('title'),
                Section::make('Details')->schema(static fn (Get $get): array => $get('title') === 'Published' ? [TextInput::make('summary')] : []),
            ])
            ->submitUsing(static function (): never {
                throw new LogicException('The conflict must be resolved before saving.');
            }),
    ])])->register();

    $form = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    $article->title = 'Published';
    $read = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'filament:refreshForm', 'editBaseline' => $form['editBaseline'], 'state' => $form['state']])
        ->assertOk()->assertJsonPath('state.summary', 'First')->json();
    $article->summary = 'Second';
    $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $read['editBaseline'], 'state' => [...$read['state'], 'summary' => 'Draft']])
        ->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Second');
});

it('restores a manual field from `fillUsing()` when it reappears after a refresh', function (bool $dynamic, string $method): void {
    $article = (object) ['title' => 'Published', 'summary' => 'First', 'company' => 'Acme'];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([
                TextInput::make('title'),
                $dynamic
                    ? Section::make('Details')->schema(static fn (Get $get): array => $get('title') === 'Published' ? [TextInput::make('summary')] : [])
                    : TextInput::make('summary')->visible(static fn (stdClass $subject): bool => $subject->title === 'Published'),
                Section::make('Company')->schema(static fn (Get $get): array => $get('summary') === 'First' ? [TextInput::make('company')->default('Default')] : []),
                TextInput::make('notes')->methods([
                    'publish' => Method::write(static fn (Set $set) => $set('title', 'Published')),
                    'clear' => Method::write(static function (Set $set): void {
                        $set('title', 'Published');
                        $set('company', null);
                    }),
                ]),
            ])
            ->submitUsing(static function (array $data) use ($article): void {
                $article->summary = $data['summary'];
                $article->company = $data['company'];
            }),
    ])])->register();

    $form = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    $article->title = 'Draft';
    $read = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'filament:refreshForm', 'editBaseline' => $form['editBaseline'], 'state' => $form['state']])
        ->assertOk()->assertJsonMissingPath('state.summary')->json();
    $article->title = 'Published';

    if ($method === 'afterStateUpdated') {
        $read['state']['title'] = 'Published';
    }

    $expected = $method === 'clear' ? null : 'Acme';

    if (! $dynamic && $method === 'filament:refreshForm') {
        $read['state']['company'] = $expected = 'My draft';
    }

    $response = $this->postJson('/admin/subject', [
        'component' => in_array($method, ['publish', 'clear'], true) ? 'edit.notes' : 'edit', 'method' => $method,
        'arguments' => $method === 'filament:refreshForm' ? ['only' => ['title', 'summary']] : (object) [],
        'editBaseline' => $read['editBaseline'], 'state' => $read['state'],
    ])->assertOk()->assertJsonPath('state.summary', 'First')->json();
    $read['state'] = $response['state'] + $read['state'];
    $read['editBaseline'] = $response['editBaseline'] ?? $read['editBaseline'];
    expect($read['state']['company'])->toBe($expected);
    $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $read['editBaseline'], 'state' => [...$read['state'], 'notes' => 'Mine']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($article->summary)->toBe('First')->and($article->company)->toBe($expected);
})->with([false, true])->with(['filament:refreshForm', 'afterStateUpdated', 'publish', 'clear']);

it('does not write a default when a manual repeater reveals a child', function (bool $edited, string $operation): void {
    $article = (object) ['published' => false, 'authors' => [['name' => 'Ada', 'role' => 'Writer']]];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([
                TextInput::make('notes')->required()->methods(['publish' => Method::write(static fn () => null)]),
                Repeater::make('authors')->schema([
                    TextInput::make('name'),
                    TextInput::make('role')->default('Default')->visible(static fn (): bool => $article->published),
                ]),
            ])
            ->submitUsing(static function (array $data) use ($article): void {
                $article->authors = $data['authors'];
            }),
    ])])->register();
    $form = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    expect($form['state'])->not->toHaveKey('authors.0.role');
    $article->published = true;

    if ($edited) {
        $form['state']['authors.0.name'] = 'Grace';
    }

    if ($operation === 'replaced') {
        array_unshift($article->authors, ['name' => 'Lin', 'role' => 'Editor']);
        $this->postJson('/admin/subject', [
            'component' => 'edit.notes', 'method' => 'publish', 'editBaseline' => $form['editBaseline'], 'state' => $form['state'],
        ])->assertOk()->assertJsonPath('conflict.reason', 'structure');

        return;
    }

    if (in_array($operation, ['publish', 'validate'], true)) {
        $response = $this->postJson('/admin/subject', [
            'component' => $operation === 'publish' ? 'edit.notes' : 'edit',
            'method' => $operation === 'publish' ? 'publish' : 'submit',
            'editBaseline' => $form['editBaseline'], 'state' => $form['state'],
        ])->assertOk();

        if ($edited) {
            $response->assertJsonPath('conflict.reason', 'structure');
        } else {
            if ($operation === 'validate') {
                $response->assertJsonStructure(['errors' => ['notes']]);
            }
            $form['state'] = $response->json('state') + $form['state'];
            expect($form['state']['authors.0.role'])->toBe('Writer');
        }
    }

    if (in_array($operation, ['refresh', 'publish', 'validate'], true)) {
        $read = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'filament:refreshForm', 'editBaseline' => $form['editBaseline'], 'state' => $form['state']])->assertOk();

        if ($edited) {
            $read->assertJsonPath('conflict.reason', 'structure');
        } else {
            $form = $read->json();
            expect($form['state']['authors.0.role'])->toBe('Writer');
        }
    }

    if (! $edited && in_array($operation, ['publish', 'validate'], true)) {
        $article->authors[0]['name'] = 'Grace';
        $form = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'filament:refreshForm', 'editBaseline' => $form['editBaseline'], 'state' => $form['state']])
            ->assertOk()->json();
        expect($form['state']['authors.0.name'])->toBe('Grace');
    }

    $expected = $article->authors;
    $save = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $form['editBaseline'], 'state' => [...$form['state'], 'notes' => 'Mine']])->assertOk();

    if ($edited) {
        $save->assertJsonPath('conflict.reason', 'structure');
    } else {
        $save->assertJsonStructure(['submitted']);
    }
    expect($article->authors)->toBe($expected);
})->with([false, true])->with(['submit', 'refresh', 'publish', 'validate', 'replaced']);

it('retains supplied manual rows when a handler restores their schema', function (): void {
    $article = (object) ['title' => 'Published', 'authors' => [['name' => 'Ada'], ['name' => 'Lin']]];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([
                TextInput::make('title')->methods(['publish' => Method::write(static function (Set $set): void {
                    $set('title', 'Published');
                    $set('authors.0.name', 'Alex');
                })]),
                Section::make('Details')->schema(static fn (Get $get): array => $get('title') === 'Published' ? [
                    Repeater::make('authors')->defaultItems(0)->schema([TextInput::make('name')]),
                ] : []),
            ])
            ->submitUsing(static function (array $data) use ($article): void {
                $article->authors = $data['authors'];
            }),
    ])])->register();

    $form = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    $publish = ['component' => 'edit.title', 'method' => 'publish', 'editBaseline' => $form['editBaseline']];
    $state = ['title' => 'Draft', 'authors' => ['1'], 'authors.1.name' => 'Grace'];
    $this->postJson('/admin/subject', $publish + ['state' => $state])->assertOk()->assertJsonPath('conflict.reason', 'structure');

    $state = [...$form['state'], ...$state, 'authors' => ['1', '0']];
    $response = $this->postJson('/admin/subject', $publish + ['state' => $state])->assertOk()->json();
    $state = $response['state'] + $state;
    expect($state['authors'])->toBe(['1', '0'])->and($state['authors.0.name'])->toBe('Alex')->and($state['authors.1.name'])->toBe('Grace');
    $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $form['editBaseline'], 'state' => $state])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($article->authors)->toBe([['name' => 'Grace'], ['name' => 'Alex']]);
});

it('adopts a newer manual repeater as a whole unless the draft also changed the list', function (): void {
    $article = (object) ['title' => 'Original', 'authors' => [['name' => 'Ada']]];
    $writes = [];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([TextInput::make('title'), Repeater::make('authors')->schema([TextInput::make('name')])])
            ->submitUsing(static function (array $data) use (&$writes): void {
                $writes[] = $data;
            }),
    ])])->register();

    $form = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    $submit = ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $form['editBaseline']];
    $article->authors = [['name' => 'Grace'], ['name' => 'Ada']];
    $this->postJson('/admin/subject', $submit + ['state' => ['title' => 'Draft', 'authors' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure')->assertJsonMissingPath('submitted');
    $this->postJson('/admin/subject', $submit + ['state' => ['title' => 'Draft'] + $form['state']])
        ->assertOk()->assertJsonMissingPath('conflict');
    expect($writes)->toBe([['title' => 'Draft', 'authors' => $article->authors]]);
});

it('recognizes the same manual list edit even when the remaining items have different browser keys', function (): void {
    $article = (object) ['authors' => [['names' => [['name' => 'Ada'], ['name' => 'Grace']]]]];
    $writes = [];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)->subjectKey('articles.7')
            ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
            ->protectAgainstConflicts()
            ->schema([Repeater::make('authors')->schema([Repeater::make('names')->schema([TextInput::make('name')])])])
            ->submitUsing(static function (array $data) use (&$writes): void {
                $writes[] = $data;
            }),
    ])])->register();

    $baseline = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    array_shift($article->authors[0]['names']);
    $this->postJson('/admin/subject', [
        'component' => 'edit', 'method' => 'submit', 'editBaseline' => $baseline,
        'state' => ['authors' => ['a'], 'authors.a.names' => ['1'], 'authors.a.names.1.name' => 'Grace'],
    ])->assertOk()->assertJsonMissingPath('conflict');
    expect($writes)->toBe([(array) $article]);
});

it('reports a successful manual write without refilling from a different subject', function (bool $replace): void {
    $article = (object) ['id' => 7, 'title' => 'Original'];
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static fn (): stdClass => clone $article)
            ->subjectKey(static fn (stdClass $subject): string => "articles.{$subject->id}")
            ->fillUsing(static fn (stdClass $subject): array => ['title' => $subject->title])
            ->protectAgainstConflicts()->schema([TextInput::make('title')])
            ->submitUsing(static function (Context $context) use ($article, $replace): void {
                $article->id++;

                if ($replace) {
                    $context->replaceSubject(clone $article);
                }
            }),
    ])])->register();

    $baseline = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $baseline, 'state' => ['title' => 'Draft']])
        ->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
    expect($article->id)->toBe(8);
})->with([false, true]);

it('rechecks access after a rejected manual write even when there is no overlapping change', function (bool $revoked): void {
    $writes = 0;
    Panel::make('admin')->pages([Page::make('subject')->content([
        Form::make('edit')->subject(static function () use (&$writes, $revoked): array {
            abort_if($revoked && $writes > 0, 403);

            return ['title' => 'Original'];
        })->subjectKey('articles.7')->fillUsing(static fn (array $subject): array => $subject)
            ->protectAgainstConflicts()->schema([TextInput::make('title')])
            ->submitUsing(static function () use (&$writes): never {
                $writes++;

                throw new EditConflict;
            }),
    ])])->register();
    $baseline = $this->get('/admin/subject', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $response = $this->postJson('/admin/subject', ['component' => 'edit', 'method' => 'submit', 'editBaseline' => $baseline, 'state' => ['title' => 'Draft']]);
    expect($writes)->toBe(1);

    if ($revoked) {
        $response->assertForbidden()->assertJsonMissingPath('conflict');
    } else {
        $response->assertOk()->assertJsonPath('conflict.fields', [])->assertJsonMissingPath('submitted');
    }
})->with([false, true]);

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
