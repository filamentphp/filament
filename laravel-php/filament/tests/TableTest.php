<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Record;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use function Filament\Testing\page;

it('renders record actions in their disabled parent and nested state scope', function (bool $disabledForm): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => ['p7' => ['name' => 'Oak']])
        ->modifyUngroupedRecordActionsUsing(static fn (Table $table, Action $button): Action => $button->label(static fn (Get $get): string => $get('title') ?? 'Missing'))
        ->recordActions([Action::make('inspect')->url('/inspect')])->recordAction('inspect');
    $section = Section::make('Details')->key('details')->statePath('details')->disabled(! $disabledForm)->schema([TextInput::make('title')->default('Inspect'), $table]);
    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->disabled($disabledForm)->schema([$section])])])->register();
    $this->postJson('/admin/overview', ['component' => 'edit.details.table', 'form' => 'edit', 'method' => 'getRecords', 'state' => ['details' => ['title' => 'Inspect']]])
        ->assertOk()->assertJsonPath('result.records.0.recordActions.0.props.label', 'Inspect')
        ->assertJsonPath('result.records.0.recordActions.0.props.disabled', true)
        ->assertJsonMissingPath('result.records.0.recordAction');
})->with([true, false]);

it('keeps the row target when a form expression can enable it without a request', function (string $title): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => ['p7' => ['name' => 'Oak']])
        ->recordActions([Action::make('inspect')->url('/inspect')
            ->hidden(Expression::state('title')->is('Hidden'))
            ->disabled(Expression::state('title')->is('Locked'))])
        ->recordAction('inspect');
    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->schema([TextInput::make('title'), $table])])])->register();
    $this->postJson('/admin/overview', ['component' => 'edit.table', 'form' => 'edit', 'method' => 'getRecords', 'state' => ['title' => $title]])
        ->assertOk()->assertJsonPath('result.records.0.recordAction', 'edit.table.recordActions-7037.inspect');
})->with(['Hidden', 'Locked']);

it('resolves `refreshForm()` from record actions against their enclosing and sibling forms', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => ['p7' => ['name' => 'Oak']]);
    $editor = Form::make('editor')
        ->subject(static fn (): stdClass => (object) ['title' => 'Original'])
        ->subjectKey('articles.7')
        ->fillUsing(static fn (stdClass $subject): array => ['title' => $subject->title])
        ->protectAgainstConflicts()
        ->schema([TextInput::make('title'), (clone $table)->recordActions([Action::make('refresh')->refreshForm()])])
        ->submitUsing(static fn (): never => throw new RuntimeException('Unexpected submission'));

    Panel::make('admin')->pages([Page::make('overview')->content([
        $table->recordActions([Action::make('refresh')->refreshForm('editor')]),
        $editor,
    ])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.recordActions.0.props.refreshForm.form', 'editor')
        ->assertJsonPath('props.page.schema.1.schema.1.props.records.0.recordActions.0.props.refreshForm.form', true);
});

it('allows a record action to remove its own row from a table inside a form', function (): void {
    $projects = ['p7' => ['name' => 'Oak']];
    $table = Table::make()->columns([TextColumn::make('name')])
        ->records(static function () use (&$projects): array {
            return $projects;
        })
        ->recordActions([
            Action::make('archive')
                ->subject(new Record('p8', ['name' => 'Pine']))
                ->label(static fn (Record $record): string => 'Archive ' . $record->attributes['name'])
                ->action(static function (Record $record) use (&$projects): string {
                    unset($projects[$record->key]);

                    return $record->attributes['name'];
                }),
        ]);
    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->schema([$table])])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.records.0.recordActions.0.props.label', 'Archive Oak');
    $request = [
        'component' => 'edit.table.recordActions-7037.archive', 'method' => 'action', 'form' => 'edit',
        'table' => ['component' => 'edit.table', 'key' => 'p7'],
    ];
    $this->postJson('/admin/overview', $request)->assertOk()->assertJsonPath('result', 'Oak');
    $this->postJson('/admin/overview', $request)->assertNotFound();
});

it('passes the applied searches and split words to `records()`', function (): void {
    $table = Table::make()->columns([
        TextColumn::make('name')->searchable(isIndividual: true, isGlobal: false)->splitIndividualSearchTerms(),
    ])->searchable()->splitSearchTerms(false)->records(static function (?string $search, array $columnSearches, array $searchWords, array $columnSearchWords): array {
        expect($search)->toBe('Oak tree')->and($searchWords)->toBe(['Oak tree'])
            ->and($columnSearches)->toBe(['name' => '0 "New York"'])
            ->and($columnSearchWords)->toBe(['name' => ['0', 'New York']]);

        return [];
    });
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => [
        'search' => '  Oak tree ', 'columnSearches' => ['name' => '0 "New York"', 'unknown' => 'x'],
    ]])->assertUnprocessable();
    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => [
        'search' => '  Oak tree ', 'columnSearches' => ['name' => '0 "New York"'],
    ]])->assertOk()->assertJsonPath('result.search', 'Oak tree')->assertJsonPath('result.columnSearches.name', '0 "New York"');
});

it('remembers applied columns only for the same user and table and reconciles the current definition', function (): void {
    $table = static fn (string $key): Table => Table::make()->key($key)
        ->columns([
            TextColumn::make('name')->toggleable(static fn (): bool => request()->hasHeader('X-Optional'), isToggledHiddenByDefault: static fn (Table $table): bool => $table->getKey() === 'first'),
            TextColumn::make('status')->toggleable(static fn (TextColumn $column, Table $table): bool => ($column->getName() === 'status') && ($table->getKey() === 'first') && ! request()->hasHeader('X-Fixed')),
            TextColumn::make('team')->toggleable(isToggledHiddenByDefault: true)->toggleable(),
        ])
        ->reorderableColumns(static fn (Table $table): bool => $table->getKey() === 'first')
        ->deferColumnManager(false)
        ->persistColumnsInSession(static fn (): bool => ! request()->hasHeader('X-Temporary'))
        ->records(static fn (): array => [['name' => 'Oak', 'status' => 'Open', 'team' => 'Design']]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table('first'), $table('second')])])->register();
    $first = new GenericUser(['id' => 1]);
    $this->actingAs($first);
    $request = ['component' => 'first', 'method' => 'getRecords'];
    $state = ['reordered' => true, 'columns' => [['name' => 'team', 'visible' => true], ['name' => 'status', 'visible' => false]]];
    $this->postJson('/admin/overview', $request + ['arguments' => ['columnManager' => $state]])->assertOk()
        ->assertJsonPath('result.columnManager.deferred', false)->assertJsonPath('result.columns.*.name', ['team', 'name']);
    $visit = fn (array $headers = []) => $this->get('/admin/overview', ['X-Inertia' => 'true'] + $headers)->assertOk();
    $visit()->assertJsonPath('props.page.schema.0.props.columns.*.name', ['team', 'name'])
        ->assertJsonPath('props.page.schema.1.props.columns.*.name', ['name', 'status', 'team']);
    $visit(['X-Fixed' => '1'])->assertJsonPath('props.page.schema.0.props.columns.*.name', ['team', 'status', 'name']);
    $visit(['X-Optional' => '1'])->assertJsonPath('props.page.schema.0.props.columns.*.name', ['team']);
    $visit(['X-Temporary' => '1'])->assertJsonPath('props.page.schema.0.props.columns.*.name', ['name', 'status', 'team']);
    $this->postJson('/admin/overview', $request + ['arguments' => ['columnState' => ['reordered' => false, 'columns' => [['name' => 'team', 'visible' => false]]]]], ['X-Temporary' => '1'])
        ->assertOk()->assertJsonPath('result.columns.*.name', ['name', 'status']);
    $this->actingAs(new GenericUser(['id' => 2]));
    $visit()->assertJsonPath('props.page.schema.0.props.columns.*.name', ['name', 'status', 'team']);
    $this->actingAs($first);
    $this->postJson('/admin/overview', $request)->assertJsonPath('result.columns.*.name', ['team', 'name']);
    $this->postJson('/admin/overview', $request + ['arguments' => ['columnManager' => null]])->assertOk();
    $visit()->assertJsonPath('props.page.schema.0.props.columns.*.name', ['name', 'status', 'team']);
});

it('refreshes a table or a parent containing it with `poll()`', function (bool $onParent): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [['id' => 1, 'name' => 'Oak']]);
    $target = $onParent ? Section::make('Projects')->key('projects')->schema([$table]) : $table->key('projects');

    Panel::make('admin')->pages([Page::make('overview')->content([$target->poll('10s')])])->register();
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'filament:refresh'])
        ->assertOk()->assertJsonPath('result.key', 'projects')->assertJsonPath('result.pollingInterval', 10000);
})->with([true, false]);

it('requires one standalone data source and can clear `query()` before using `records()`', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])
        ->query(static fn (): never => throw new LogicException('Query ran during validation.'))
        ->paginationMode(PaginationMode::Cursor)
        ->records(static function (PaginationMode $paginationMode): array {
            expect($paginationMode)->toBe(PaginationMode::Default);

            return [];
        });

    expect(fn () => $table->validate())->toThrow(LogicException::class, 'A table needs columns and either a query or custom records.');
    Panel::make('admin')->pages([Page::make('overview')->content([$table->query(null)])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.records', []);
});

it('resolves a customized empty state and dispatches its footer methods without reloading records', function (): void {
    $loads = 0;
    $table = Table::make()
        ->columns([TextColumn::make('name')])
        ->records(static function () use (&$loads): array {
            $loads++;

            return [];
        })
        ->emptyStateHeading(static fn (Table $table): string => 'Empty ' . $table->getKey())
        ->emptyState(static fn (EmptyState $emptyState): EmptyState => $emptyState->footer(
            Text::make('Help')->key('help')->methods(['instructions' => Method::make(static fn (): string => 'Add a project.')]),
        ));

    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.heading', 'Empty table');
    $this->postJson('/admin/overview', ['component' => 'table.emptyState.footer.help', 'method' => 'instructions'])
        ->assertOk()->assertJsonPath('result', 'Add a project.');
    expect($loads)->toBe(1);
});

it('refreshes the empty state with current form values when loading an empty page', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [])
        ->statePath('projects')
        ->emptyStateHeading(static fn (Get $get): string => 'No projects for ' . $get('team'))
        ->emptyState(static fn (EmptyState $default, Get $get): EmptyState => $default->description($get('team')));

    Panel::make('admin')->pages([Page::make('overview')->content([
        Form::make('edit')->schema([TextInput::make('team'), $table]),
    ])])->register();

    $this->postJson('/admin/overview', [
        'component' => 'edit.table', 'form' => 'edit', 'method' => 'getRecords', 'state' => ['team' => 'Design'],
    ])->assertOk()->assertJsonPath('result.emptyState.0.key', 'edit.table.emptyState')
        ->assertJsonPath('result.emptyState.0.schema.0.props.heading', 'No projects for Design')
        ->assertJsonPath('result.emptyState.0.schema.0.props.description', 'Design');
});

it('rejects an inline empty state form inside another form', function (bool $dynamic): void {
    $this->withoutExceptionHandling();
    $create = Form::make('create')->schema([TextInput::make('name')]);
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [])
        ->emptyState($dynamic ? static fn (): Form => $create : $create);

    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->schema([$table])])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true']);
})->with([false, true])->throws(LogicException::class, 'This slot cannot nest a form inside another form.');

it('rejects fields that would participate in a surrounding form even when the table has records', function (bool $dynamic): void {
    $this->withoutExceptionHandling();
    $emptyState = EmptyState::make('No projects')->footer(Section::make()->schema([TextInput::make('note')->required()]));
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [['name' => 'Oak']])
        ->emptyState($dynamic ? static fn (): EmptyState => $emptyState : $emptyState);

    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->schema([$table])])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true']);
})->with([false, true])->throws(LogicException::class, 'This slot cannot contain fields bound to the surrounding form.');

it('resolves the filter layout and visibility for each table read', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])
        ->filters([Filter::make('featured')->default()->indicateUsing(static fn (): array => ['Featured', 'Recommended'])], layout: 'modal')
        ->records(static fn (): array => []);

    expect($table->getFiltersLayout(app(Context::class)))->toBe(FiltersLayout::Modal);
    $table->filtersLayout(static fn (Table $table): FiltersLayout => $table->getKey() === 'table' ? FiltersLayout::AboveContent : FiltersLayout::Dropdown)
        ->filtersFormColumns(static fn ($table): array => ['md' => 2, 'xl' => $table->getKey() === 'table' ? 3 : 4])
        ->deferFilters(static fn (): bool => false)
        ->hiddenFilterIndicators(static fn (): bool => true);

    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.filtersLayout', 'above_content')
        ->assertJsonPath('result.filtersFormColumns', ['md' => 2, 'xl' => 3])
        ->assertJsonPath('result.deferredFilters', false)
        ->assertJsonPath('result.hiddenFilterIndicators', true)
        ->assertJsonMissingPath('result.filterIndicators')
        ->assertJsonPath('result.filterIndicatorCounts.featured', 2)
        ->assertJsonPath('result.appliedFilters.featured', true);
});

it('customizes the filters trigger and modal without replacing the filters', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])
        ->filters([TextFilter::make('name')], layout: FiltersLayout::Modal)
        ->filtersTriggerAction(static fn (Action $action): Action => $action->button()->label('Refine')
            ->disabled(Expression::state('title')->is('Locked'))
            ->modal(Modal::make()->slideOver()->cancelAction(static fn (): never => throw new LogicException('The table owns the footer.'))))
        ->records(static fn (): array => []);

    Panel::make('admin')->pages([Page::make('overview')->content([Form::make('edit')->schema([TextInput::make('title'), $table])])])->register();
    $this->postJson('/admin/overview', ['component' => 'edit.table', 'form' => 'edit', 'method' => 'getRecords', 'state' => ['title' => 'Locked']])->assertOk()
        ->assertJsonPath('result.filtersTriggerAction.props.label', 'Refine')
        ->assertJsonPath('result.filtersTriggerAction.props.trigger', 'button')
        ->assertJsonPath('result.filtersTriggerAction.props.disabled', true)
        ->assertJsonPath('result.filtersTriggerAction.expressions.disabled.eq.0.state', 'title')
        ->assertJsonPath('result.filtersTriggerAction.modal.props.slideOver', true)
        ->assertJsonPath('result.filters.0.props.name', 'name');
});

it('passes validated filter defaults to `records()` on initial load and reset only', function (): void {
    $selections = [];
    $table = Table::make()->columns([TextColumn::make('name'), TextColumn::make('status'), TextColumn::make('category')])
        ->filters([
            TextFilter::make('name')->default('Oak')->default(null),
            SelectFilter::make('status')->options([0 => 'Open', 1 => 'Closed'])->default(static fn (SelectFilter $filter, Table $table): int => $filter->getName() === 'status' && $table->getKey() === 'orders' ? 0 : 1),
            SelectFilter::make('category')->options(['active' => 'Active'])->default('archived'),
            Filter::make('featured')->default(static fn (): bool => true),
            Filter::make('cost')->form(static fn (): array => [TextInput::make('from')->integer()->default(0)]),
        ])
        ->records(static function (array $filters) use (&$selections): array {
            $selections[] = $filters;

            return [];
        });

    Panel::make('admin')->pages([Page::make('overview')->content([$table->key('orders')])])->register();
    $page = page($this, '/admin/overview')->assertOk()
        ->assertSchemaComponentExists('orders', checkComponentUsing: static fn (array $props): bool => $props['appliedFilters']['cost']['from'] === 0);
    $request = ['component' => 'orders', 'method' => 'getRecords'];
    $this->postJson('/admin/overview', $request + ['arguments' => ['filters' => ['cost' => ['from' => 'invalid']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.filters.cost.from');
    $this->postJson('/admin/overview', $request + ['arguments' => ['filters' => ['category' => 'archived']]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.filters.category');
    $page->removeTableFilters()->resetTableFilters()
        ->assertSchemaComponentExists('orders', checkComponentUsing: static fn (array $props): bool => $props['appliedFilters']['status'] === '0');

    $defaults = ['status' => '0', 'featured' => true, 'cost' => ['from' => 0]];
    expect($selections)->toEqual([$defaults, [], $defaults]);
});

it('passes only validated rule settings and resolved attributes to `records()`', function (): void {
    $selections = [];
    $table = Table::make()->columns([TextColumn::make('name')])
        ->filters([QueryBuilder::make()->constraints([
            Constraint::make('title')->attribute('name')->attributeLabel(static fn (bool $isInverse): string => $isInverse ? 'Excluded title' : 'Title')->operators([
                Operator::make('longerThan')
                    ->form([TextInput::make('length')->required()->integer()])
                    ->summary(static fn (Constraint $constraint, array $settings): string => $constraint->getAttributeLabel() . ' longer than ' . $settings['length']),
            ]),
        ])])->records(static function (array $filters) use (&$selections): array {
            $selections[] = $filters;

            return [];
        });
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $read = fn (string $length) => $this->postJson('/admin/overview', [
        'component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => [
            'boolean' => 'or', 'rules' => [['constraint' => 'title', 'operator' => 'longerThan', 'settings' => ['length' => $length]]],
        ]]],
    ]);
    $read('bad')->assertUnprocessable()->assertJsonValidationErrors('arguments.filters.queryBuilder.rules.0.settings.length');
    $read('4')->assertOk()->assertJsonPath('result.filterIndicators.0.label', 'Title longer than 4')
        ->assertJsonMissingPath('result.appliedFilters.queryBuilder.rules.0.attribute');
    expect($selections)->toBe([['queryBuilder' => ['boolean' => 'or', 'rules' => [
        ['constraint' => 'title', 'attribute' => 'name', 'operator' => 'longerThan', 'settings' => ['length' => 4]],
    ]]]]);
});

it('displays native dates in `TextColumn` and passes them unchanged to `formatStateUsing()`', function (): void {
    $published = Carbon::parse('2026-03-04 05:06:07+02:00');
    $table = Table::make()
        ->columns([
            TextColumn::make('published_at'),
            TextColumn::make('expires_at')->state(new DateTimeImmutable('2026-04-05 06:07:08+02:00')),
            TextColumn::make('day')->state($published)->formatStateUsing(static fn (Carbon $state): string => $state->format('j M')),
            TextColumn::make('timestamp')->state('2026-03-04T05:06:07+02:00'),
        ])
        ->records(static fn (): array => [['published_at' => $published]]);

    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.state', '2026-03-04 05:06:07')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.1.props.state', '2026-04-05 06:07:08')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.2.props.state', '4 Mar')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.3.props.state', '2026-03-04T05:06:07+02:00');
});

it('passes only validated provider cursors to custom `records()`', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')])->paginated([1])->paginationMode(PaginationMode::Cursor)
        ->records(static function (PaginationMode $paginationMode, int | string $page, int $recordsPerPage): CursorPaginator {
            expect($paginationMode)->toBe(PaginationMode::Cursor);
            $cursor = is_string($page) ? Cursor::fromEncoded($page) : null;
            $records = [['id' => 3, 'name' => 'Elm'], ['id' => 5, 'name' => 'Oak']];
            $paginator = new CursorPaginator(array_filter($records, static fn (array $row): bool => $row['id'] > ($cursor?->parameter('id') ?? 0)), $recordsPerPage, $cursor, ['parameters' => ['id']]);

            return $paginator->setCollection($paginator->getCollection()->keyBy('id'));
        });
    $open = Section::make('Open')->key('open')->schema([$table]);
    $closed = Section::make('Closed')->key('closed')->schema([clone $table]);
    Panel::make('admin')->pages([Page::make('overview')->content([$open, $closed]), Page::make('archive')->content([clone $open])])->register();
    $read = ['component' => 'open.table', 'method' => 'getRecords'];
    $cursor = $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props.nextCursor');
    expect($cursor)->toBeString();
    $this->postJson('/admin/overview', ['component' => 'closed.table', 'method' => 'getRecords', 'arguments' => ['cursor' => $cursor]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
    $this->postJson('/admin/archive', $read + ['arguments' => ['cursor' => $cursor]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
    $this->postJson('/admin/overview', $read + ['arguments' => ['cursor' => $cursor]])->assertOk()
        ->assertJsonPath('result.records.0.key', '5')->assertJsonPath('result.nextCursor', null);
    $this->postJson('/admin/overview', $read + ['arguments' => ['cursor' => new Cursor(['id' => 3])->encode()]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
});

it('passes the effective named order to `records()` without executing the query', function (): void {
    $table = Table::make()
        ->columns([TextColumn::make('name')->sortable(query: static fn (): never => throw new LogicException)])
        ->sort('urgent')->defaultSort('urgent', 'desc')
        ->records(static fn (string $sortColumn, string $sortDirection): array => [1 => ['name' => "{$sortColumn}:{$sortDirection}"]]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    foreach (['urgent:desc' => [], 'name:asc' => ['sort' => 'name']] as $order => $arguments) {
        $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => (object) $arguments])
            ->assertOk()->assertJsonPath('result.records.0.cells.0.props.state', $order);
    }
});

it('keeps table reads separate from the surrounding form and preserves large integer keys and cells', function (): void {
    $table = Table::make()
        ->columns([
            TextColumn::make('name')->sortable(),
            TextColumn::make('id')->state(static fn (Record $project): int => $project->key)->formatStateUsing(static fn (int $state): int => $state),
        ])
        ->filters([TextFilter::make('name')])
        ->paginated([1, 5])
        ->records(static function (array $filters, array $sort, int $page, int $recordsPerPage): LengthAwarePaginator {
            expect($filters)->toBe(['name' => 'Oak'])->and($sort)->toBe(['name', 'desc'])->and($page)->toBe(2)->and($recordsPerPage)->toBe(1);

            return new LengthAwarePaginator([9007199254740993 => ['name' => 'Oak']], 2, 1, 2);
        });

    Panel::make('admin')->pages([Page::make('overview')->content([
        Form::make('edit')->schema([TextInput::make('name'), $table]),
    ])])->register();

    $this->postJson('/admin/overview', [
        'component' => 'edit.table', 'form' => 'edit', 'method' => 'getRecords', 'state' => ['name' => 'Draft'],
        'arguments' => ['page' => 2, 'filters' => ['name' => 'Oak'], 'sort' => 'name', 'direction' => 'desc'],
    ])->assertOk()->assertJsonPath('result.records.0.key', '9007199254740993')
        ->assertJsonPath('result.records.0.cells.1.props.state', '9007199254740993')
        ->assertJsonPath('result.filters.0.type', 'text-input')->assertJsonMissingPath('state');
});

it('rejects a cell action named like a record action of the same row', function (): void {
    $table = Table::make()->columns([TextColumn::make('status')->action(Action::make('edit'))])
        ->records(static fn (): array => ['o1' => ['status' => 'Open']])
        ->recordActions([Action::make('edit')]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $this->withoutExceptionHandling()->get('/admin/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'More than one component has the key [table.recordActions-*.edit].');

it('rejects click settings on editable columns, which keep their own click', function (Closure $configure): void {
    $configure(CheckboxColumn::make('approved'));
})->throws(LogicException::class)->with([
    'url' => [static fn (CheckboxColumn $column): CheckboxColumn => $column->url('/reports')],
    'openUrlInNewTab' => [static fn (CheckboxColumn $column): CheckboxColumn => $column->openUrlInNewTab()],
    'action' => [static fn (CheckboxColumn $column): CheckboxColumn => $column->action(Action::make('review'))],
    'disabledClick' => [static fn (CheckboxColumn $column): CheckboxColumn => $column->disabledClick()],
]);

it('resolves column layout settings once per table, with the column, group and table', function (): void {
    $table = Table::make()
        ->columns([
            TextColumn::make('total')
                ->alignment(static fn (Column $column, Table $table): string => $table->getKey() === 'table' ? 'end' : 'start')
                ->verticalAlignment(static fn (Column $column): string => $column->getName() === 'total' ? 'end' : 'start')
                ->width(static fn (): int => 80)
                ->grow()
                ->headerTooltip(static fn (Column $column): string => "About {$column->getName()}"),
            TextColumn::make('status')->alignCenter(false)->verticallyAlignEnd()->verticalAlignment(null)->width('')->grow(),
            ColumnGroup::make(static fn (ColumnGroup $group): string => count($group->getColumns()) . ' amounts', [
                TextColumn::make('tax')->alignEnd()->alignment(null),
            ])->alignEnd(static fn (Table $table): bool => $table->getKey() === 'table'),
        ])
        ->records(static fn (): array => []);

    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.columns', [
            ['name' => 'total', 'label' => 'Total', 'sortable' => false, 'alignment' => 'end', 'verticalAlignment' => 'end', 'width' => '80px', 'headerTooltip' => 'About total'],
            ['name' => 'status', 'label' => 'Status', 'sortable' => false, 'grow' => true],
            ['name' => 'tax', 'label' => 'Tax', 'sortable' => false, 'group' => 0],
        ])
        ->assertJsonPath('result.columnGroups', [['label' => '1 amounts', 'alignment' => 'end']]);
});

it('passes no record to column heading settings inside a record form', function (): void {
    $table = Table::make()
        ->columns([
            TextColumn::make('total')->alignment(static fn (?Record $record): string => $record === null ? 'end' : 'start'),
            ColumnGroup::make(static fn (?Record $record): string => $record === null ? 'Amounts' : 'Pine', [TextColumn::make('tax')]),
        ])
        ->records(static fn (): array => []);

    Panel::make('admin')->pages([Page::make('overview')->content([
        Form::make('edit')->subject(static fn (): Record => new Record('p8', ['name' => 'Pine']))->schema([$table]),
    ])])->register();
    $this->postJson('/admin/overview', ['component' => 'edit.table', 'form' => 'edit', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.columns.0.alignment', 'end')
        ->assertJsonPath('result.columnGroups', [['label' => 'Amounts']]);
});

it('lists the columns of a group without its heading in a columns layout', function (): void {
    $table = Table::make()
        ->columns([
            Stack::make([TextColumn::make('number')]),
            ColumnGroup::make('Amounts', [TextColumn::make('total')->alignEnd()]),
        ])
        ->records(static fn (): array => ['a' => ['number' => 'A-1', 'total' => 5]]);

    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.columns.1', ['name' => 'total', 'label' => 'Total', 'sortable' => false])
        ->assertJsonMissingPath('result.columnGroups')
        ->assertJsonPath('result.records.0.layout.1', ['name' => 'total']);
});

class StyledTask extends Model
{
    protected $table = 'styled_tasks';

    public $timestamps = false;
}

it('styles a query row from the attribute of a hidden column', function (): void {
    DB::statement('create table styled_tasks (id integer primary key, name text, status text)');
    DB::table('styled_tasks')->insert([['id' => 1, 'name' => 'Oak', 'status' => 'overdue'], ['id' => 2, 'name' => 'Ash', 'status' => 'open']]);
    $table = Table::make()->key('tasks')
        ->query(static fn () => StyledTask::query())
        ->columns([TextColumn::make('name'), TextColumn::make('status')->hidden()])
        ->defaultSort('name')
        ->recordColor(static fn (Record $record): ?string => $record->attributes['status'] === 'overdue' ? 'danger' : null);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $records = $this->postJson('/admin/overview', ['component' => 'tasks', 'method' => 'getRecords'])->assertOk()->json('result.records');

    expect(array_column($records, 'color', 'key'))->toBe(['1' => 'danger'])
        ->and(json_encode($records))->not->toContain('overdue');
});
