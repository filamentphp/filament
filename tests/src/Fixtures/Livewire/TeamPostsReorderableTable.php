<?php

namespace Filament\Tests\Fixtures\Livewire;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Team;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Livewire\Component;

class TeamPostsReorderableTable extends Component implements HasActions, HasSchemas, Tables\Contracts\HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use Tables\Concerns\InteractsWithTable;

    public int | string $teamKey;

    public function table(Table $table): Table
    {
        return $table
            ->relationship(fn (): HasManyThrough => Team::query()->findOrFail($this->teamKey)->posts())
            ->columns([
                Tables\Columns\TextColumn::make('title'),
            ])
            ->reorderable('sort')
            ->paginated(false);
    }

    public function render(): View
    {
        return view('livewire.table');
    }
}
