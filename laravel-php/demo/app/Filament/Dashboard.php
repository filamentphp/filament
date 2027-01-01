<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Filament\Context;
use Filament\Expression;
use Filament\FontWeight;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Heroicon;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Text;
use Filament\Tables\Enums\FiltersLayout;
use Filament\TextSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Dashboard extends Page
{
    protected FiltersLayout $filtersLayout = FiltersLayout::Modal;

    public function getTitle(): string
    {
        return 'Dashboard';
    }

    public function configureFiltersForm(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('startDate')
                ->label('From'),
            DatePicker::make('endDate')
                ->label('Until'),
        ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return Builder<TModel>
     */
    protected static function createdWithinFilters(Context $context, string $model): Builder
    {
        $filters = $context->getPageFilters();
        $query = $context->newQuery($model);
        $startDate = $filters['startDate'] ?? null;
        $endDate = $filters['endDate'] ?? null;

        if (is_string($startDate) && filled($startDate)) {
            $query->whereDate('created_at', '>=', $startDate);
        }

        if (is_string($endDate) && filled($endDate)) {
            $query->whereDate('created_at', '<=', $endDate);
        }

        return $query;
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Welcome')
                ->description('Your workspace, built with Laravel PHP.')
                ->schema([
                    Text::make('Choose a page from the navigation to get started.'),
                ]),
            Section::make('Workspace activity')
                ->description('Stats and charts follow the page filters.')
                ->contained(false)
                ->columns(['md' => 2])
                ->schema([
                    Stat::make('Projects', static fn (Context $context): int => static::createdWithinFilters($context, Project::class)->count())
                        ->icon(Heroicon::OutlinedFolder)
                        ->numeric(),
                    Stat::make('Tasks', static fn (Context $context): int => static::createdWithinFilters($context, Task::class)->count())
                        ->numeric()
                        ->suffix(' total')
                        ->color('success'),
                ]),
            Chart::make('bar')
                ->heading('New tasks')
                ->description('Tasks created each month')
                ->filters([
                    '6' => 'Last 6 months',
                    '12' => 'Last 12 months',
                ])
                ->filter('6')
                ->data(static function (Context $context, ?string $filter): array {
                    $months = collect(range((int) ($filter ?? 6) - 1, 0))
                        ->map(static fn (int $ago): CarbonImmutable => CarbonImmutable::now()->startOfMonth()->subMonths($ago));
                    $totals = static::createdWithinFilters($context, Task::class)
                        ->where('created_at', '>=', $months->first())
                        ->get(['created_at'])
                        ->countBy(static fn (Task $task): string => $task->created_at?->format('Y-m') ?? '');

                    return [
                        'labels' => $months->map(static fn (CarbonImmutable $month): string => $month->format('M Y'))->all(),
                        'datasets' => [[
                            'label' => 'Tasks',
                            'data' => $months->map(static fn (CarbonImmutable $month): int => $totals->get($month->format('Y-m'), 0))->all(),
                        ]],
                    ];
                }),
            Section::make('Publication status')
                ->description('Text styling follows form values without a server request.')
                ->schema([
                    Form::make('publication')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('dashboard-publication', []))
                        ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('dashboard-publication', $data))
                        ->schema([
                            Select::make('status')
                                ->default('draft')
                                ->options(['draft' => 'Draft', 'published' => 'Published', 'hidden' => 'Hidden']),
                            Text::make(Expression::when(
                                Expression::state('status')->is('published'),
                                then: 'Ready for readers',
                                otherwise: 'Not published yet',
                            ))
                                ->color(Expression::when(
                                    Expression::state('status')->is('published'),
                                    then: 'success',
                                    otherwise: 'warning',
                                ))
                                ->size(Expression::when(Expression::state('status')->is('published'), then: TextSize::Large, otherwise: TextSize::Small))
                                ->weight(Expression::when(Expression::state('status')->is('published'), then: FontWeight::SemiBold, otherwise: FontWeight::Normal))
                                ->badge(Expression::state('status')->is('published'))
                                ->hidden(Expression::state('status')->is('hidden')),
                        ]),
                ]),
            Section::make('Text presentation')
                ->description('Semantic colors work for ordinary text and passive badges.')
                ->schema([
                    Text::make('Neutral')->badge(),
                    Text::make('Primary')->color('primary')->badge(),
                    Text::make('Published')->color('success')->badge(),
                    Text::make('Information')->color('info')->badge(),
                    Text::make('Needs review')->color('warning')->badge(),
                    Text::make('Changes required')->color('danger')->badge(),
                    Text::make('Extra small')->size(TextSize::ExtraSmall),
                    Text::make('Small (default)')->size(TextSize::Small),
                    Text::make('Medium')->size(TextSize::Medium)->weight(FontWeight::Medium),
                    Text::make('Large')->size(TextSize::Large)->weight(FontWeight::SemiBold),
                    Text::make('Extra large')->size(TextSize::ExtraLarge)->weight(FontWeight::Bold),
                    Text::make('Awaiting editorial approval before this article is published to all readers.')->color('warning')->badge(),
                ]),
        ]);
    }
}
