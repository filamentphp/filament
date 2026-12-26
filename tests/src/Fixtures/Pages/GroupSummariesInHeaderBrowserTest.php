<?php

namespace Filament\Tests\Fixtures\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Enums\RecordCheckboxPosition;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Post;
use Livewire\Attributes\Url;

class GroupSummariesInHeaderBrowserTest extends Page implements HasTable
{
    use Tables\Concerns\InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public bool $summariesInHeader = true;

    #[Url]
    public ?string $checkboxPosition = null;

    #[Url]
    public ?string $actionsPosition = null;

    #[Url]
    public bool $stackedOnMobile = false;

    #[Url]
    public bool $isTitleResponsive = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->defaultSort('id')
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->hiddenFrom($this->isTitleResponsive ? 'md' : null),
                Tables\Columns\TextColumn::make('content'),
                Tables\Columns\TextColumn::make('rating')
                    ->summarize(Tables\Columns\Summarizers\Sum::make()),
            ])
            ->defaultGroup(
                Tables\Grouping\Group::make('title')
                    ->collapsible()
                    ->summariesInHeader($this->summariesInHeader),
            )
            ->summaries(pageCondition: false, allTableCondition: false)
            ->stackedOnMobile($this->stackedOnMobile)
            ->recordActions(filled($this->actionsPosition) ? [Action::make('view')->action(fn () => null)] : [], position: filled($this->actionsPosition) ? RecordActionsPosition::from($this->actionsPosition) : null)
            ->toolbarActions(filled($this->checkboxPosition) ? [BulkAction::make('process')->action(fn () => null)] : [])
            ->recordCheckboxPosition(($this->checkboxPosition === 'after') ? RecordCheckboxPosition::AfterCells : RecordCheckboxPosition::BeforeCells);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }
}
