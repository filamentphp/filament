<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Color;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Page;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Record;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class Tables extends Page
{
    private const array PROJECTS = [
        'p1' => ['name' => 'Account migration', 'status' => 'open', 'team' => 'Platform', 'priority' => 'high', 'pinned' => true, 'color' => '#6366f1', 'lead' => 'team/ada.svg', 'contributors' => ['team/lin.svg', 'team/sam.svg', 'team/noor.svg', 'team/eli.svg', 'team/mia.svg']],
        'p2' => ['name' => 'Brand guidelines', 'status' => 'closed', 'team' => 'Design', 'priority' => 'low', 'pinned' => false, 'color' => '#ec4899', 'lead' => 'team/lin.svg', 'contributors' => ['team/mia.svg']],
        'p3' => ['name' => 'Customer portal', 'status' => 'open', 'team' => 'Product', 'priority' => 'high', 'pinned' => true, 'color' => '#0ea5e9', 'lead' => 'team/sam.svg', 'contributors' => ['team/ada.svg', 'team/noor.svg', 'team/eli.svg']],
        'p4' => ['name' => 'Design system', 'status' => 'open', 'team' => 'Design', 'priority' => 'normal', 'pinned' => false, 'color' => '#ec4899', 'lead' => 'team/noor.svg', 'contributors' => ['team/lin.svg', 'team/mia.svg', 'team/sam.svg', 'team/ada.svg']],
        'p5' => ['name' => 'Email templates', 'status' => 'closed', 'team' => 'Marketing', 'priority' => 'low', 'pinned' => false, 'color' => 'rgb(245 158 11)', 'lead' => 'team/eli.svg', 'contributors' => []],
        'p6' => ['name' => 'Help centre', 'status' => 'open', 'team' => 'Support', 'priority' => 'normal', 'pinned' => false, 'color' => '#10b981', 'lead' => 'team/mia.svg', 'contributors' => ['team/sam.svg', 'team/ada.svg']],
        'p7' => ['name' => 'Mobile checkout', 'status' => 'open', 'team' => 'Product', 'priority' => 'high', 'pinned' => true, 'color' => '#0ea5e9', 'lead' => 'team/ada.svg', 'contributors' => ['team/eli.svg', 'team/noor.svg', 'team/lin.svg', 'team/sam.svg']],
        'p8' => ['name' => 'Partner directory', 'status' => 'closed', 'team' => 'Marketing', 'priority' => 'low', 'pinned' => false, 'color' => 'rgb(245 158 11)', 'lead' => 'team/lin.svg', 'contributors' => ['team/eli.svg']],
        'p9' => ['name' => 'Mobile checkout', 'status' => 'open', 'team' => 'Platform', 'priority' => 'normal', 'pinned' => false, 'color' => '#6366f1', 'lead' => 'team/sam.svg', 'contributors' => ['team/mia.svg', 'team/ada.svg', 'team/lin.svg', 'team/noor.svg', 'team/eli.svg']],
        'p10' => ['name' => 'Usage reports', 'status' => 'closed', 'team' => 'Platform', 'priority' => 'low', 'pinned' => false, 'color' => 'hsl(239 84% 67%)', 'lead' => 'team/noor.svg', 'contributors' => []],
        'p11' => ['name' => 'Website refresh', 'status' => 'open', 'team' => 'Design', 'priority' => 'normal', 'pinned' => false, 'color' => '#ec4899', 'lead' => 'team/eli.svg', 'contributors' => ['team/ada.svg', 'team/mia.svg']],
    ];

    private const array PEOPLE = ['ada' => 'Ada Brooks', 'lin' => 'Lin Chen', 'sam' => 'Sam Rivera', 'noor' => 'Noor Haddad', 'eli' => 'Eli Kovacs', 'mia' => 'Mia Okafor'];

    public function getTitle(): string
    {
        return 'Project tables';
    }

    private static function person(mixed $state): string
    {
        return is_string($state) ? (self::PEOPLE[basename($state, '.svg')] ?? 'Colleague') : 'Colleague';
    }

    /** @return array<string, array{name: string, status: string, team: string, priority: string, pinned: bool, color: string, lead: string, contributors: list<string>}> */
    private static function projects(Request $request): array
    {
        $projects = self::PROJECTS;
        $edits = $request->session()->get('project-edits', []);

        foreach (is_array($edits) ? $edits : [] as $key => $changes) {
            if (! isset($projects[$key]) || ! is_array($changes)) {
                continue;
            }

            foreach (['name', 'status', 'priority'] as $field) {
                if (is_string($changes[$field] ?? null)) {
                    $projects[$key][$field] = $changes[$field];
                }
            }
        }

        return $projects;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $searchWords
     * @param  array<string, list<string>>  $columnSearchWords
     * @return LengthAwarePaginator<string, array{name: string, status: string, team: string, priority: string, pinned: bool, color: string, lead: string, contributors: list<string>}>
     */
    private static function projectRecords(Request $request, array $filters, array $searchWords, array $columnSearchWords, string $sortColumn, string $sortDirection, int $page, int $recordsPerPage): LengthAwarePaginator
    {
        $projects = collect(self::projects($request));

        foreach ($searchWords as $word) {
            $projects = $projects->filter(static fn (array $project): bool => stripos($project['name'], $word) !== false || stripos($project['team'], $word) !== false);
        }

        foreach ($columnSearchWords['team'] ?? [] as $word) {
            $projects = $projects->filter(static fn (array $project): bool => stripos($project['team'], $word) !== false);
        }

        if (isset($filters['status'])) {
            $projects = $projects->where('status', $filters['status']);
        }

        $projects = $projects->sortBy($sortColumn === 'team_then_name' ? [['team', 'asc'], ['name', 'asc']] : 'name');

        if ($sortDirection === 'desc') {
            $projects = $projects->reverse();
        }

        return new LengthAwarePaginator($projects->forPage($page, $recordsPerPage), $projects->count(), $recordsPerPage, $page);
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(static function (Request $request): string {
                $project = self::projects($request)[$request->string('project')->toString()] ?? null;

                return $project === null ? 'Select a project to edit it.' : 'Selected project: ' . $project['name'];
            }),
            Table::make()->key('recent')
                ->columns([
                    TextColumn::make('name')->sortable()->searchable(),
                    StatusColumn::make('status')->toggleable()->action(Action::make('changeStatus')
                        ->schema([Select::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])->required()])
                        ->fillForm(static fn (Record $record): array => ['status' => $record->attributes['status']])
                        ->action(static function (Request $request, Record $record, array $data): void {
                            $request->session()->put("project-edits.{$record->key}.status", $data['status']);
                        })
                        ->successNotificationTitle('Status updated')),
                    TextColumn::make('team')->toggleable()->searchable(isIndividual: true)->url('/admin/teams'),
                    SelectColumn::make('priority')
                        ->options(['low' => 'Low', 'normal' => 'Normal', 'high' => 'High'])
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->updateStateUsing(static function (Request $request, Record $record, string $state): void {
                            $request->session()->put("project-edits.{$record->key}.priority", $state);
                        })
                        ->toggleable(),
                    IconColumn::make('pinned')->falseColor('gray')->toggleable(),
                    ColorColumn::make('color')->toggleable()->copyable()->copyMessage('Color copied'),
                    // The avatars are private files on the demo's `images` disk, shown through temporary URLs.
                    ImageColumn::make('lead')
                        ->disk('images')
                        ->circular()
                        ->alt(self::person(...))
                        ->tooltip(self::person(...))
                        ->toggleable(),
                    ImageColumn::make('contributors')
                        ->disk('images')
                        ->circular()
                        ->stacked()
                        ->limit(3)
                        ->limitedRemainingText()
                        // The tooltip names the contributors the limit hides.
                        ->limitedRemainingTextTooltip(static fn (array $state): string => implode(', ', array_map(self::person(...), array_slice($state, 3))))
                        ->alt(self::person(...))
                        ->tooltip(self::person(...))
                        ->placeholder('No contributors')
                        ->toggleable(),
                ])
                ->reorderableColumns()
                ->searchPlaceholder('Search projects and teams')
                ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])])
                ->sort('team_then_name')
                ->defaultSort('name')
                ->paginated([5, 10, 25])
                ->defaultPaginationPageOption(5)
                ->records(self::projectRecords(...))
                ->recordActions([
                    Action::make('edit')
                        ->icon(Heroicon::PencilSquare)
                        ->schema([TextInput::make('name')->required()->maxLength(80)])
                        ->fillForm(static fn (Record $record): array => ['name' => $record->attributes['name']])
                        ->action(static function (Request $request, Record $record, array $data): void {
                            $request->session()->put("project-edits.{$record->key}.name", $data['name']);
                        })
                        ->successNotificationTitle('Project updated'),
                    ActionGroup::make('more')->actions([
                        Action::make('view')->url(static fn (Record $record): string => '/admin/tables?project=' . $record->key),
                        Action::make('closeProject')
                            ->disabled(static fn (Record $record): bool => $record->attributes['status'] === 'closed')
                            ->requiresConfirmation()
                            ->action(static function (Request $request, Record $record): void {
                                $request->session()->put("project-edits.{$record->key}.status", 'closed');
                            })
                            ->successNotificationTitle('Project closed'),
                    ]),
                ])
                ->recordAction('edit')
                ->recordColor(static fn (Record $record): ?Color => $record->attributes['status'] === 'closed' ? Color::Success : null)
                ->recordDescription(static fn (Record $record): ?string => $record->attributes['status'] === 'closed' ? 'Closed project' : null)
                ->striped(),
            Section::make('Invoices')->contained(false)->schema([
                Table::make()->key('invoices')
                    ->columns([
                        TextColumn::make('number'),
                        TextColumn::make('status')->badge()->width('1%'),
                        ColumnGroup::make('Amounts', [
                            TextColumn::make('subtotal')->money('EUR')->alignEnd(),
                            TextColumn::make('tax')->money('EUR')->alignEnd()->toggleable(),
                            TextColumn::make('total')->money('EUR')->alignEnd(),
                        ])->alignCenter(),
                        TextColumn::make('risk')->label('Risk score')->alignCenter()->wrapHeader()->headerTooltip('From 0 (safe) to 100 (likely to default)'),
                        TextColumn::make('notes')->grow()->wrap(),
                    ])
                    ->reorderableColumns()
                    ->records(static fn (): array => [
                        'inv-1' => ['number' => 'INV-1001', 'status' => 'Paid', 'subtotal' => 1200, 'tax' => 240, 'total' => 1440, 'risk' => 4, 'notes' => 'Annual licence renewal'],
                        'inv-2' => ['number' => 'INV-1002', 'status' => 'Overdue', 'subtotal' => 80.5, 'tax' => 16.1, 'total' => 96.6, 'risk' => 71, 'notes' => 'Second reminder sent; the customer asked to pay in two instalments'],
                        'inv-3' => ['number' => 'INV-1003', 'status' => 'Draft', 'subtotal' => 15000, 'tax' => 3000, 'total' => 18000, 'risk' => 22, 'notes' => null],
                    ]),
            ]),
            Section::make('Your saved project')->contained(false)->schema([
                ProjectResource::make()->getTableForList('saved'),
            ]),
            Section::make('Project tasks')->contained(false)->schema([
                Table::make()->key('tasks')
                    ->query(static fn (Request $request) => Task::query()->whereIn('project_id', Project::query()
                        ->where('owner', $request->session()->get('project-owner'))
                        ->whereKey($request->session()->get('project-id'))
                        ->select('id')))
                    ->columns([TextColumn::make('position'), TextColumn::make('name')->sortable()])
                    ->filters([QueryBuilder::make()->constraints([TextConstraint::make('name')->nullable()])])
                    ->reorderable('position')
                    ->defaultSort('position')
                    ->emptyStateHeading('No tasks yet'),
            ]),
        ]);
    }
}
