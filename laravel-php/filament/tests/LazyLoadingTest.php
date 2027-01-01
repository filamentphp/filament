<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Subject\DisplaySubject;
use Filament\Support\State\LazyLoadedStateGroup;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

it('uses entry names for slots and polls without claiming the keys of ordinary previews', function (): void {
    $metrics = LazyLoadedStateGroup::make('metrics')->state(static fn (): array => ['rank' => 4, 'score' => 0]);
    Panel::make('admin')->pages([Page::make('report')->content([
        TextEntry::make('score')->state('Preview')->lazyLoadedState(group: $metrics)->lazyLoadedState(false),
        TextEntry::make('score')->poll('5s')->state(static fn (): never => throw new LogicException('Individual read'))->lazyLoadedState(group: $metrics),
        TextEntry::make('score')->key('alternate')->state(9)->poll('10s'),
        TextEntry::make('rank')->belowContent('Position'),
        TextEntry::make('level')->belowContent('Tier'),
    ])])->register();

    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.key')->assertJsonPath('props.page.schema.0.props.state', 'Preview')
        ->assertJsonPath('props.page.schema.1.key', 'score')->assertJsonPath('props.page.schema.2.key', 'alternate')
        ->assertJsonPath('props.page.schema.3.schema.0.key', 'rank.belowContent')
        ->assertJsonPath('props.page.schema.4.schema.0.key', 'level.belowContent');
    $this->postJson('/admin/report', ['component' => 'score', 'method' => 'filament:refresh'])->assertOk()
        ->assertJsonPath('result.props.state', 0)->assertJsonPath('result.pollingInterval', 5000);
});

it('uses null for grid placement until the entry state is loaded', function (): void {
    $reads = 0;
    Panel::make('admin')->pages([Page::make('report')->content([
        TextEntry::make('score')->lazyLoadedState()->state(static function () use (&$reads): string {
            $reads++;

            return 'Ready';
        })->columnSpan(static fn (?string $state): int => $state === null ? 1 : 2),
    ])])->register();

    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.columnSpan.lg', 1);
    expect($reads)->toBe(0);

    $this->postJson('/admin/report', ['component' => 'score', 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.props.state', 'Ready')->assertJsonPath('result.columnSpan.lg', 2);
    expect($reads)->toBe(1);
});

it('does not read a deferred value in a visibility callback or after its condition changes', function (): void {
    $report = (object) ['defer' => true, 'reads' => 0];
    Panel::make('admin')->pages([Page::make('report')->content([
        TextEntry::make('score')->lazyLoadedState(static fn (): bool => $report->defer)
            ->visible(static fn (TextEntry $component, Context $context): bool => ! $report->defer || $component->getState($context) === null)
            ->state(static fn (): int => ++$report->reads),
    ])])->register();

    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.lazyLoaded.entry.label', 'Score');
    $report->defer = false;
    $this->postJson('/admin/report', ['component' => 'score', 'method' => 'filament:load'])->assertNotFound();
    expect($report->reads)->toBe(0);
    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state', 1);
});

it('combines deferred paths once and scopes each record to the paths requested by its entry', function (): void {
    $reads = [];
    $subject = static function () use (&$reads): DisplaySubject {
        return new DisplaySubject(static function (?array $paths) use (&$reads): array {
            $reads[] = array_values(array_unique($paths));

            return ['budget' => 24, 'cost' => 8, 'private' => 13];
        });
    };
    $metrics = LazyLoadedStateGroup::make('metrics')->state(static function (array $records, array $components, array $subject): array {
        expect($records)->toBe(['ratio' => ['budget' => 24], 'cost' => ['cost' => 8]])
            ->and($subject)->toBe($records['ratio'])
            ->and($components['cost']->getName())->toBe('cost');

        return ['cost' => 8, 'ratio' => 3];
    });
    Panel::make('admin')->pages([Page::make('report')->content(Schema::make()->subject($subject)->components([
        TextEntry::make('ratio')->requires(['budget'])->lazyLoadedState(group: $metrics)
            ->visible(static fn (TextEntry $component, Context $context): bool => $component->getState($context) === null),
        TextEntry::make('cost')->requires(['cost'])->lazyLoadedState(group: $metrics),
        TextEntry::make('private')->lazyLoadedState(),
    ]))])->register();

    $page = $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk();
    expect($reads)->toBe([]);
    $this->postJson('/admin/report', [
        'component' => 'ratio', 'method' => 'filament:load',
        'arguments' => ['group' => $page->json('props.page.schema.0.lazyLoaded.group'), 'components' => ['ratio', 'cost']],
    ])->assertOk()->assertJsonPath('result.0.props.state', 3)->assertJsonPath('result.1.props.state', 8);
    expect($reads)->toBe([['budget', 'cost']]);
});

it('uses only declared resource attributes for deferred metadata and keeps slot fields in the form', function (): void {
    $reads = [];
    $subject = static function () use (&$reads): DisplaySubject {
        return new DisplaySubject(static function (array $paths) use (&$reads): array {
            $reads[] = array_values(array_unique($paths));

            return ['name' => 'Northstar', 'score' => 92];
        });
    };
    $group = LazyLoadedStateGroup::make(static fn (array $subject): string => $subject['name'])
        ->state(static fn (): array => ['Northstar' => 92]);
    Panel::make('admin')->pages([Page::make('report')->content([
        Form::make('edit')->schema(Schema::make()->subject($subject)->components([
            TextEntry::make('score')->requires(['name'])->label(static fn (array $subject): string => $subject['name'])
                ->lazyLoadedState(static fn (array $subject): bool => $subject['name'] !== '', $group, static fn (array $subject): string => $subject['name'])
                ->belowContent(TextInput::make('note')->required()),
        ])),
    ])])->register();

    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.lazyLoaded.entry.label', 'Northstar')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.type', 'text-input');
    expect($reads)->toBe([['name']]);
    $this->postJson('/admin/report', [
        'component' => 'edit.score', 'method' => 'filament:load', 'form' => 'edit', 'state' => ['belowContent' => ['note' => 'Draft']],
        'arguments' => ['components' => ['edit.score'], 'group' => hash('sha256', 'Northstar')],
    ])->assertOk()->assertJsonPath('result.0.props.state', 92);
});

it('keeps ordinary entry children available but waits to render a lazy body', function (): void {
    $report = (object) ['reads' => 0];
    Panel::make('admin')->pages([Page::make('report')->content([
        Form::make('edit')->schema([
            TextEntry::make('rank')->lazyLoadedState()->schema([TextInput::make('note')->required()]),
            TextEntry::make('score')->lazyLoadedState()->belowContent('Last month')
                ->schema(Schema::make()->lazyLoaded()->components([
                    Text::make(static fn (): string => (string) ++$report->reads),
                    TextInput::make('reason')->required(),
                    TextInput::make('private')->hidden(),
                ])),
        ]),
    ])])->register();

    $this->get('/admin/report', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.type', 'text-input')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.lazyLoaded.fields')
        ->assertJsonPath('props.page.schema.0.schema.1.lazyLoaded.fields', ['reason'])
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.type', 'slot')
        ->assertJsonCount(1, 'props.page.schema.0.schema.1.schema');
    expect($report->reads)->toBe(0);

    $this->postJson('/admin/report', ['component' => 'edit.score', 'method' => 'filament:load', 'form' => 'edit'])
        ->assertOk()->assertJsonPath('result.schema.2.props.name', 'reason');
    expect($report->reads)->toBe(1);
});

it('rejects lazy entry values in dynamic display rows of a direct form', function (): void {
    $form = Form::make('edit')->submitDirectly()->schema([
        RepeatableEntry::make('projects')->state([['id' => 3]])->schema(static fn (): array => [TextEntry::make('score')->lazyLoadedState()]),
    ]);

    expect(static fn (): array => Schema::render([$form], new Context(Request::create('/'))))
        ->toThrow(LogicException::class, 'ordinary form');
});

it('loads one group across records and rejects a replaced or hidden row before calling the loader', function (): void {
    $projects = (object) ['items' => [['id' => 1, 'project_id' => 17, 'score' => 82], ['id' => 2, 'project_id' => 6, 'score' => 0]], 'name' => 'projects', 'visible' => true, 'reads' => 0];
    $scores = LazyLoadedStateGroup::make(static fn (): string => 'scores')->state(static function (array $records) use ($projects): array {
        $projects->reads++;

        return array_column($records, 'score', 'project_id');
    });
    Panel::make('admin')->pages([Page::make('projects')->content([
        Section::make('Report')->schema(static fn (): array => [
            RepeatableEntry::make($projects->name)->visible(static fn (): bool => $projects->visible)->state(static fn (): array => $projects->items)->schema([
                TextEntry::make('score')->state(static fn (): never => throw new LogicException('Individual read'))
                    ->lazyLoadedState(group: $scores, key: static fn (array $subject): string => (string) $subject['project_id'])
                    ->formatStateUsing(static fn (int $state): string => "{$state}%"),
            ]),
        ]),
    ])])->register();

    $rows = $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.schema');
    $entries = array_map(static fn (array $row): array => $row['schema'][0], $rows);
    $request = [
        'component' => $entries[0]['key'], 'method' => 'filament:load',
        'arguments' => ['components' => array_column($entries, 'key'), 'group' => $entries[0]['lazyLoaded']['group']],
    ];
    $projects->items[0]['score'] = 93;
    $projects->items[] = ['id' => 3, 'project_id' => 12, 'score' => 56];
    $this->postJson('/admin/projects', $request)->assertOk()->assertJsonCount(2, 'result')
        ->assertJsonPath('result.0.key', $entries[0]['key'])
        ->assertJsonPath('result.0.props.items.0.text', '93%')->assertJsonPath('result.1.props.items.0.text', '0%');
    $projects->visible = false;
    $this->postJson('/admin/projects', $request)->assertNotFound();
    $projects->visible = true;
    $projects->name = 'teams';
    $this->postJson('/admin/projects', $request)->assertNotFound();
    $projects->name = 'projects';
    $projects->items[1]['project_id'] = 9;
    $this->postJson('/admin/projects', $request)->assertNotFound();
    expect($projects->reads)->toBe(1);
});

it('accepts up to 500 entries in a single group request', function (): void {
    $keys = array_map(static fn (int $index): string => "score_{$index}", range(1, 501));
    $metrics = LazyLoadedStateGroup::make('metrics')->state(static fn (array $records): array => array_fill_keys(array_keys($records), 0));
    Panel::make('admin')->pages([Page::make('report')->content(array_map(
        static fn (string $key): TextEntry => TextEntry::make($key)->lazyLoadedState(group: $metrics),
        $keys,
    ))])->register();

    $request = [
        'component' => $keys[0], 'method' => 'filament:load',
        'arguments' => ['components' => $keys, 'group' => hash('sha256', 'metrics')],
    ];
    $this->postJson('/admin/report', $request)->assertUnprocessable();
    array_pop($request['arguments']['components']);
    $this->postJson('/admin/report', $request)->assertOk()->assertJsonCount(500, 'result');
});

it('rejects ambiguous and incomplete group results', function (string $key, string $error): void {
    $metrics = LazyLoadedStateGroup::make('metrics')->state(static fn (): array => ['score' => 0]);
    Panel::make('admin')->pages([Page::make('report')->content([
        TextEntry::make('score')->lazyLoadedState(group: $metrics),
        TextEntry::make('rank')->lazyLoadedState(group: $metrics, key: $key),
    ])])->register();

    expect(fn () => $this->withoutExceptionHandling()->postJson('/admin/report', [
        'component' => 'score', 'method' => 'filament:load',
        'arguments' => ['components' => ['score', 'rank'], 'group' => hash('sha256', 'metrics')],
    ]))->toThrow(LogicException::class, $error);
})->with([['score', 'Duplicate'], ['rank', 'did not return']]);

it('defers display work and rechecks the parent before loading', function (): void {
    $report = (object) ['visible' => true, 'reads' => 0];
    Panel::make('admin')->pages([Page::make('reports')->content([
        Section::make('Reports')->key('reports')->visible(static fn (): bool => $report->visible)
            ->schema(Schema::make()->lazyLoaded(static fn (): bool => true)
                ->loadingPlaceholder(static fn (): HtmlString => new HtmlString('<div>Report</div>'))
                ->components([Text::make(static fn (): string => (string) ++$report->reads)])),
        Text::make(static fn (): never => throw new LogicException('Unrelated read'))->key('other')->lazyLoaded()
            ->lazyLoadingPlaceholder(static fn (): HtmlString => new HtmlString('<span>Other</span>')),
    ])])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.lazyLoaded.placeholder', '<div>Report</div>')
        ->assertJsonPath('props.page.schema.1.lazyLoaded.placeholder', '<span>Other</span>')
        ->assertJsonMissingPath('props.page.schema.0.schema');
    expect($report->reads)->toBe(0);
    $request = ['component' => 'reports', 'method' => 'filament:load'];
    $this->postJson('/admin/reports', $request)->assertOk()->assertJsonPath('result.schema.0.props.content', '1');
    $report->visible = false;
    $this->postJson('/admin/reports', $request)->assertNotFound();
    expect($report->reads)->toBe(1);
});

it('rejects malformed loaded schema keys before page or surface dispatch', function (): void {
    Panel::make('admin')->pages([Page::make('reports')->content([
        Text::make('Report')->key('report')->lazyLoaded(),
    ])])->register();

    foreach ([' ', [str_repeat(' ', 1025)], array_fill(0, 501, 'report')] as $keys) {
        $request = ['component' => 'report', 'method' => 'filament:load', 'loadedSchemas' => $keys];
        $this->postJson('/admin/reports', $request)->assertUnprocessable();
        $this->postJson('/admin/reports', [
            'component' => 'open', 'method' => 'readSurface', 'arguments' => ['request' => $request],
        ])->assertUnprocessable();
    }
});

it('keeps the body deferred when a live header field changes', function (): void {
    Panel::make('admin')->pages([Page::make('reports')->content([
        Form::make('editor')->schema([
            Section::make('Reports')->key('reports')->afterHeader(TextInput::make('filter')->live())
                ->schema(Schema::make()->lazyLoaded()->components([
                    Text::make(static fn (): never => throw new LogicException('Unrelated read')),
                ])),
        ]),
    ])])->register();

    $this->postJson('/admin/reports', [
        'component' => 'editor', 'method' => 'afterStateUpdated', 'state' => ['afterHeader.filter' => 'Year'],
        'updated' => ['afterHeader.filter'], 'old' => ['afterHeader.filter' => 'Month'], 'loadedSchemas' => ['editor.reports'],
    ])->assertOk()->assertJsonPath('schema.0.lazyLoaded', ['target' => 'schema']);
});

it('honors `isLazyLoaded()` overrides when validating and rendering custom schemas and components', function (): void {
    $schema = new class extends Schema
    {
        public function isLazyLoaded(Context $context): bool
        {
            return true;
        }
    };
    $text = new class('Total') extends Text
    {
        public function isLazyLoaded(Context $context): bool
        {
            return true;
        }
    };

    expect(static fn () => Schema::validate([$text]))->toThrow(LogicException::class, 'keyed')
        ->and(static fn () => Schema::validate([Section::make()->schema($schema)]))->toThrow(LogicException::class, 'keyed');

    Panel::make('admin')->pages([Page::make('reports')->content([
        Section::make()->key('reports')->schema($schema->components([$text->key('total')])),
    ])])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.lazyLoaded.target', 'schema');
    $this->postJson('/admin/reports', ['component' => 'reports', 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.schema.0.lazyLoaded.target', 'component');
    $this->postJson('/admin/reports', ['component' => 'reports.total', 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.props.content', 'Total');
});

it('injects the configured schema by name and type and renders `View` placeholders', function (): void {
    $view = $this->createMock(View::class);
    $view->expects($this->exactly(2))->method('render')->willReturn('<div>Loading</div>');
    $body = Schema::make()->components([Text::make('Report')])
        ->lazyLoaded(static fn (Schema $body): bool => count($body->getComponents()) === 1)
        ->loadingPlaceholder(loadingPlaceholder: static fn ($schema): ?View => $schema->getComponents() === [] ? null : $view);

    Panel::make('admin')->pages([Page::make('reports')->content([
        Section::make()->key('reports')->schema($body),
        Text::make('Total')->key('total')->lazyLoaded()->lazyLoadingPlaceholder($view),
        Text::make('Other')->key('other')->lazyLoaded()->lazyLoadingPlaceholder($view)->lazyLoadingPlaceholder(null),
        Section::make()->key('default')->schema((clone $body)->loadingPlaceholder(null)),
    ])])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.lazyLoaded.placeholder', '<div>Loading</div>')
        ->assertJsonPath('props.page.schema.1.lazyLoaded.placeholder', '<div>Loading</div>')
        ->assertJsonPath('props.page.schema.2.lazyLoaded', ['target' => 'component'])
        ->assertJsonPath('props.page.schema.3.lazyLoaded', ['target' => 'schema']);
});

it('rejects lazy page, form and display item roots before evaluating callbacks', function (): void {
    $schema = Schema::make()->components([Text::make('Report')])->lazyLoaded(static fn (): never => throw new RuntimeException('Unexpected callback'));

    expect(static fn () => Page::make('reports')->content($schema)->validate())->toThrow(LogicException::class, 'keyed owner')
        ->and(static fn () => Schema::validate([Form::make('editor')->schema($schema)]))->toThrow(LogicException::class, 'keyed owner')
        ->and(static fn () => Schema::validate([RepeatableEntry::make('reports')->schema($schema)]))->toThrow(LogicException::class, 'keyed owner');
});

it('excludes lazy components from reusable item templates until reset', function (): void {
    $section = Section::make()->key('report')->lazyLoaded();

    expect($section->supportsLocalItems(false))->toBeFalse()
        ->and($section->lazyLoaded(false)->supportsLocalItems(false))->toBeTrue();
});
