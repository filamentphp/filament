<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class Tables extends Page
{
    private const array PROJECTS = [
        'p1' => ['name' => 'Account migration', 'status' => 'open', 'team' => 'Platform'],
        'p2' => ['name' => 'Brand guidelines', 'status' => 'closed', 'team' => 'Design'],
        'p3' => ['name' => 'Customer portal', 'status' => 'open', 'team' => 'Product'],
        'p4' => ['name' => 'Design system', 'status' => 'open', 'team' => 'Design'],
        'p5' => ['name' => 'Email templates', 'status' => 'closed', 'team' => 'Marketing'],
        'p6' => ['name' => 'Help centre', 'status' => 'open', 'team' => 'Support'],
        'p7' => ['name' => 'Mobile checkout', 'status' => 'open', 'team' => 'Product'],
        'p8' => ['name' => 'Partner directory', 'status' => 'closed', 'team' => 'Marketing'],
        'p9' => ['name' => 'Mobile checkout', 'status' => 'open', 'team' => 'Platform'],
        'p10' => ['name' => 'Usage reports', 'status' => 'closed', 'team' => 'Platform'],
        'p11' => ['name' => 'Website refresh', 'status' => 'open', 'team' => 'Design'],
    ];

    public function getTitle(): string
    {
        return 'Project tables';
    }

    /** @return array<string, array{name: string, status: string, team: string}> */
    private static function projects(Request $request): array
    {
        $projects = self::PROJECTS;
        $edits = $request->session()->get('project-edits', []);

        foreach (is_array($edits) ? $edits : [] as $key => $changes) {
            if (! isset($projects[$key]) || ! is_array($changes)) {
                continue;
            }

            foreach (['name', 'status'] as $field) {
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
     * @return LengthAwarePaginator<string, array{name: string, status: string, team: string}>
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
                ->recordAction('edit'),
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
