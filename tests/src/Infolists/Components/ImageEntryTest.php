<?php

namespace Filament\Tests\Infolists\Components;

use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schemas\Components\Component as SchemaComponent;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use RuntimeException;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render', function (): void {
    livewire(TestComponentWithImageEntry::class)
        ->assertSuccessful()
        ->assertSeeHtml('src="https://example.com/image.jpg"');
});

it('escapes `"` in `src`', function (): void {
    livewire(TestComponentWithQuoteInImageEntry::class)
        ->assertSuccessful()
        ->assertSeeHtml('data:image/png,&quot;');
});

it('can render with circular style', function (): void {
    livewire(TestComponentWithCircularImageEntry::class)
        ->assertSuccessful()
        ->assertSeeHtml('src="https://example.com/avatar.jpg"');
});

it('can set `circular()`', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->isCircular())->toBeFalse();
    $entry->circular();
    expect($entry->isCircular())->toBeTrue();
});

it('can set `square()`', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->isSquare())->toBeFalse();
    $entry->square();
    expect($entry->isSquare())->toBeTrue();
});

it('can set `imageSize()`', function (): void {
    $entry = ImageEntry::make('image')->imageSize(100);
    expect($entry->getImageWidth())->toBe('100px');
    expect($entry->getImageHeight())->toBe('100px');
});

it('can set `imageWidth()` and `imageHeight()` independently', function (): void {
    $entry = ImageEntry::make('image')
        ->imageWidth(200)
        ->imageHeight(150);
    expect($entry->getImageWidth())->toBe('200px');
    expect($entry->getImageHeight())->toBe('150px');
});

it('can set `defaultImageUrl()`', function (): void {
    $entry = ImageEntry::make('image')->defaultImageUrl('https://example.com/default.jpg');
    expect($entry->getDefaultImageUrl())->toBe('https://example.com/default.jpg');
});

it('returns `null` for `getDefaultImageUrl()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getDefaultImageUrl())->toBeNull();
});

it('injects a singular `$relatedRecord` into `defaultImageUrl()` when relationship state is blank', function (): void {
    $author = User::factory()->create(['json' => ['image' => null]]);
    $post = Post::factory()->create(['author_id' => $author->getKey()]);

    $html = ImageEntry::make('author.json.image')
        ->defaultImageUrl(static fn (mixed $state, User $relatedRecord): string => "https://example.com/{$relatedRecord->getKey()}.jpg")
        ->container(Schema::make(Livewire::make())->record($post))
        ->toHtml();

    expect($html)->toContain("https://example.com/{$author->getKey()}.jpg");
});

it('can set `limit()`', function (): void {
    $entry = ImageEntry::make('image')->limit(5);
    expect($entry->getLimit())->toBe(5);
});

it('returns `null` for `getLimit()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getLimit())->toBeNull();
});

it('returns `null` from `getImageUrl()` for stored paths that the disk cannot resolve', function (string $path): void {
    Storage::fake('public');

    expect(ImageEntry::make('image')->disk('public')->getImageUrl($path))->toBeNull();
})->with([
    'outside the disk root' => '../../outside-the-disk.jpg',
    'control character' => "images/a\x01b.jpg",
]);

it('can set `checkFileExistence()`', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->shouldCheckFileExistence())->toBeTrue();
    $entry->checkFileExistence(false);
    expect($entry->shouldCheckFileExistence())->toBeFalse();
});

describe('private paths in form item state', function (): void {
    $makeItemEntries = function (SchemaComponent $component, array $storedState, array $rawState, ?string $model = null): array {
        $record = Post::factory()->create($storedState);
        $record = $model ? $model::find($record->getKey()) : $record;

        $schema = Schema::make(Livewire::make()->data($rawState))
            ->statePath('data')
            ->model($record)
            ->components([$component]);

        return collect($schema->getFlatComponents(withHidden: true))
            ->filter(static fn (SchemaComponent $component): bool => $component instanceof ImageEntry)
            ->keyBy(static fn (ImageEntry $entry): string => $entry->getStatePath())
            ->all();
    };

    $getTemporaryUrl = static fn (string $path): string => Storage::disk('local')->temporaryUrl(
        $path,
        now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
    );

    beforeEach(function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('photos/stored.jpg', 'Stored');
        Storage::disk('local')->put('exports/report.csv', 'Report');
    });

    it('only generates temporary URLs for paths stored on the record', function (SchemaComponent $component, array $storedState, array $rawState, string $storedEntry, string $changedEntry, ?string $model = null) use ($makeItemEntries, $getTemporaryUrl): void {
        $entries = $makeItemEntries($component, $storedState, $rawState, $model);

        expect($entries[$storedEntry]->getImageUrl('photos/stored.jpg'))->toBe($getTemporaryUrl('photos/stored.jpg'))
            ->and($entries[$changedEntry]->getImageUrl('exports/report.csv'))->toBeNull()
            ->and($entries[$changedEntry]->visibility('public')->getImageUrl('exports/report.csv'))->toBe(Storage::disk('local')->url('exports/report.csv'));
    })->with([
        '`Repeater`' => fn (): array => [
            Repeater::make('json_array_of_objects')->schema([ImageEntry::make('path')->disk('local')->visibility('private')]),
            ['json_array_of_objects' => [['path' => 'photos/stored.jpg']]],
            ['json_array_of_objects' => ['stored' => ['path' => 'photos/stored.jpg'], 'changed' => ['path' => 'exports/report.csv']]],
            'data.json_array_of_objects.stored.path',
            'data.json_array_of_objects.changed.path',
        ],
        '`Repeater` with an `AsArrayObject` cast' => fn (): array => [
            Repeater::make('json_array_of_objects')->schema([ImageEntry::make('path')->disk('local')->visibility('private')]),
            ['json_array_of_objects' => [['path' => 'photos/stored.jpg']]],
            ['json_array_of_objects' => ['stored' => ['path' => 'photos/stored.jpg'], 'changed' => ['path' => 'exports/report.csv']]],
            'data.json_array_of_objects.stored.path',
            'data.json_array_of_objects.changed.path',
            PostWithArrayObjectCast::class,
        ],
        '`Builder`' => fn (): array => [
            Builder::make('config')->blocks([Block::make('image')->schema([ImageEntry::make('path')->disk('local')->visibility('private')])]),
            ['config' => [['type' => 'image', 'data' => ['path' => 'photos/stored.jpg']]]],
            ['config' => ['stored' => ['type' => 'image', 'data' => ['path' => 'photos/stored.jpg']], 'changed' => ['type' => 'image', 'data' => ['path' => 'exports/report.csv']]]],
            'data.config.stored.data.path',
            'data.config.changed.data.path',
        ],
        '`RepeatableEntry` inside a `Repeater`' => fn (): array => [
            Repeater::make('json_array_of_objects')->schema([RepeatableEntry::make('photos')->schema([ImageEntry::make('path')->disk('local')->visibility('private')])]),
            ['json_array_of_objects' => [['photos' => [['path' => 'photos/stored.jpg']]]]],
            ['json_array_of_objects' => ['item' => ['photos' => [['path' => 'photos/stored.jpg'], ['path' => 'exports/report.csv']]]]],
            'data.json_array_of_objects.item.photos.0.path',
            'data.json_array_of_objects.item.photos.1.path',
        ],
    ]);

    it('does not generate temporary URLs for paths stored under other keys of the same attribute', function (array $components, array $storedItem, array $changedItem, string $entryPath) use ($makeItemEntries, $getTemporaryUrl): void {
        $entries = $makeItemEntries(
            Repeater::make('json_array_of_objects')->schema($components),
            ['json_array_of_objects' => [$storedItem]],
            ['json_array_of_objects' => ['stored' => $storedItem, 'changed' => $changedItem]],
        );

        expect($entries["data.json_array_of_objects.stored.{$entryPath}"]->getImageUrl('photos/stored.jpg'))->toBe($getTemporaryUrl('photos/stored.jpg'))
            ->and($entries["data.json_array_of_objects.changed.{$entryPath}"]->getImageUrl('exports/report.csv'))->toBeNull();
    })->with([
        'another field' => fn (): array => [
            [ImageEntry::make('path')->disk('local')->visibility('private'), TextInput::make('caption')],
            ['path' => 'photos/stored.jpg', 'caption' => 'exports/report.csv'],
            ['path' => 'exports/report.csv'],
            'path',
        ],
        'a field with the same name in another group' => fn (): array => [
            [
                Group::make([ImageEntry::make('path')->disk('local')->visibility('private')])->statePath('media'),
                Group::make([TextInput::make('path')])->statePath('document'),
            ],
            ['media' => ['path' => 'photos/stored.jpg'], 'document' => ['path' => 'exports/report.csv']],
            ['media' => ['path' => 'exports/report.csv']],
            'media.path',
        ],
    ]);

    it('generates temporary URLs for state that is not from form items', function () use ($makeItemEntries, $getTemporaryUrl): void {
        $entries = $makeItemEntries(
            Repeater::make('json_array_of_objects')->schema([
                ImageEntry::make('path')->disk('local')->visibility('private')->state('exports/report.csv'),
            ]),
            ['json_array_of_objects' => []],
            ['json_array_of_objects' => ['item' => ['path' => 'photos/stored.jpg']]],
        );

        expect($entries['data.json_array_of_objects.item.path']->getImageUrl('exports/report.csv'))->toBe($getTemporaryUrl('exports/report.csv'));

        $entry = ImageEntry::make('path')
            ->disk('local')
            ->visibility('private')
            ->container(Schema::make(Livewire::make())->state(['path' => 'exports/report.csv']));

        expect($entry->getImageUrl('exports/report.csv'))->toBe($getTemporaryUrl('exports/report.csv'));
    });
});

it('can set `stacked()`', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->isStacked())->toBeFalse();
    $entry->stacked();
    expect($entry->isStacked())->toBeTrue();
});

it('can set `overlap()`', function (): void {
    $entry = ImageEntry::make('image')->overlap(3);
    expect($entry->getOverlap())->toBe(3);
});

it('returns `null` for `getOverlap()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getOverlap())->toBeNull();
});

it('can set `ring()`', function (): void {
    $entry = ImageEntry::make('image')->ring(2);
    expect($entry->getRing())->toBe(2);
});

it('returns `null` for `getRing()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getRing())->toBeNull();
});

it('can set `limitedRemainingText()`', function (): void {
    $entry = ImageEntry::make('image')->limitedRemainingText();
    expect($entry->hasLimitedRemainingText())->toBeTrue();
});

it('`hasLimitedRemainingText()` returns `false` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->hasLimitedRemainingText())->toBeFalse();
});

it('can set `limitedRemainingTextSeparate()`', function (): void {
    $entry = ImageEntry::make('image')->limitedRemainingTextSeparate();
    expect($entry->isLimitedRemainingTextSeparate())->toBeTrue();
});

it('`isLimitedRemainingTextSeparate()` returns `false` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->isLimitedRemainingTextSeparate())->toBeFalse();
});

it('can set `limitedRemainingTextSize()`', function (): void {
    $entry = ImageEntry::make('image')->limitedRemainingTextSize(TextSize::Large);
    expect($entry->getLimitedRemainingTextSize())->toBe(TextSize::Large);
});

it('returns `null` for `getLimitedRemainingTextSize()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getLimitedRemainingTextSize())->toBeNull();
});

it('can configure and clear `limitedRemainingTextTooltip()`', function (mixed $tooltip): void {
    $entry = ImageEntry::make('image');

    expect($entry->getLimitedRemainingTextTooltip())->toBeNull();

    $entry->limitedRemainingTextTooltip($tooltip);

    expect((string) $entry->getLimitedRemainingTextTooltip())->toBe('More colleagues');

    $entry->limitedRemainingTextTooltip(null);

    expect($entry->getLimitedRemainingTextTooltip())->toBeNull();
})->with([
    'text' => ['More colleagues'],
    'HTML' => [new HtmlString('More colleagues')],
]);

it('can set `visibility()`', function (): void {
    $entry = ImageEntry::make('image')->visibility('private');
    expect($entry->getCustomVisibility())->toBe('private');
});

it('returns `null` for `getCustomVisibility()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getCustomVisibility())->toBeNull();
});

it('can set `extraImgAttributes()`', function (): void {
    $entry = ImageEntry::make('image')->extraImgAttributes(['alt' => 'A photo']);
    expect($entry->getExtraImgAttributes())->toBe(['alt' => 'A photo']);
});

it('returns `[]` for `getExtraImgAttributes()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getExtraImgAttributes())->toBe([]);
});

it('`imageHeight()` accepts a string value', function (): void {
    $entry = ImageEntry::make('image')->imageHeight('4rem');
    expect($entry->getImageHeight())->toBe('4rem');
});

it('`imageWidth()` accepts a string value', function (): void {
    $entry = ImageEntry::make('image')->imageWidth('4rem');
    expect($entry->getImageWidth())->toBe('4rem');
});

it('returns `null` for `getImageHeight()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getImageHeight())->toBeNull();
});

it('returns `null` for `getImageWidth()` by default', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->getImageWidth())->toBeNull();
});

it('returns `true` for `canWrapByDefault()`', function (): void {
    $entry = ImageEntry::make('image');
    expect($entry->canWrapByDefault())->toBeTrue();
});

it('can set `circular()` with a `Closure`', function (): void {
    expect(ImageEntry::make('photo')->circular(static fn (): bool => true)->isCircular())->toBeTrue();
});

it('can undo `circular()` with `false`', function (): void {
    expect(ImageEntry::make('photo')->circular()->circular(false)->isCircular())->toBeFalse();
});

it('defaults `isCircular()` to `false`', function (): void {
    expect(ImageEntry::make('photo')->isCircular())->toBeFalse();
});

it('defaults `isSquare()` to `false`', function (): void {
    expect(ImageEntry::make('photo')->isSquare())->toBeFalse();
});

it('can set `stacked()` with a `Closure`', function (): void {
    expect(ImageEntry::make('photos')->stacked(static fn (): bool => true)->isStacked())->toBeTrue();
});

it('can set `limit()` with a `Closure`', function (): void {
    expect(ImageEntry::make('photos')->limit(static fn (): int => 10)->getLimit())->toBe(10);
});

it('uses `3` as default limit for `limit()` when called without argument', function (): void {
    expect(ImageEntry::make('photos')->limit()->getLimit())->toBe(3);
});

it('can set `overlap()` with a `Closure`', function (): void {
    expect(ImageEntry::make('photos')->overlap(static fn (): int => 4)->getOverlap())->toBe(4);
});

it('can set `checkFileExistence()` with a `Closure`', function (): void {
    expect(ImageEntry::make('photo')->checkFileExistence(static fn (): bool => false)->shouldCheckFileExistence())->toBeFalse();
});

it('injects `$state` and `$relatedRecord` into per-item image configuration', function (): void {
    $state = 'avatar.jpg';
    $relatedRecord = new User(['email' => 'user@example.com']);

    $entry = ImageEntry::make('avatar')
        ->disk(static fn (string $state, User $relatedRecord): string => (($state === 'avatar.jpg') && ($relatedRecord->email === 'user@example.com')) ? 's3' : 'public')
        ->visibility(static fn (string $state, User $relatedRecord): string => (($state === 'avatar.jpg') && ($relatedRecord->email === 'user@example.com')) ? 'private' : 'public')
        ->defaultImageUrl(static fn (string $state, User $relatedRecord): string => "https://example.com/{$relatedRecord->email}/{$state}")
        ->extraImgAttributes(static fn (string $state, User $relatedRecord): array => ['data-image' => "{$relatedRecord->email}:{$state}"])
        ->checkFileExistence(static fn (string $state, User $relatedRecord): bool => ($state !== 'avatar.jpg') || ($relatedRecord->email !== 'user@example.com'));

    expect($entry->getDiskName($state, $relatedRecord))->toBe('s3')
        ->and($entry->getCustomVisibility($state, $relatedRecord))->toBe('private')
        ->and($entry->getDefaultImageUrl($state, $relatedRecord))->toBe('https://example.com/user@example.com/avatar.jpg')
        ->and($entry->getExtraImgAttributes($state, $relatedRecord))->toBe(['data-image' => 'user@example.com:avatar.jpg'])
        ->and($entry->shouldCheckFileExistence($state, $relatedRecord))->toBeFalse();
});

it('defaults `isStacked()` to `false`', function (): void {
    expect(ImageEntry::make('photos')->isStacked())->toBeFalse();
});

describe('Closure support', function (): void {
    it('can set `disk()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->disk(static fn (): string => 's3');

        expect($entry->getDiskName())->toBe('s3');
    });

    it('can set `imageHeight()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->imageHeight(static fn (): string => '200px');

        expect($entry->getImageHeight())->toBe('200px');
    });

    it('can set `imageWidth()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->imageWidth(static fn (): string => '300px');

        expect($entry->getImageWidth())->toBe('300px');
    });

    it('can set `square()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->square(static fn (): bool => true);

        expect($entry->isSquare())->toBeTrue();
    });

    it('can set `visibility()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->visibility(static fn (): string => 'private');

        expect($entry->getCustomVisibility())->toBe('private');
    });

    it('can set `defaultImageUrl()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->defaultImageUrl(static fn (): string => 'https://example.com/default.png');

        expect($entry->getDefaultImageUrl())->toBe('https://example.com/default.png');
    });

    it('can set `ring()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photos')
            ->ring(static fn (): int => 3);

        expect($entry->getRing())->toBe(3);
    });

    it('can set `extraImgAttributes()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photo')
            ->extraImgAttributes(static fn (): array => ['loading' => 'lazy']);

        expect($entry->getExtraImgAttributes())->toBe(['loading' => 'lazy']);
    });

    it('can set `limitedRemainingText()` with a `Closure`', function (): void {
        $entry = ImageEntry::make('photos')
            ->limitedRemainingText(static fn (): bool => true);

        expect($entry->hasLimitedRemainingText())->toBeTrue();
    });
});

describe('rendering', function (): void {
    it('only evaluates `limitedRemainingTextTooltip()` when the remaining count is visible', function (int $imageCount, bool $showRemainingCount): void {
        $entry = ImageEntry::make('avatars')
            ->container(Schema::make(Livewire::make()))
            ->state(array_fill(0, $imageCount, 'https://example.com/avatar.jpg'))
            ->limit(3)
            ->limitedRemainingText($showRemainingCount)
            ->limitedRemainingTextTooltip(static fn (): never => throw new RuntimeException('The hidden count tooltip must not be evaluated.'));

        expect($entry->toHtml())->not->toContain('+2');
    })->with([[3, true], [5, false]]);

    it('can render with `square()`', function (): void {
        livewire(RenderImageEntryWithSquare::class)->assertSuccessful();
    });

    it('can render with `square()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureSquare::class)->assertSuccessful();
    });

    it('can render with `stacked()`', function (): void {
        livewire(RenderImageEntryWithStacked::class)->assertSuccessful();
    });

    it('can render with `stacked()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureStacked::class)->assertSuccessful();
    });

    it('can render with `overlap()`', function (): void {
        livewire(RenderImageEntryWithOverlap::class)->assertSuccessful();
    });

    it('can render with `overlap()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureOverlap::class)->assertSuccessful();
    });

    it('can render with `ring()`', function (): void {
        livewire(RenderImageEntryWithRing::class)->assertSuccessful();
    });

    it('can render with `ring()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureRing::class)->assertSuccessful();
    });

    it('can render with `limit()`', function (): void {
        livewire(RenderImageEntryWithLimit::class)->assertSuccessful();
    });

    it('can render with `limit()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureLimit::class)->assertSuccessful();
    });

    it('can render with `imageSize()`', function (): void {
        livewire(RenderImageEntryWithImageSize::class)->assertSuccessful();
    });

    it('can render with `imageWidth()` and `imageHeight()`', function (): void {
        livewire(RenderImageEntryWithWidthHeight::class)->assertSuccessful();
    });

    it('can render with `imageWidth()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureWidth::class)->assertSuccessful();
    });

    it('can render with `imageHeight()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureHeight::class)->assertSuccessful();
    });

    it('can render with `defaultImageUrl()`', function (): void {
        livewire(RenderImageEntryWithDefaultImageUrl::class)->assertSuccessful();
    });

    it('can render with `defaultImageUrl()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureDefaultImageUrl::class)->assertSuccessful();
    });

    it('can render with `extraImgAttributes()`', function (): void {
        livewire(RenderImageEntryWithExtraImgAttributes::class)->assertSuccessful();
    });

    it('can render with `extraImgAttributes()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureExtraImgAttributes::class)->assertSuccessful();
    });

    it('can render with `checkFileExistence(false)`', function (): void {
        livewire(RenderImageEntryWithNoCheckFileExistence::class)->assertSuccessful();
    });

    it('can render with `checkFileExistence()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureCheckFileExistence::class)->assertSuccessful();
    });

    it('can render with `limitedRemainingText()`', function (): void {
        livewire(RenderImageEntryWithLimitedRemainingText::class)->assertSuccessful();
    });

    it('can render with `limitedRemainingText()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureLimitedRemainingText::class)->assertSuccessful();
    });

    it('can render with `circular()` set via `Closure`', function (): void {
        livewire(RenderImageEntryWithClosureCircular::class)->assertSuccessful();
    });
});

it('shows a separate `limitedRemainingTextTooltip()` with trusted HTML', function (): void {
    Artisan::call('filament:assets');
    $this->actingAs(User::factory()->create());

    $page = visit('/infolist-entries-browser-test?imageTooltips=1');

    $page
        ->assertCount('[data-testid="image-stack"] img', 3)
        ->hover('[data-testid="image-stack"] img >> nth=0')
        ->assertSeeIn('[role="tooltip"]', 'Visible colleague')
        ->hover('[data-testid="image-stack"] :text-is("+2")')
        ->assertSeeIn('[role="tooltip"]', 'More from 5 colleagues: Dan & Alex')
        ->assertSeeIn('[role="tooltip"] b', 'Dan & Alex')
        ->assertNoSmoke();

    $page->inDarkMode()->assertNoAccessibilityIssues();
});

class TestComponentWithImageEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'image' => 'https://example.com/image.jpg',
            ])
            ->components([
                ImageEntry::make('image'),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class TestComponentWithQuoteInImageEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'image' => 'data:image/png,"',
            ])
            ->components([
                ImageEntry::make('image'),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class TestComponentWithCircularImageEntry extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->state([
                'avatar' => 'https://example.com/avatar.jpg',
            ])
            ->components([
                ImageEntry::make('avatar')
                    ->circular(),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                {{ $this->infolist }}
            </div>
            BLADE;
    }
}

class RenderImageEntryWithSquare extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->square()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureSquare extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->square(static fn (): bool => true)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithStacked extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureStacked extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked(static fn (): bool => true)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithOverlap extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked()->overlap(3)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureOverlap extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked()->overlap(static fn (): int => 4)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithRing extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked()->ring(2)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureRing extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->stacked()->ring(static fn (): int => 3)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithLimit extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->limit(5)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureLimit extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->limit(static fn (): int => 10)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithImageSize extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->imageSize(100)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithWidthHeight extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->imageWidth(200)->imageHeight(150)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureWidth extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->imageWidth(static fn (): string => '300px')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureHeight extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->imageHeight(static fn (): string => '200px')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithDefaultImageUrl extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => null])->components([ImageEntry::make('img')->defaultImageUrl('https://example.com/default.jpg')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureDefaultImageUrl extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => null])->components([ImageEntry::make('img')->defaultImageUrl(static fn (): string => 'https://example.com/default.png')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithExtraImgAttributes extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->extraImgAttributes(['alt' => 'A photo'])]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureExtraImgAttributes extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->extraImgAttributes(static fn (): array => ['loading' => 'lazy'])]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithNoCheckFileExistence extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->checkFileExistence(false)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureCheckFileExistence extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->checkFileExistence(static fn (): bool => false)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithLimitedRemainingText extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->limit(1)->limitedRemainingText()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureLimitedRemainingText extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->limit(1)->limitedRemainingText(static fn (): bool => true)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class RenderImageEntryWithClosureCircular extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public function infolist(Schema $schema): Schema
    {
        return $schema->state(['img' => 'https://example.com/photo.jpg'])->components([ImageEntry::make('img')->circular(static fn (): bool => true)]);
    }

    public function render(): string
    {
        return '<div>{{ $this->infolist }}</div>';
    }
}

class PostWithArrayObjectCast extends Post
{
    protected $table = 'posts';

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'json_array_of_objects' => AsArrayObject::class,
        ];
    }
}
