<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;

it('defers display work and rechecks the parent before loading', function (): void {
    $report = (object) ['visible' => true, 'reads' => 0];
    Panel::make('admin')->pages([Page::make('reports')->content([
        Section::make('Reports')->key('reports')->visible(static fn (): bool => $report->visible)
            ->schema(Schema::make()->lazyLoaded(static fn (): bool => true)
                ->loadingPlaceholder(static fn () => new HtmlString('<div>Report</div>'))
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
