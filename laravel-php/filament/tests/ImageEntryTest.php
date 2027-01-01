<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Carbon::setTestNow('2027-01-01 10:40:00');
    config()->set('filesystems.disks.public.url', '/storage');
    $this->public = Storage::fake('public');
    $this->private = Storage::fake('photos');
    $this->private->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expiration): string => "/signed/{$path}?expires={$expiration->getTimestamp()}");
    $this->public->put('avatars/ada.png', 'png');
    $this->private->put('offices/london.jpg', 'jpg');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function imageEntryProps(ImageEntry $entry, array $subject = []): array
{
    return (array) Schema::render(Schema::make()->subject($subject)->components([$entry]), new Context(Request::create('/')))[0]['props'];
}

it('shows stored files through public URLs or private URLs signed until the end of the hour', function (): void {
    expect(imageEntryProps(ImageEntry::make('avatar')->disk('public'), ['avatar' => 'avatars/ada.png'])['items'][0]['src'])->toBe('/storage/avatars/ada.png')
        ->and(imageEntryProps(ImageEntry::make('photo')->disk('photos'), ['photo' => 'offices/london.jpg'])['items'][0]['src'])
        ->toBe('/signed/offices/london.jpg?expires=' . Carbon::parse('2027-01-01 11:59:59')->getTimestamp())
        ->and(imageEntryProps(ImageEntry::make('photo')->disk('photos')->visibility('public'), ['photo' => 'offices/london.jpg'])['items'][0]['src'])
        ->toBe('/storage/offices/london.jpg');
});

it('passes absolute and `data:` image URLs through without reading the disk', function (): void {
    $props = imageEntryProps(ImageEntry::make('photos')->disk('missing'), ['photos' => ['https://example.com/a.jpg', 'data:image/png;base64,AA==']]);

    expect(array_column($props['items'], 'src'))->toBe(['https://example.com/a.jpg', 'data:image/png;base64,AA==']);
});

it('replaces missing and unsignable files with the default image or the placeholder', function (): void {
    // A local disk only signs URLs when it serves its files.
    config()->set('filesystems.disks.archive', ['driver' => 'local', 'root' => storage_path('framework/testing/disks/archive')]);
    Storage::disk('archive')->put('offices/london.jpg', 'jpg');

    $missing = imageEntryProps(ImageEntry::make('photos')->disk('public')->defaultImageUrl(static fn (?string $state): string => "/default?for={$state}"), ['photos' => ['avatars/ada.png', 'avatars/ben.png']]);
    $unchecked = imageEntryProps(ImageEntry::make('photo')->disk('public')->checkFileExistence(false), ['photo' => 'avatars/ben.png']);
    $unsignable = imageEntryProps(ImageEntry::make('photo')->disk('archive')->placeholder('No photo')->emptyTooltip('Upload one')->url('/upload'), ['photo' => 'offices/london.jpg']);
    Storage::disk('archive')->delete('offices/london.jpg');
    $empty = imageEntryProps(ImageEntry::make('photo')->alt('Placeholder')->defaultImageUrl('/default.png'));

    expect(array_column($missing['items'], 'src'))->toBe(['/storage/avatars/ada.png', '/default?for=avatars/ben.png'])
        ->and($unchecked['items'][0]['src'])->toBe('/storage/avatars/ben.png')
        ->and($unsignable)->toMatchArray(['items' => [], 'placeholder' => 'No photo', 'emptyTooltip' => 'Upload one', 'url' => '/upload'])
        ->and($empty['items'])->toBe([['src' => '/default.png', 'alt' => 'Placeholder', 'tooltip' => null, 'url' => null]]);
});

it('limits the images it resolves and counts the rest with a tooltip that sees every image', function (): void {
    $resolved = [];
    $entry = ImageEntry::make('colleagues')
        ->circular()
        ->stacked()
        ->limit(2)
        ->limitedRemainingText()
        ->limitedRemainingTextTooltip(static fn (array $state): string => count($state) . ' colleagues')
        ->alt(static function (string $state) use (&$resolved): string {
            $resolved[] = $state;

            return "Photo of {$state}";
        })
        ->tooltip(static fn (string $state): string => ucfirst($state))
        ->url(static fn (string $state): string => "/people/{$state}")
        ->extraImgAttributes(static fn (string $state): array => ['data-person' => $state]);

    $props = imageEntryProps($entry, ['colleagues' => ['https://example.com/ada', 'https://example.com/ben', 'https://example.com/cy', 'https://example.com/di']]);

    expect($props)->toMatchArray(['state' => null, 'circular' => true, 'stacked' => true, 'square' => false, 'wrap' => true, 'limitedRemainingCount' => 2, 'limitedRemainingTextTooltip' => '4 colleagues'])
        ->and($props['items'][1])->toBe([
            'src' => 'https://example.com/ben',
            'alt' => 'Photo of https://example.com/ben',
            'tooltip' => 'Https://example.com/ben',
            'url' => '/people/https://example.com/ben',
            'extraImgAttributes' => ['data-person' => 'https://example.com/ben'],
        ])
        ->and($resolved)->toHaveCount(2)
        ->and(imageEntryProps($entry->limitedRemainingText(false), ['colleagues' => ['https://example.com/ada', 'https://example.com/ben', 'https://example.com/cy']]))->not->toHaveKey('limitedRemainingCount');
});

it('only signs private files in form state that the server filled at the entry\'s own path', function (): void {
    $this->private->put('offices/paris.jpg', 'jpg');
    Panel::make('admin')->pages([Page::make('offices')->content([
        Form::make('office')
            ->fillUsing(static fn (): array => ['photo' => 'offices/london.jpg', 'notes' => 'offices/paris.jpg'])
            ->schema(Schema::make()->fromState()->components([
                TextInput::make('photo')->live(),
                TextInput::make('notes'),
                Hidden::make('badge'),
                ImageEntry::make('photo')->disk('photos')->default('offices/paris.jpg'),
                ImageEntry::make('preview')->state(Expression::when(Expression::state('photo')->is('offices/paris.jpg'), then: 'offices/paris.jpg', otherwise: null))->disk('photos'),
                ImageEntry::make('badge')->disk('photos'),
            ])),
    ])])->register();

    $this->get('/admin/offices', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.3.props.items.0.src', fn (string $src): bool => str_starts_with($src, '/signed/offices/london.jpg'));

    $update = static fn (mixed $photo, mixed $badge = null): array => ['component' => 'office', 'method' => 'afterStateUpdated', 'state' => ['photo' => $photo, 'notes' => 'offices/paris.jpg', 'badge' => $badge], 'updated' => ['photo'], 'old' => ['photo' => 'offices/london.jpg']];

    // `offices/paris.jpg` was only filled into another field, so the preview can't sign it. An expression's result is the developer's own.
    $this->postJson('/admin/offices', $update('offices/paris.jpg'))->assertOk()
        ->assertJsonPath('schema.3.props.items', [])
        ->assertJsonPath('schema.4.props.items.0.src', fn (string $src): bool => str_starts_with($src, '/signed/offices/paris.jpg'));
    $this->postJson('/admin/offices', $update('offices/london.jpg'))->assertOk()
        ->assertJsonPath('schema.3.props.items.0.src', fn (string $src): bool => str_starts_with($src, '/signed/offices/london.jpg'));

    // A cleared field shows the entry's own default.
    $this->postJson('/admin/offices', $update(''))->assertOk()
        ->assertJsonPath('schema.3.props.items.0.src', fn (string $src): bool => str_starts_with($src, '/signed/offices/paris.jpg'));

    // A value of another type from the browser is no image, rather than an error.
    $this->postJson('/admin/offices', $update('offices/london.jpg', 5))->assertOk()
        ->assertJsonPath('schema.5.props.items', []);
});

it('rejects images that are not path or URL strings', function (): void {
    imageEntryProps(ImageEntry::make('photo'), ['photo' => 5]);
})->throws(LogicException::class, 'An image must be a path or URL string.');
