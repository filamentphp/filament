<?php

namespace ColorColumns;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

use function Filament\Testing\page;

enum Brand: string
{
    case Red = '#ef4444';
    case Teal = 'oklch(70% 0.1 200)';
}

class Label extends Model
{
    public $timestamps = false;

    protected $casts = ['color' => Brand::class, 'palette' => 'array'];
}

enum LabelAttribute: string implements HasAttribute
{
    case Color = 'color';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->label('Label color')->sortable();
    }
}

it('builds a color column from an attribute and reads enum colors, lists and the record', function (): void {
    DB::statement('create table labels (id integer primary key, name text, color text, palette text)');
    DB::table('labels')->insert([
        ['id' => 1, 'name' => 'Bug', 'color' => '#ef4444', 'palette' => json_encode(['#ef4444', ' ', 'oklch(70% 0.1 200)'])],
        ['id' => 2, 'name' => 'Idea', 'color' => 'oklch(70% 0.1 200)', 'palette' => json_encode([])],
    ]);
    Panel::make('admin')->pages([Page::make('labels')->content([
        Table::make()->key('labels')->query(Label::query())->columns([
            TextColumn::make('name'),
            ColorColumn::fromAttribute(LabelAttribute::Color)
                ->copyable()
                ->tooltip(static fn (Record $record, string $state): string => "{$record->attributes['name']}: {$state}"),
            ColorColumn::make('palette')->placeholder('No palette'),
        ]),
    ])])->register();

    $this->postJson('/admin/labels', ['component' => 'labels', 'method' => 'getRecords', 'arguments' => ['sort' => 'color', 'direction' => 'desc']])->assertOk()
        ->assertJsonPath('result.columns.1.label', 'Label color')
        ->assertJsonPath('result.records.0.key', '2')
        ->assertJsonPath('result.records.1.cells.1.props', ['state' => '#ef4444', 'tooltip' => 'Bug: #ef4444', 'copyable' => true, 'copyMessage' => 'Copied'])
        ->assertJsonPath('result.records.1.cells.2.props', ['state' => null, 'items' => [['state' => '#ef4444'], ['state' => null], ['state' => 'oklch(70% 0.1 200)']]])
        ->assertJsonPath('result.records.0.cells.2.props', ['state' => null, 'placeholder' => 'No palette']);

    page($this, '/admin/labels')->table('labels')
        ->assertTableColumnStateSet('palette', ['#ef4444', null, 'oklch(70% 0.1 200)'], record: 1)
        ->assertTableColumnStateSet('color', 'oklch(70% 0.1 200)', record: 2);
});
