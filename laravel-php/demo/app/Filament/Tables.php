<?php

namespace App\Filament;

use Filament\Page;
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
        'p1' => ['name' => 'Oak', 'status' => 'open'],
        'p2' => ['name' => 'Ash', 'status' => 'closed'],
        'p3' => ['name' => 'Elm', 'status' => 'open'],
        'p4' => ['name' => 'Fir', 'status' => 'closed'],
        'p7' => ['name' => 'Oak', 'status' => 'open'],
    ];

    public function getTitle(): string
    {
        return 'Project tables';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(static function (Request $request): string {
                $project = self::PROJECTS[$request->string('project')->toString()] ?? null;

                return $project === null ? 'Select a project to open it.' : 'Selected project: ' . $project['name'];
            }),
            Table::make()->key('recent')
                ->columns([TextColumn::make('name')->sortable(), StatusColumn::make('status')])
                ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])])
                ->defaultSort('name')
                ->paginated([2, 5])
                ->records(static function (array $filters, string $sortDirection, int $page, int $recordsPerPage): LengthAwarePaginator {
                    $projects = collect(self::PROJECTS);

                    if (isset($filters['status'])) {
                        $projects = $projects->where('status', $filters['status']);
                    }

                    $projects = $projects->sortBy('name');

                    if ($sortDirection === 'desc') {
                        $projects = $projects->reverse();
                    }

                    return new LengthAwarePaginator($projects->forPage($page, $recordsPerPage), $projects->count(), $recordsPerPage, $page);
                })
                ->recordUrl(static fn (Record $record): string => '/admin/tables?project=' . $record->key),
            Section::make('Your saved project')->schema([
                Table::make()->resource('projects')->list('saved'),
            ]),
        ]);
    }
}
