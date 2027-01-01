<?php

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

enum ImageColumnMemberAttribute: string implements HasAttribute
{
    case Avatar = 'avatar';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->label('Profile photo');
    }
}

beforeEach(function (): void {
    Carbon::setTestNow('2027-01-01 10:40:00');
    config()->set('filesystems.disks.public.url', '/storage');
    $this->public = Storage::fake('public');
    $this->private = Storage::fake('photos');
    $this->private->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expiration): string => "/signed/{$path}?expires={$expiration->getTimestamp()}");
    $this->public->put('avatars/ada.png', 'png');
    $this->private->put('avatars/ada.png', 'png');

    Schema::create('members', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('avatar')->nullable();
    });
    $this->member = new class extends Model
    {
        protected $table = 'members';
    };
    $this->member->newQuery()->insert([['name' => 'Ada', 'avatar' => 'avatars/ada.png'], ['name' => 'Ben', 'avatar' => 'avatars/ben.png']]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @return list<array<string, mixed>> */
function imageColumnCells(object $test, ImageColumn $column, string $panel = 'admin'): array
{
    Panel::make($panel)->pages([Page::make('members')->content([
        Table::make()->query($test->member->newQuery()->orderBy('id'))->columns([$column, TextColumn::make('name')]),
    ])])->register();

    return $test->get("/{$panel}/members", ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.records.*.cells.0.props');
}

it('shows stored files from records through public URLs or private URLs signed until the end of the hour', function (): void {
    $public = imageColumnCells($this, ImageColumn::make('avatar')->disk('public')->defaultImageUrl('/images/default-avatar.svg'));

    expect($public)->toEqual([
        ['items' => [['src' => '/storage/avatars/ada.png', 'alt' => '']]],
        // Ben's file is missing, so the column shows the default image.
        ['items' => [['src' => '/images/default-avatar.svg', 'alt' => '']]],
    ]);

    $private = imageColumnCells($this, ImageColumn::make('avatar')->disk('photos')->placeholder('No photo')->emptyTooltip('Upload a photo'), 'private');

    expect($private)->toEqual([
        ['items' => [['src' => '/signed/avatars/ada.png?expires=' . Carbon::parse('2027-01-01 11:59:59')->getTimestamp(), 'alt' => '']]],
        ['items' => [], 'placeholder' => 'No photo', 'emptyTooltip' => 'Upload a photo'],
    ]);
});

it('gives per-image callbacks the record and each image path', function (): void {
    $cells = imageColumnCells($this, ImageColumn::make('avatar')
        ->disk('public')
        ->checkFileExistence(false)
        ->circular(static fn (Record $record): bool => $record->attributes['name'] === 'Ada')
        ->alt(static fn (Record $record, string $state): string => "{$record->attributes['name']} ({$state})")
        ->tooltip(static fn (Record $record): string => $record->attributes['name']));

    expect($cells)->toEqual([
        ['items' => [['src' => '/storage/avatars/ada.png', 'alt' => 'Ada (avatars/ada.png)', 'tooltip' => 'Ada']], 'circular' => true],
        ['items' => [['src' => '/storage/avatars/ben.png', 'alt' => 'Ben (avatars/ben.png)', 'tooltip' => 'Ben']]],
    ]);
});

it('builds a column from an attribute', function (): void {
    $column = ImageColumn::fromAttribute(ImageColumnMemberAttribute::Avatar)->disk('public')->circular();

    expect($column->getAttributeCase())->toBe(ImageColumnMemberAttribute::Avatar);

    Panel::make('admin')->pages([Page::make('members')->content([
        Table::make()->query($this->member->newQuery()->orderBy('id'))->columns([$column]),
    ])])->register();
    $page = $this->get('/admin/members', ['X-Inertia' => 'true'])->assertOk();

    expect($page->json('props.page.schema.0.props.columns.0.label'))->toBe('Profile photo')
        ->and($page->json('props.page.schema.0.props.records.0.cells.0'))
        ->toEqual(['type' => 'image-column', 'props' => ['items' => [['src' => '/storage/avatars/ada.png', 'alt' => '']], 'circular' => true]]);
});
