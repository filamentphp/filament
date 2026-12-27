<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\SimplePage;

it('resolves `getHeaderActions()` and keeps content keys independent', function (): void {
    $page = new class('reports') extends Page
    {
        public function getHeaderActions(): array
        {
            return [ActionGroup::make('tools')->actions(parent::getHeaderActions())];
        }
    };

    Panel::make('admin')->pages([$page
        ->headerActions([Action::make('archive')])
        ->headerActions([Action::make('export')->action(static fn (): string => 'Header')])
        ->content([Action::make('export')->action(static fn (): string => 'Content')]),
    ])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.header')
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
        ->header([$summary, Action::make('export')->action(static fn (): string => 'Ready')])
        ->headerActions([Action::make('archive')->action(static fn (): string => 'Archived')])
        ->content(Schema::make()->dense()->components([$summary])),
    ])->register();

    $this->get('/admin/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.heading', 'Reports')
        ->assertJsonPath('props.page.header.0.key', 'header.summary')
        ->assertJsonPath('props.page.header.1.key', 'header.export')
        ->assertJsonPath('props.page.headerLayout.columns.lg', 2)
        ->assertJsonMissingPath('props.page.headerActions')
        ->assertJsonMissingPath('props.page.schema.0.key')
        ->assertJsonPath('props.page.schemaLayout', ['gap' => 'compact']);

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

it('does not expose a panel header on simple pages', function (): void {
    Panel::make('admin')->pages([SimplePage::make('join')->header([Action::make('send')->action(static fn (): string => 'Sent')])])->register();

    $this->get('/admin/join', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.header');
    $this->postJson('/admin/join', ['component' => 'header.send', 'method' => 'action'])->assertNotFound();
});
