<?php

namespace Filament\Tests\Fixtures\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Enums\NavigationGroupEnum;
use Filament\Tests\Fixtures\Enums\NullableLabelEnum;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use stdClass;

class ColumnsBrowserTest extends Page implements HasTable
{
    use Tables\Concerns\InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static ?int $navigationSort = 20;

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public bool $relatedRecordLayout = false;

    #[Url]
    public bool $selectColumns = false;

    #[Url]
    public bool $selectFallbackLabels = false;

    #[Url]
    public bool $editableColumns = false;

    #[Url]
    public bool $readOnly = false;

    #[Url]
    public string $saveScenario = 'success';

    #[Url]
    public bool $imageTooltips = false;

    #[Url]
    public string $hiddenLayout = '';

    public function table(Table $table): Table
    {
        $table->readOnly(fn (): bool => $this->readOnly);

        if ($this->hiddenLayout !== '') {
            return $table->query(Post::query())->columns([
                Tables\Columns\TextColumn::make('id')->searchable(),
                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\Layout\Split::make([
                        Tables\Columns\TextInputColumn::make('title')->searchable(isIndividual: true)->sortable()
                            ->extraAttributes(static fn (Post $record): array => ['data-testid' => 'layout-title-' . $record->getKey()]),
                        Tables\Columns\TextColumn::make('content')
                            ->action(static fn (Post $record) => $record->update(['content' => 'Action called']))
                            ->extraAttributes(static fn (Post $record): array => ['data-testid' => 'layout-action-' . $record->getKey()]),
                        Tables\Columns\SelectColumn::make('rating')->native(false)->options([1 => 'Low']),
                    ]),
                ])->hidden(match ($this->hiddenLayout) {
                    'static' => true,
                    'rowLoop', 'rowLoopHiddenWithoutLoop' => fn (?stdClass $rowLoop): bool => $rowLoop?->parent?->last ?? ($this->hiddenLayout === 'rowLoopHiddenWithoutLoop'),
                    default => static fn (?Post $record): bool => $record instanceof Post && (! $record->is_published),
                }),
            ]);
        }

        if ($this->selectFallbackLabels) {
            return $table->query(Post::query())->columns([
                Tables\Columns\SelectColumn::make('title')->label('Unmatched select')
                    ->native(false)->allowOptionsHtml()
                    ->options(['known' => '<b>Known &amp; trusted</b>'])
                    ->extraAttributes(['data-testid' => 'fallback-column']),
                Tables\Columns\SelectColumn::make('content')->label('Searchable select')
                    ->searchableOptions()->allowOptionsHtml()
                    ->options(['known' => '<b>Known &amp; trusted</b>'])
                    ->getOptionLabelUsing(static fn (): ?string => null)
                    ->extraAttributes(['data-testid' => 'fallback-searchable-column']),
                Tables\Columns\SelectColumn::make('json.status')->label('Configured select')
                    ->native(false)->allowOptionsHtml()
                    ->getOptionLabelUsing(static fn (mixed $value): ?HtmlString => $value === 'known' ? new HtmlString('<b>Known &amp; trusted</b>') : null)
                    ->extraAttributes(['data-testid' => 'trusted-column']),
            ])->headerActions([
                Action::make('refreshSelection')->label('Refresh selection')
                    ->action(static function (): void {
                        Post::query()->each(static fn (Post $record): bool => $record->update(['json' => ['status' => SelectBrowserTest::FALLBACK_VALUE]]));
                    }),
            ]);
        }

        if ($this->imageTooltips) {
            return $table->query(Post::query())->columns([
                Tables\Columns\ImageColumn::make('avatars')
                    ->state(array_fill(0, 5, 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40" fill="#6366f1" /></svg>')))
                    ->circular()
                    ->stacked()
                    ->limit(3)
                    ->limitedRemainingText()
                    ->tooltip('Visible colleague')
                    ->limitedRemainingTextTooltip(static fn (array $state): string => 'More from ' . count($state) . ' colleagues: <b>Dan & Alex</b>')
                    ->extraAttributes(['data-testid' => 'image-stack']),
            ]);
        }

        if ($this->editableColumns) {
            $columns = [
                Tables\Columns\CheckboxColumn::make('is_published')->label('Published'),
                Tables\Columns\ToggleColumn::make('json.approved')->label('Approved'),
                Tables\Columns\TextInputColumn::make('title')->label('Title'),
                Tables\Columns\SelectColumn::make('rating')->options([1 => 'Low', 2 => 'High']),
                Tables\Columns\SelectColumn::make('content')->label('Status')->native(false)
                    ->options(['draft' => 'Draft', 'published' => 'Published']),
                Tables\Columns\SelectColumn::make('json.status')->label('Searchable status')->searchableOptions()
                    ->options(['draft' => 'Draft', 'published' => 'Published']),
            ];

            foreach ($columns as $column) {
                $column
                    ->extraAttributes(['data-testid' => 'editable-' . str_replace('.', '-', $column->getName())])
                    ->disabled(fn (): bool => $this->saveScenario === 'disabled')
                    ->rules(fn (): array => $this->saveScenario === 'validation' ? ['in:Corrected title'] : []);

                if (method_exists($column, 'extraInputAttributes')) {
                    $column->extraInputAttributes(['aria-describedby' => 'editable-column-help']);
                }
            }

            if (in_array($this->saveScenario, ['normalize', 'validation'])) {
                $columns[2]
                    ->beforeStateUpdated(static fn (Tables\Columns\Column $column) => $column->getState())
                    ->updateStateUsing(static function (Post $record, string $state): void {
                        $record->update(['title' => strtoupper($state)]);
                    });
            }

            if (in_array($this->saveScenario, ['partial', 'partial-columns', 'partial-row-loop', 'partial-summary'])) {
                $columns[2]
                    ->updateStateUsing(static function (Post $record, string $state): void {
                        $record->update(['title' => strtoupper($state), 'rating' => 2]);
                    })
                    ->partiallyRenderAfterStateUpdated()
                    ->partiallyRenderColumnsAfterStateUpdated(match ($this->saveScenario) {
                        'partial-columns' => ['rating'],
                        'partial-row-loop' => ['position'],
                        default => [],
                    });
            }

            if ($this->saveScenario === 'partial-row-loop') {
                $columns[] = Tables\Columns\TextColumn::make('position')
                    ->rowIndex()
                    ->extraAttributes(['data-testid' => 'editable-position'])
                    ->extraCellAttributes(static fn (stdClass $rowLoop): array => [
                        'data-row-index' => $rowLoop->index,
                        'data-row-remaining' => $rowLoop->remaining,
                    ]);

                $table->paginated([3]);
            }

            if ($this->saveScenario === 'partial-summary') {
                $columns[3]->summarize(Tables\Columns\Summarizers\Sum::make()->extraAttributes(['data-testid' => 'rating-total']));
            }

            if ($this->saveScenario === 'custom-records') {
                $columns[2]->updateStateUsing(static function (Post $record, string $state): void {
                    Post::query()->whereKey($record->getKey())->update(['title' => strtoupper($state)]);
                });

                return $table->records(static fn () => Post::query()->get())->columns($columns);
            }

            return $table->query(Post::query())->columns($columns);
        }

        if ($this->selectColumns) {
            return $table->query(Post::query())->columns([
                Tables\Columns\SelectColumn::make('rating')
                    ->native(false)
                    ->options([1 => 'Low', 2 => 'Unavailable', 3 => 'High'])
                    ->disableOptionWhen(static fn (string $value): bool => $value === '2')
                    ->extraAttributes(['data-testid' => 'rating-select']),
                Tables\Columns\SelectColumn::make('title')
                    ->label('Publication status')
                    ->searchableOptions()
                    ->options(['draft' => 'Draft', 'published' => 'Published'])
                    ->extraAttributes(['data-testid' => 'publication-select']),
            ]);
        }

        if ($this->relatedRecordLayout) {
            return $table->query(Post::query())->columns([
                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\TextColumn::make('author.name')
                        ->url(static fn (User $relatedRecord): string => "/authors/{$relatedRecord->getKey()}"),
                    Tables\Columns\TextColumn::make('author.teams.name')
                        ->listWithLineBreaks()
                        ->url(static fn (string $state, Post $record, Team $relatedRecord): string => "/posts/{$record->getKey()}/teams/{$relatedRecord->getKey()}/" . rawurlencode($state)),
                ])->extraAttributes(['data-testid' => 'related-record-layout']),
            ]);
        }

        return $table
            ->query(Post::query())
            ->reorderable('id')
            ->reorderRecordsTriggerAction(static fn (Action $action): Action => $action->extraAttributes(['data-testid' => 'toggle-reordering']))
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->label('Title')
                    ->url(static fn (Post $record): string => "/posts/{$record->getKey()}")
                    ->extraCellAttributes(['data-testid' => 'linked-column']),
                Tables\Columns\TextColumn::make('content')
                    ->label('Content')
                    ->limit(50)
                    ->url('/posts')
                    ->disabledClick()
                    ->extraCellAttributes(['data-testid' => 'disabled-column']),
                Tables\Columns\TextColumn::make('enum_label')
                    ->state(NavigationGroupEnum::Users)
                    ->html()
                    ->extraAttributes(['data-testid' => 'enum-label-column']),
                Tables\Columns\TextColumn::make('enum_value')
                    ->state(StringBackedEnum::Two)
                    ->limit(2)
                    ->prefix('Value: ')
                    ->extraAttributes(['data-testid' => 'enum-value-column']),
                Tables\Columns\TextColumn::make('enum_zero')
                    ->state(IntegerBackedEnum::Zero)
                    ->copyable()
                    ->extraAttributes(['data-testid' => 'enum-zero-column']),
                Tables\Columns\IconColumn::make('enum_icon')
                    ->state(NullableLabelEnum::One)
                    ->icon(Heroicon::OutlinedCheck)
                    ->url('/posts')
                    ->extraAttributes(['data-testid' => 'enum-icon-column']),
                Tables\Columns\IconColumn::make('is_published')
                    ->label('Published')
                    ->boolean(),
                Tables\Columns\TextColumn::make('rating')
                    ->label('Rating')
                    ->badge(),
                Tables\Columns\TextColumn::make('tags')
                    ->label('Tags')
                    ->badge()
                    ->separator(','),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                ...($this->editableColumns ? [
                    Text::make('Changes save automatically.')
                        ->extraAttributes(['id' => 'editable-column-help']),
                ] : []),
                EmbeddedTable::make(),
            ]);
    }
}
