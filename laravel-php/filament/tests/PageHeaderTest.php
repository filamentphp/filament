<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Pages\Login;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\SimplePage;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

it('keeps a plain heading on simple login cards with a custom `getHeading()`', function (): void {
    $login = new class extends Login
    {
        public function getHeading(): ?HtmlString
        {
            return request()->has('welcome') ? new HtmlString('<strong>Welcome back</strong>') : null;
        }
    };
    Panel::make('staff')->login($login->title('Sign in'))->canAccessPanel(true)->register();

    $heading = 'props.page.schema.0.schema.0.schema.0.props.heading';
    $this->get('/staff/login?welcome=1', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath($heading, 'Welcome back');
    $this->get('/staff/login', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath($heading, 'Sign in');
});

it('only resolves heading text when rendering the page', function (): void {
    $page = new class('reports') extends Page
    {
        public function getHeading(): ?string
        {
            return request()->query('title');
        }

        public function getSubheading(): HtmlString
        {
            $year = request()->query('year') ?? throw new LogicException('Missing year');

            return new HtmlString('<strong>' . e($year) . '</strong>');
        }
    };

    Panel::make('admin')->pages([$page
        ->heading([Action::make('unused')->action(static fn (): string => 'Unused')])
        ->subheading(['Unused'])
        ->content([
            Form::make('editor')
                ->subject(static fn (): stdClass => (object) ['title' => 'Original'])
                ->subjectKey('reports.7')
                ->fillUsing(static fn (stdClass $subject): array => ['title' => $subject->title])
                ->protectAgainstConflicts()
                ->schema([TextInput::make('title'), Action::make('refresh')->refreshForm()])
                ->submitUsing(static fn (): never => throw new LogicException('Unexpected submission')),
        ])
        ->footer([Action::make('export')->action(static fn (): string => 'Ready')]),
    ])->register();

    $this->get('/admin/reports?year=2026', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.heading', 'Reports')
        ->assertJsonMissingPath('props.page.headingSchema')
        ->assertJsonPath('props.page.subheadingSchema.0.props.content.plain', '2026');
    $this->get('/admin/reports?year=2026&title=Sales', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.heading', 'Sales');
    $this->postJson('/admin/reports', ['component' => 'heading.unused', 'method' => 'action'])->assertNotFound();
    $this->postJson('/admin/reports', ['component' => 'footer.export', 'method' => 'action'])->assertOk();
});

it('resolves breadcrumb callbacks on the current request and restores page defaults', function (): void {
    $page = Page::make('reports')->breadcrumb('Reports');
    expect($page->breadcrumbs([])->getBreadcrumbs())->toBe([])
        ->and($page->breadcrumbs(null)->getBreadcrumbs())->toBe(['Reports']);

    Panel::make('admin')->pages([$page->breadcrumbs(static fn (Page $page, Request $request): array => [
        '/admin/reports' => new HtmlString('<strong>' . $page->getTitle() . '</strong>'),
        $request->query('year'),
    ])])->register();

    foreach (['2025', '2026'] as $year) {
        $this->get('/admin/reports?year=' . $year, ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.breadcrumbs.0.label.plain', 'Reports')
            ->assertJsonPath('props.page.breadcrumbs.1.label', $year);
    }
});

it('resolves `getHeaderActions()` and keeps content keys independent', function (): void {
    $page = new class('reports') extends Page
    {
        public function getHeaderActions(): array
        {
            return [ActionGroup::make('tools')->actions(parent::getHeaderActions())];
        }
    };

    $actions = Schema::end([Action::make('export')->action(static fn (): string => 'Header')]);
    Panel::make('admin')->pages([$page
        ->headerActions([Action::make('archive')])
        ->headerActions($actions)
        ->content([Action::make('export')->action(static fn (): string => 'Content')]),
    ])->register();
    $actions->components([]);

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.header')
        ->assertJsonPath('props.page.headerActionsLayout.alignment', 'end')
        ->assertJsonCount(1, 'props.page.headerActions.0.schema')
        ->assertJsonPath('props.page.headerActions.0.schema.0.key', 'headerActions.tools.export')
        ->assertJsonCount(1, 'props.page.schema')
        ->assertJsonPath('props.page.schema.0.key', 'export');

    foreach (['headerActions.tools.export' => 'Header', 'export' => 'Content'] as $key => $result) {
        $this->postJson('/admin/reports', ['component' => $key, 'method' => 'action'])
            ->assertOk()->assertJsonPath('result', $result);
    }
});

it('isolates `configureHeader()` changes and replaces the default actions on both GET and POST', function (): void {
    $page = new class('reports') extends Page
    {
        public function configureHeader(Schema $schema): Schema
        {
            $schema->getComponents()[0]->key('summary');

            return $schema->columns(2);
        }
    };
    $summary = Text::make('Quarterly reports');
    Panel::make('admin')->pages([$page
        ->heading('Reports')
        ->breadcrumbs(['Reports'])
        ->header([$summary, Action::make('export')->action(static fn (): string => 'Ready')])
        ->headerActions([Action::make('archive')->action(static fn (): string => 'Archived')])
        ->footer([Action::make('export')->action(static fn (): string => 'Footer')])
        ->content(Schema::make()->columns(static fn (Schema $schema): int => count($schema->getComponents()))->components([$summary])),
    ])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.heading', 'Reports')
        ->assertJsonPath('props.page.header.0.key', 'header.summary')
        ->assertJsonPath('props.page.header.1.key', 'header.export')
        ->assertJsonPath('props.page.headerLayout.columns.lg', 2)
        ->assertJsonMissingPath('props.page.headerActions')
        ->assertJsonMissingPath('props.page.breadcrumbs')
        ->assertJsonPath('props.page.footer.0.key', 'footer.export')
        ->assertJsonMissingPath('props.page.schema.0.key')
        ->assertJsonPath('props.page.schemaLayout.columns.lg', 1);

    $this->postJson('/admin/reports', ['component' => 'header.export', 'method' => 'action'])
        ->assertOk()->assertJsonPath('result', 'Ready');
    $this->postJson('/admin/reports', ['component' => 'headerActions.archive', 'method' => 'action'])->assertNotFound();
});

it('submits a direct form from a replacement header', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('reports')->header([
        Form::make('filter')->submitDirectly()->schema([TextInput::make('year')])
            ->submitUsing(static function (array $data) use (&$submitted): void {
                $submitted = $data;
            }),
    ])])->register();

    $this->withHeader('X-Filament-Form', 'header.filter')->postJson('/admin/reports', ['year' => '2026'])->assertRedirect();
    expect($submitted)->toBe(['year' => '2026']);
});

it('validates header keys with the rest of the page', function (): void {
    Page::make('reports')->header([Text::make('Title')->key('title')])->content([Text::make('Body')->key('header.title')])->validate();
})->throws(LogicException::class, 'More than one component has the key [header.title]');

it('requires a keyed component for lazy loading inside a page area', function (): void {
    Page::make('reports')->footer(Schema::center('Totals')->lazyLoaded())->validate();
})->throws(LogicException::class, 'A lazy child schema requires a keyed owner');

it('does not expose a panel header on simple pages', function (): void {
    Panel::make('admin')->pages([SimplePage::make('join')->header([Action::make('send')->action(static fn (): string => 'Sent')])])->register();

    $this->get('/admin/join', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.header');
    $this->postJson('/admin/join', ['component' => 'header.send', 'method' => 'action'])->assertNotFound();
});
