<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Components\HeaderActions;
use Filament\Tables\Components\Toolbar;
use Filament\Tables\Table;
use Filament\Testing\TestPage;
use PHPUnit\Framework\AssertionFailedError;

use function Filament\Testing\page;

it('runs grouped header and toolbar actions without a row and refreshes the filtered table', function (): void {
    $projects = [];
    $table = Table::make()->key('projects')->columns([TextColumn::make('name')])
        ->filters([Filter::make('active')])
        ->records(static function () use (&$projects): array {
            return $projects;
        })
        ->headerActions([Action::make('removed')])
        ->headerActions(ActionGroup::make('tools')->actions([
            Action::make('create')->schema([TextInput::make('name')->required()])
                ->accessTableFilters(static fn (): bool => true)
                ->action(static function (array $data, array $tableFilters, ?Record $record = null) use (&$projects): void {
                    expect($record)->toBeNull()->and($tableFilters)->toBe(['active' => true]);
                    $projects['p7'] = $data;
                }),
        ]))
        ->pushToolbarActions([Action::make('clear')->accessTableFilters()->accessTableFilters(false)
            ->action(static function (?array $tableFilters = null) use (&$projects): void {
                expect($tableFilters)->toBeNull();
                $projects = [];
            })]);
    Panel::make('admin')->pages([Page::make('projects')->content([$table])])->register();

    page($this, '/admin/projects')->filterTable('active')
        ->assertActionDoesNotExist(TestAction::make('removed')->table())
        ->callAction(TestAction::make('create')->table(), data: ['name' => 'Oak'])
        ->assertTableColumnStateSet('name', 'Oak', record: 'p7')
        ->callAction(TestAction::make('clear')->table(), arguments: ['tableFilters' => ['active' => false]])
        ->assertCountTableRecords(0);
});

it('runs an action inside a custom table toolbar with the owning table filters', function (): void {
    $reviewed = false;
    $tasks = Table::make()->key('tasks')->columns([TextColumn::make('name')])
        ->records(static fn (): array => [])
        ->headerActions([Action::make('assign')])
        ->header([HeaderActions::make()]);
    $table = Table::make()->key('projects')->columns([TextColumn::make('name')])
        ->filters([Filter::make('active')])->records(static fn (): array => [])
        ->headerActions([Action::make('unplaced')])
        ->header(static function (Table $component) use (&$reviewed, $tasks): array {
            if ($reviewed) {
                return [Action::make('publish'), (clone $tasks)->key('reviewed')];
            }

            return [$tasks, Toolbar::make([
                Action::make('review')->accessTableFilters()
                    ->action(static function (array $tableFilters) use ($component, &$reviewed): array {
                        $reviewed = true;

                        return [$component->getKey(), $tableFilters];
                    }),
            ])];
        });
    Panel::make('admin')->pages([Page::make('projects')->content([$table])])->register();

    page($this, '/admin/projects')
        ->table('projects.header.tasks')->assertActionExists(TestAction::make('assign')->table())
        ->table('projects')->filterTable('active')
        ->assertActionDoesNotExist(TestAction::make('unplaced')->table())
        ->assertActionDoesNotExist(TestAction::make('assign')->table())
        ->callAction(TestAction::make('review')->table())
        ->assertActionDoesNotExist(TestAction::make('review')->table())
        ->assertActionExists(TestAction::make('publish')->table())
        ->table('projects.header.reviewed')->assertActionExists(TestAction::make('assign')->table())
        ->response->assertJsonPath('result', ['projects', ['active' => true]]);
});

it('targets the rendered record throughout an action dialog and refreshes the table', function (): void {
    $projects = ['p.7' => ['name' => 'Oak'], 'p2' => ['name' => 'Ash']];
    $table = Table::make()->key('projects')->columns([TextColumn::make('name')])
        ->records(static function () use (&$projects): array {
            return $projects;
        })
        ->recordActions([
            Action::make('start')->action(static function (Action $action): void {
                $action->replace('edit', ['source' => 'start']);
            }),
            Action::make('edit')->schema([TextInput::make('name')->required()])
                ->fillForm(static fn (Record $record): array => $record->attributes)
                ->action(static function (Record $record, array $data) use (&$projects): void {
                    $projects[$record->key] = $data;
                }),
            ActionGroup::make('more')->actions([
                Action::make('archive')->requiresConfirmation()
                    ->hidden(static fn (Record $record): bool => $record->key === 'p2')
                    ->action(static function (Record $record) use (&$projects): void {
                        unset($projects[$record->key]);
                    }),
            ]),
        ]);
    Panel::make('admin')->pages([Page::make('projects')->content([$table])])->register();

    $edit = TestAction::make('edit')->table('p.7');
    page($this, '/admin/projects')
        ->assertActionHidden(TestAction::make('archive')->table('p2'))
        ->callAction(TestAction::make('start')->table('p.7'))
        ->assertActionMounted($edit->arguments(['source' => 'start']))
        ->assertActionNotMounted(TestAction::make('edit')->table('p2'))
        ->assertSchemaStateSet(['name' => 'Oak'])
        ->fillForm(['name' => 'Pine'])->callMountedAction()->assertActionOutcome('success')
        ->assertTableColumnStateSet('name', 'Pine', record: 'p.7')
        ->callAction(TestAction::make('archive')->table('p.7'), arguments: ['key' => 'p2'])
        ->assertCanNotSeeTableRecords(['p.7'])->assertCanSeeTableRecords(['p2']);
});

it('checks exact record keys and their relative order on the current page', function (): void {
    $table = Table::make()->key('open')->columns([
        TextColumn::make('name')->formatStateUsing(static fn (string $state): string => strtoupper($state)),
        TextColumn::make('tags')->state(['One', 'Skip', 'Two'])->formatStateUsing(static fn (string $state): string => $state === 'Skip' ? '' : $state),
    ])->records(static fn (): array => [
        '01' => ['name' => 'Launch'],
        0 => ['name' => 'Launch'],
        10 => ['name' => 'Review'],
    ]);
    $closed = Table::make()->key('closed')->columns([TextColumn::make('name')])->records(static fn (): array => []);
    Panel::make('admin')->pages([Page::make('projects')->content([$table, $closed])])->register();

    $page = page($this, '/admin/projects');
    expect(fn (): TestPage => $page->assertCountTableRecords(0))->toThrow(AssertionFailedError::class);

    $page->table('closed')->assertCountTableRecords(0)
        ->table('open')
        ->assertTableColumnExists('name', static fn (array $props): bool => $props['label'] === 'Name')
        ->assertTableColumnVisible('tags')
        ->assertTableColumnDoesNotExist('budget')
        ->assertTableColumnStateSet('name', 'REVIEW', record: 10)
        ->assertTableColumnStateNotSet('name', 'Review', record: 10)
        ->assertTableColumnStateSet('tags', ['One', 'Two'], record: '01')
        ->assertCanSeeTableRecords([10, '01', 0])
        ->assertCanSeeTableRecords(['01', 10], inOrder: true)
        ->assertCanNotSeeTableRecords([1]);

    expect(fn (): TestPage => $page->assertCanSeeTableRecords([1]))->toThrow(AssertionFailedError::class)
        ->and(fn (): TestPage => $page->assertTableColumnStateNotSet('name', 'Review', record: 1))->toThrow(AssertionFailedError::class)
        ->and(fn (): TestPage => $page->assertTableColumnStateSet('name', 'Launch', record: '01'))->toThrow(AssertionFailedError::class)
        ->and(fn (): TestPage => $page->assertCanSeeTableRecords([10, 0], inOrder: true))->toThrow(AssertionFailedError::class)
        ->and(fn (): TestPage => $page->assertCanNotSeeTableRecords(['01']))->toThrow(AssertionFailedError::class);
});

it('distinguishes removing filters from restoring defaults inside a form', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])->filters([
        Filter::make('active')->default()->modifyFormFieldUsing(static fn (Checkbox $field): Checkbox => $field->key('featured')),
        Filter::make('private')->default()->modifyFormFieldUsing(static fn (Checkbox $field): Checkbox => $field->hidden()),
        Filter::make('public')->modifyFormFieldUsing(static fn (Checkbox $field): Checkbox => $field->hidden(Expression::state('private')->is(true))),
        Filter::make('cost')->form([TextInput::make('from')->integer(), TextInput::make('until')->integer()]),
    ])->records(static function (array $filters, Context $context): array {
        $rows = [1 => ['name' => $context->getString('name')], 2 => ['name' => 'Review']];

        if ($filters['active'] ?? false) {
            unset($rows[2]);
        }

        if (isset($filters['cost']['from'])) {
            unset($rows[1]);
        }

        return $rows;
    });
    Panel::make('admin')->pages([Page::make('projects')->content([
        Form::make('edit')->schema([
            TextInput::make('name')->default('Launch')->live()->partiallyRenderComponentsAfterStateUpdated(['title']),
            TextInput::make('title')->live(),
            $table,
        ]),
    ])])->register();

    $page = page($this, '/admin/projects')
        ->assertTableFilterExists('active', static fn (array $props): bool => $props['label'] === 'Active')
        ->assertTableFilterHidden('private')
        ->assertTableFilterVisible('public')
        ->assertCountTableRecords(1)
        ->filterTable('cost', ['from' => 10, 'until' => 20])->assertCountTableRecords(0)
        ->fillForm(['title' => 'Draft'])->assertCountTableRecords(0)
        ->removeTableFilter('active')->assertCanSeeTableRecords([2])
        ->removeTableFilter('cost', 'from')->assertCountTableRecords(2)
        ->fillForm(['name' => 'Revised'])->assertTableColumnStateSet('name', 'Launch', record: 1)
        ->filterTable('active')->assertCountTableRecords(1)
        ->assertTableColumnStateSet('name', 'Revised', record: 1)
        ->removeTableFilters()->assertCountTableRecords(2)
        ->resetTableFilters()->assertCountTableRecords(1)
        ->assertSchemaStateSet(['title' => 'Draft']);

    expect(fn (): TestPage => $page->assertTableFilterExists('featured'))->toThrow(AssertionFailedError::class)
        ->and(fn (): TestPage => $page->filterTable('private'))->toThrow(AssertionFailedError::class);
    $page->filterTable('cost', ['from' => 'invalid'])->response->assertUnprocessable();
    expect(fn (): TestPage => $page->assertCountTableRecords(1))->toThrow(AssertionFailedError::class, 'HTTP 422');
});

it('keeps incomplete filter defaults in the draft when sorting', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')->sortable()])->filters([
        Filter::make('active'),
        Filter::make('cost')->form([TextInput::make('from')->required(), TextInput::make('until')->default('30')]),
    ])->records(static fn (): array => [1 => ['name' => 'Launch']]);
    Panel::make('admin')->pages([Page::make('projects')->content([
        Form::make('edit')->schema([TextInput::make('title')->live(), $table]),
    ])])->register();

    page($this, '/admin/projects')->sortTable('name')->assertOk()
        ->filterTable('active')->response->assertUnprocessable();
    page($this, '/admin/projects')->sortTable('name')->fillForm(['title' => 'Draft'])->assertOk()
        ->filterTable('active')->response->assertUnprocessable();
});
