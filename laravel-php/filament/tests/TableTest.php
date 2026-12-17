<?php

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;

it('keeps table reads separate from the surrounding form and preserves large integer keys and cells', function (): void {
    $table = Table::make()
        ->columns([
            TextColumn::make('name')->sortable(),
            TextColumn::make('id')->state(static fn (Record $project): int => $project->key)->formatStateUsing(static fn (int $state): int => $state),
        ])
        ->filters([Filter::make('name')])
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
