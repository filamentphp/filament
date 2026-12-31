<?php

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Livewire\Livewire as LivewireFixture;
use Filament\Tests\Fixtures\Livewire\SpatieMediaLibraryFileUploadForm;
use Filament\Tests\Fixtures\Models\MediaPost;
use Filament\Tests\Fixtures\Models\MediaPostWithConversions;
use Filament\Tests\TestCase;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Image;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaCollections\Models\Observers\MediaObserver;
use Spatie\MediaLibrary\Support\FileRemover\DefaultFileRemover;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('collection', function (): void {
    it('returns `null` for `getCollection()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getCollection())->toBeNull();
    });

    it('can set `collection()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->collection('avatars');

        expect($component->getCollection())->toBe('avatars');
    });

    it('can set `collection()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->collection(static fn (): string => 'dynamic');

        expect($component->getCollection())->toBe('dynamic');
    });

    it('can clear `collection()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->collection('avatars')
            ->collection(null);

        expect($component->getCollection())->toBeNull();
    });
});

describe('conversion', function (): void {
    it('returns `null` for `getConversion()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getConversion())->toBeNull();
    });

    it('can set `conversion()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversion('thumb');

        expect($component->getConversion())->toBe('thumb');
    });

    it('can set `conversion()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversion(static fn (): string => 'preview');

        expect($component->getConversion())->toBe('preview');
    });

    it('can clear `conversion()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversion('thumb')
            ->conversion(null);

        expect($component->getConversion())->toBeNull();
    });
});

describe('conversions disk', function (): void {
    it('returns `null` for `getConversionsDisk()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getConversionsDisk())->toBeNull();
    });

    it('can set `conversionsDisk()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversionsDisk('s3');

        expect($component->getConversionsDisk())->toBe('s3');
    });

    it('can set `conversionsDisk()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversionsDisk(static fn (): string => 'local');

        expect($component->getConversionsDisk())->toBe('local');
    });

    it('can clear `conversionsDisk()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->conversionsDisk('s3')
            ->conversionsDisk(null);

        expect($component->getConversionsDisk())->toBeNull();
    });
});

describe('responsive images', function (): void {
    it('defaults `hasResponsiveImages()` to `false`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->hasResponsiveImages())->toBeFalse();
    });

    it('can set `responsiveImages()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->responsiveImages();

        expect($component->hasResponsiveImages())->toBeTrue();
    });

    it('can set `responsiveImages()` to `false`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->responsiveImages()
            ->responsiveImages(false);

        expect($component->hasResponsiveImages())->toBeFalse();
    });

    it('can set `responsiveImages()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->responsiveImages(static fn (): bool => true);

        expect($component->hasResponsiveImages())->toBeTrue();
    });
});

describe('custom headers', function (): void {
    it('returns empty array for `getCustomHeaders()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getCustomHeaders())->toBe([]);
    });

    it('can set `customHeaders()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customHeaders(['CacheControl' => 'max-age=86400']);

        expect($component->getCustomHeaders())->toBe(['CacheControl' => 'max-age=86400']);
    });

    it('can set `customHeaders()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customHeaders(static fn (): array => ['CacheControl' => 'no-cache']);

        expect($component->getCustomHeaders())->toBe(['CacheControl' => 'no-cache']);
    });

    it('can clear `customHeaders()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customHeaders(['CacheControl' => 'max-age=86400'])
            ->customHeaders(null);

        expect($component->getCustomHeaders())->toBe([]);
    });
});

describe('custom properties', function (): void {
    it('returns empty array for `getCustomProperties()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getCustomProperties($file))->toBe([]);
    });

    it('can set `customProperties()` with an array', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customProperties(['alt' => 'Photo']);
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getCustomProperties($file))->toBe(['alt' => 'Photo']);
    });

    it('can set `customProperties()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customProperties(static fn (): array => ['dynamic' => true]);
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getCustomProperties($file))->toBe(['dynamic' => true]);
    });

    it('can clear `customProperties()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->customProperties(['alt' => 'Photo'])
            ->customProperties(null);
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getCustomProperties($file))->toBe([]);
    });
});

describe('manipulations', function (): void {
    it('returns empty array for `getManipulations()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getManipulations())->toBe([]);
    });

    it('can set `manipulations()`', function (): void {
        $manipulations = ['thumb' => ['width' => 100, 'height' => 100]];
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->manipulations($manipulations);

        expect($component->getManipulations())->toBe($manipulations);
    });

    it('can set `manipulations()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->manipulations(static fn (): array => ['thumb' => ['width' => 50]]);

        expect($component->getManipulations())->toBe(['thumb' => ['width' => 50]]);
    });

    it('can clear `manipulations()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->manipulations(['thumb' => ['width' => 100]])
            ->manipulations(null);

        expect($component->getManipulations())->toBe([]);
    });
});

describe('properties', function (): void {
    it('returns empty array for `getProperties()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->getProperties())->toBe([]);
    });

    it('can set `properties()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->properties(['order_column' => 1]);

        expect($component->getProperties())->toBe(['order_column' => 1]);
    });

    it('can set `properties()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->properties(static fn (): array => ['order_column' => 2]);

        expect($component->getProperties())->toBe(['order_column' => 2]);
    });

    it('can clear `properties()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->properties(['order_column' => 1])
            ->properties(null);

        expect($component->getProperties())->toBe([]);
    });
});

describe('media name', function (): void {
    it('returns `null` for `getMediaName()` by default', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getMediaName($file))->toBeNull();
    });

    it('can set `mediaName()` with a string', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->mediaName('custom-name');
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getMediaName($file))->toBe('custom-name');
    });

    it('can set `mediaName()` with a `Closure`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->mediaName(static fn (): string => 'dynamic-name');
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getMediaName($file))->toBe('dynamic-name');
    });

    it('can clear `mediaName()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->mediaName('custom-name')
            ->mediaName(null);
        $file = Mockery::mock(TemporaryUploadedFile::class);

        expect($component->getMediaName($file))->toBeNull();
    });
});

describe('media filter', function (): void {
    it('defaults `hasMediaFilter()` to `false`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media');

        expect($component->hasMediaFilter())->toBeFalse();
    });

    it('can set `filterMediaUsing()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->filterMediaUsing(static fn (Collection $media): Collection => $media);

        expect($component->hasMediaFilter())->toBeTrue();
    });

    it('can clear `filterMediaUsing()` with `null`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->filterMediaUsing(static fn (Collection $media): Collection => $media)
            ->filterMediaUsing(null);

        expect($component->hasMediaFilter())->toBeFalse();
    });

    it('can filter a media collection with `filterMedia()`', function (): void {
        $component = SpatieMediaLibraryFileUpload::make('media')
            ->filterMediaUsing(static fn (Collection $media): Collection => $media->filter(
                static fn ($item): bool => $item['type'] === 'image',
            ));

        $media = new Collection([
            ['type' => 'image', 'uuid' => 'a'],
            ['type' => 'document', 'uuid' => 'b'],
            ['type' => 'image', 'uuid' => 'c'],
        ]);

        $filtered = $component->filterMedia($media);

        expect($filtered)->toHaveCount(2);
        expect($filtered->pluck('uuid')->values()->all())->toBe(['a', 'c']);
    });
});

describe('integration', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
    });

    it('can load existing media into form state', function (): void {
        $record = MediaPost::factory()->create();

        $mediaItem = $record->addMediaFromString('test-content')
            ->usingFileName('avatar.jpg')
            ->usingName('avatar')
            ->toMediaCollection('avatars');

        $record = $record->fresh();
        $mediaItem->refresh();

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->assertFormSet(function (array $state) use ($mediaItem): array {
                expect($state['avatar'])->toBeArray();
                expect($state['avatar'])->toHaveKey($mediaItem->uuid);

                return [];
            });
    });

    it('loads no media when collection is empty', function (): void {
        $record = MediaPost::factory()->create();

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->assertFormSet(function (array $state): array {
                expect($state['avatar'])->toBeEmpty();

                return [];
            });
    });

    it('can upload media and save to the collection', function (): void {
        $record = MediaPost::factory()->create();

        $file = UploadedFile::fake()->image('avatar.jpg');

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->fillForm([
                'avatar' => [$file],
            ])
            ->call('save');

        $record->refresh();

        expect($record->getMedia('avatars'))->toHaveCount(1);
        expect($record->getMedia('avatars')->first()->file_name)->toEndWith('.jpg');
    });

    it("does not reject the record's own media when `preventFilePathTampering()` is enabled globally", function (): void {
        FileUpload::configureUsing(fn (FileUpload $component): FileUpload => $component->preventFilePathTampering());

        $record = MediaPost::factory()->create();

        $record->addMediaFromString('test-content')
            ->usingFileName('avatar.jpg')
            ->toMediaCollection('avatars');

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($record->fresh()->getMedia('avatars'))->toHaveCount(1);
    });

    it('can delete abandoned media on save', function (): void {
        $record = MediaPost::factory()->create();

        $record->addMediaFromString('first-file')
            ->usingFileName('first.jpg')
            ->toMediaCollection('avatars');

        $record->addMediaFromString('second-file')
            ->usingFileName('second.jpg')
            ->toMediaCollection('avatars');

        $record->load('media');

        expect($record->getMedia('avatars'))->toHaveCount(2);

        $file = UploadedFile::fake()->image('new-avatar.jpg');

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->fillForm([
                'avatar' => [$file],
            ])
            ->call('save');

        $record->refresh();

        // Old media should be deleted, only the new one should remain
        expect($record->getMedia('avatars'))->toHaveCount(1);
        expect($record->getMedia('avatars')->first()->file_name)->toEndWith('.jpg');
    });

    it('honors `deletable()` when submitted media is missing', function (bool $isDeletable, bool $useClosure): void {
        Media::observe(app(MediaObserver::class));
        config()->set('media-library.file_remover_class', DefaultFileRemover::class);

        $record = MediaPost::factory()->create();
        $media = $record->addMediaFromString('existing')
            ->usingFileName('existing.txt')
            ->toMediaCollection('avatars');
        $mediaPath = $media->getPathRelativeToRoot();

        SpatieMediaLibraryFileUpload::configureUsing(
            static fn (SpatieMediaLibraryFileUpload $component) => $component
                ->deletable($useClosure ? static fn (): bool => $isDeletable : $isDeletable),
            during: function () use ($record): void {
                livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
                    ->set('data.avatar', [])
                    ->call('save')
                    ->assertHasNoFormErrors();
            },
        );

        expect($media->fresh() !== null)->toBe(! $isDeletable);
        expect(Storage::disk('public')->exists($mediaPath))->toBe(! $isDeletable);
    })->with([true, false])->with([false, true]);

    it('ignores new uploads but saves the existing media in the state of a disabled field', function (bool $shouldSaveRelationshipsWhenDisabled): void {
        $record = MediaPost::factory()->create();
        $removedMedia = $record->addMediaFromString('removed')
            ->usingFileName('removed.txt')
            ->toMediaCollection('avatars');
        $keptMedia = $record->addMediaFromString('kept')
            ->usingFileName('kept.txt')
            ->toMediaCollection('avatars');

        SpatieMediaLibraryFileUpload::configureUsing(
            static fn (SpatieMediaLibraryFileUpload $component) => $shouldSaveRelationshipsWhenDisabled
                ? $component->disabled()->saveRelationshipsWhenDisabled()
                : $component->disabled()->saved(),
            during: function () use ($record, $keptMedia): void {
                livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
                    ->set('data.avatar', [$keptMedia->uuid => $keptMedia->uuid])
                    ->fillForm(['avatar.new-upload' => UploadedFile::fake()->createWithContent('new.txt', 'new')])
                    ->call('save')
                    ->assertHasNoFormErrors();
            },
        );

        expect($record->fresh()->getMedia('avatars')->modelKeys())->toBe([$keptMedia->getKey()]);
    })->with([
        '`disabled()->saved()`' => false,
        '`disabled()->saveRelationshipsWhenDisabled()`' => true,
    ]);

    it('still uploads media with configured metadata and reorders existing media when `deletable(false)`', function (): void {
        Media::observe(app(MediaObserver::class));
        config()->set('media-library.file_remover_class', DefaultFileRemover::class);

        $record = MediaPost::factory()->create();
        $firstMedia = $record->addMediaFromString('first')
            ->usingFileName('first.txt')
            ->toMediaCollection('avatars');
        $secondMedia = $record->addMediaFromString('second')
            ->usingFileName('second.txt')
            ->toMediaCollection('avatars');
        $omittedMedia = $record->addMediaFromString('omitted')
            ->usingFileName('omitted.txt')
            ->toMediaCollection('avatars');

        $firstMedia->refresh();
        $secondMedia->refresh();

        SpatieMediaLibraryFileUpload::configureUsing(
            static fn (SpatieMediaLibraryFileUpload $component) => $component
                ->deletable(false)
                ->mediaName('New media')
                ->customProperties(['alt' => 'New description']),
            during: function () use ($record, $firstMedia, $secondMedia): void {
                livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
                    ->set('data.avatar', [
                        $secondMedia->uuid => $secondMedia->uuid,
                        $firstMedia->uuid => $firstMedia->uuid,
                    ])
                    ->fillForm(['avatar.new-upload' => UploadedFile::fake()->image('new.jpg')])
                    ->call('save')
                    ->assertHasNoFormErrors();
            },
        );

        $media = $record->fresh()->getMedia('avatars');
        $uploadedMedia = $media->firstWhere('name', 'New media');
        expect($media)->toHaveCount(4)
            ->and($omittedMedia->fresh())->not->toBeNull()
            ->and((int) $secondMedia->fresh()->order_column)->toBe(1)
            ->and((int) $firstMedia->fresh()->order_column)->toBe(2)
            ->and($uploadedMedia)->not->toBeNull()
            ->and($uploadedMedia->getCustomProperty('alt'))->toBe('New description');
        Storage::disk($uploadedMedia->disk)->assertExists($uploadedMedia->getPathRelativeToRoot());
    });

    it('counts the media that saving keeps toward `maxFiles()`', function (bool $isDeletable, string $keys): void {
        $record = MediaPost::factory()->create();
        $existingMedia = collect(['first', 'second'])->map(fn (string $name): Media => $record
            ->addMediaFromString($name)
            ->usingFileName("{$name}.txt")
            ->toMediaCollection('avatars'));

        SpatieMediaLibraryFileUpload::configureUsing(
            static fn (SpatieMediaLibraryFileUpload $component) => $component
                ->maxFiles(2)
                ->deletable($isDeletable),
            during: function () use ($record, $existingMedia, $keys): void {
                $newKeys = $keys === 'existing' ? $existingMedia->pluck('uuid')->all() : ['new-1', 'new-2'];

                livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
                    ->set('data.avatar', [])
                    ->set("data.avatar.{$newKeys[0]}", UploadedFile::fake()->image('one.jpg'))
                    ->set("data.avatar.{$newKeys[1]}", UploadedFile::fake()->image('two.jpg'))
                    ->call('save')
                    ->assertSee('The avatar field must not have more than 2 items.');
            },
        );

        expect($record->fresh()->getMedia('avatars'))->toHaveCount(2);
    })->with([
        'not deletable, new keys' => [false, 'new'],
        'deletable, existing media keys' => [true, 'existing'],
    ]);

    it('applies the media filter before selecting abandoned files to delete', function (): void {
        $record = MediaPost::factory()->create();

        $permittedMedia = $record->addMediaFromString('permitted')
            ->usingFileName('permitted.txt')
            ->toMediaCollection('avatars');
        $excludedMedia = $record->addMediaFromString('excluded')
            ->usingFileName('excluded.txt')
            ->toMediaCollection('avatars');

        $permittedMedia->refresh();
        $excludedMedia->refresh();

        SpatieMediaLibraryFileUpload::configureUsing(
            static fn (SpatieMediaLibraryFileUpload $component) => $component
                ->filterMediaUsing(static fn (Collection $media): Collection => $media->take(1)),
            during: function () use ($record, $permittedMedia): void {
                livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
                    ->assertFormSet(['avatar' => $permittedMedia->uuid])
                    ->call('save')
                    ->assertHasNoFormErrors();
            },
        );

        expect($record->fresh()->getMedia('avatars')->pluck('uuid')->all())
            ->toBe([$permittedMedia->uuid, $excludedMedia->uuid]);
    });

    it('does not affect media in other collections', function (): void {
        $record = MediaPost::factory()->create();

        $record->addMediaFromString('other-content')
            ->usingFileName('document.pdf')
            ->toMediaCollection('documents');

        $file = UploadedFile::fake()->image('avatar.jpg');

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->fillForm([
                'avatar' => [$file],
            ])
            ->call('save');

        $record->refresh();

        expect($record->getMedia('documents'))->toHaveCount(1);
        expect($record->getMedia('avatars'))->toHaveCount(1);
    });

    it('does not reorder media belonging to other records when submitted UUIDs are tampered', function (): void {
        $recordA = MediaPost::factory()->create();
        $recordB = MediaPost::factory()->create();

        $recordA->addMediaFromString('a1')
            ->usingFileName('a1.jpg')
            ->toMediaCollection('avatars');

        $firstOtherRecordMedia = $recordB->addMediaFromString('b1')
            ->usingFileName('b1.jpg')
            ->toMediaCollection('avatars');

        $secondOtherRecordMedia = $recordB->addMediaFromString('b2')
            ->usingFileName('b2.jpg')
            ->toMediaCollection('avatars');

        $originalOtherRecordOrder = [
            $firstOtherRecordMedia->uuid => $firstOtherRecordMedia->order_column,
            $secondOtherRecordMedia->uuid => $secondOtherRecordMedia->order_column,
        ];

        livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $recordA->fresh()])
            ->set('data.avatar', [
                $secondOtherRecordMedia->uuid => $secondOtherRecordMedia->uuid,
                $firstOtherRecordMedia->uuid => $firstOtherRecordMedia->uuid,
            ])
            ->call('save');

        expect($firstOtherRecordMedia->fresh()->order_column)->toBe($originalOtherRecordOrder[$firstOtherRecordMedia->uuid]);
        expect($secondOtherRecordMedia->fresh()->order_column)->toBe($originalOtherRecordOrder[$secondOtherRecordMedia->uuid]);
    });

    it('does not reorder media in another collection on the same record when submitted UUIDs are tampered', function (): void {
        $record = MediaPost::factory()->create();

        $record->addMediaFromString('a1')
            ->usingFileName('a1.jpg')
            ->toMediaCollection('avatars');

        $firstDocument = $record->addMediaFromString('d1')
            ->usingFileName('d1.pdf')
            ->toMediaCollection('documents');

        $secondDocument = $record->addMediaFromString('d2')
            ->usingFileName('d2.pdf')
            ->toMediaCollection('documents');

        $originalDocumentsOrder = [
            $firstDocument->uuid => $firstDocument->order_column,
            $secondDocument->uuid => $secondDocument->order_column,
        ];

        livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->set('data.avatar', [
                $secondDocument->uuid => $secondDocument->uuid,
                $firstDocument->uuid => $firstDocument->uuid,
            ])
            ->call('save');

        expect($firstDocument->fresh()->order_column)->toBe($originalDocumentsOrder[$firstDocument->uuid]);
        expect($secondDocument->fresh()->order_column)->toBe($originalDocumentsOrder[$secondDocument->uuid]);
    });

    it("does not attach another record's media when its UUID is submitted", function (): void {
        FileUpload::configureUsing(fn (FileUpload $component): FileUpload => $component->preventFilePathTampering());

        $recordA = MediaPost::factory()->create();
        $recordB = MediaPost::factory()->create();

        $otherRecordMedia = $recordB->addMediaFromString('b1')
            ->usingFileName('b1.jpg')
            ->toMediaCollection('avatars');

        livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $recordA->fresh()])
            ->set('data.avatar', [$otherRecordMedia->uuid => $otherRecordMedia->uuid])
            ->call('save')
            ->assertHasNoFormErrors();

        // The submitted UUID belongs to another record, so it must not be attached
        // here, and the other record must keep its media intact.
        expect($recordA->fresh()->getMedia('avatars'))->toHaveCount(0);
        expect($recordB->fresh()->getMedia('avatars')->pluck('uuid')->all())->toBe([$otherRecordMedia->fresh()->uuid]);
    });

    it("does not expose another record's media through the field when its UUID is submitted", function (): void {
        FileUpload::configureUsing(fn (FileUpload $component): FileUpload => $component->preventFilePathTampering());

        $recordA = MediaPost::factory()->create();
        $recordB = MediaPost::factory()->create();

        $otherRecordMedia = $recordB->addMediaFromString('b1')
            ->usingFileName('b1.jpg')
            ->toMediaCollection('avatars');

        $component = livewire(SpatieMediaLibraryFileUploadForm::class, ['record' => $recordA->fresh()])
            ->set('data.avatar', [$otherRecordMedia->uuid => $otherRecordMedia->uuid])
            ->instance();

        $field = $component->form->getComponents()[0];
        $uploadedFiles = $field->getUploadedFiles();

        // Resolving the file is scoped to the current record's media, so the other
        // record's file name and URL are never resolved.
        expect($uploadedFiles[$otherRecordMedia->uuid]['name'] ?? null)->toBeNull();
        expect($uploadedFiles[$otherRecordMedia->uuid]['size'] ?? null)->toBeNull();
        expect($uploadedFiles[$otherRecordMedia->uuid]['type'] ?? null)->toBeNull();
        expect($uploadedFiles[$otherRecordMedia->uuid]['url'] ?? null)->toBeNull();
    });

    it('does not expose media outside the field scope when its UUID is submitted', function (string $collection, string $form): void {
        $record = MediaPost::factory()->create();

        $media = $record->addMediaFromString('excluded-content')
            ->usingFileName('excluded.txt')
            ->usingName('Excluded media')
            ->withCustomProperties(['allowed' => false])
            ->toMediaCollection($collection);

        $component = livewire($form, ['record' => $record->fresh()])
            ->set('data.avatar', [$media->uuid => $media->uuid])
            ->instance();

        $uploadedFiles = $component->form->getComponents()[0]->getUploadedFiles();

        expect($uploadedFiles[$media->uuid]['name'] ?? null)->toBeNull();
        expect($uploadedFiles[$media->uuid]['size'] ?? null)->toBeNull();
        expect($uploadedFiles[$media->uuid]['type'] ?? null)->toBeNull();
        expect($uploadedFiles[$media->uuid]['url'] ?? null)->toBeNull();
    })->with([
        'same record, other collection' => ['documents', SpatieMediaLibraryFileUploadForm::class],
        'same collection, filter-excluded' => ['avatars', FilteredSpatieMediaLibraryFileUploadForm::class],
    ]);

    it('resolves permitted media metadata and original or conversion URLs', function (?string $conversion, string $expectedFile, string $visibility, bool $supportsTemporaryUrls): void {
        $this->freezeTime();

        config()->set('media-library.image_generators', [Image::class]);
        config()->set('media-library.queue_conversions_by_default', false);
        config()->set('media-library.version_urls', false);

        Storage::fake('public', ['url' => 'https://media.example']);

        // Laravel binds the URL builder to the filesystem adapter, so it cannot be `static`.
        Storage::disk('public')->buildTemporaryUrlsUsing(
            fn (string $path, DateTimeInterface $expiration): string => $supportsTemporaryUrls
                ? "https://signed.example/{$path}?expires={$expiration->getTimestamp()}"
                : throw new RuntimeException('This driver does not support creating temporary URLs.'),
        );

        $record = MediaPostWithConversions::create(['title' => 'Post with permitted media']);
        $media = $record->addMedia(UploadedFile::fake()->image('avatar.jpg'))
            ->usingName('Permitted media')
            ->withCustomProperties(['allowed' => true])
            ->toMediaCollection('avatars');

        $media->refresh();

        $component = livewire(FilteredSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->assertFormSet(['avatar' => [$media->uuid]])
            ->set('data.avatar', [strtoupper($media->uuid) => strtoupper($media->uuid)])
            ->instance();

        $field = $component->form->getComponents()[0]
            ->disk('public')
            ->visibility($visibility)
            ->conversion($conversion);

        $expectedPath = "{$media->getKey()}/{$expectedFile}";
        Storage::disk('public')->assertExists($expectedPath);

        $expectedUrl = (($visibility === 'private') && $supportsTemporaryUrls)
            ? "https://signed.example/{$expectedPath}?expires=" . now()->addMinutes(30)->endOfHour()->getTimestamp()
            : "https://media.example/{$expectedPath}";

        expect($field->getUploadedFiles()[strtoupper($media->uuid)])->toBe([
            'name' => 'Permitted media',
            'size' => $media->size,
            'type' => 'image/jpeg',
            'url' => $expectedUrl,
        ]);
    })->with([
        'original' => [null, 'avatar.jpg'],
        'generated conversion' => ['thumb', 'conversions/avatar-thumb.webp'],
        'missing conversion falls back to original' => ['missing', 'avatar.jpg'],
    ])->with([
        'public URL' => ['public', true],
        'private temporary URL' => ['private', true],
        'unsupported temporary URL falls back to permanent URL' => ['private', false],
    ]);
});

describe('reordering', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
    });

    it('can reorder existing media', function (): void {
        $record = MediaPost::factory()->create();

        $firstMedia = $record->addMediaFromString('first-file')
            ->usingFileName('first.jpg')
            ->toMediaCollection('avatars');

        $secondMedia = $record->addMediaFromString('second-file')
            ->usingFileName('second.jpg')
            ->toMediaCollection('avatars');

        livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->set('data.avatar', [
                $secondMedia->uuid => $secondMedia->uuid,
                $firstMedia->uuid => $firstMedia->uuid,
            ])
            ->call('save');

        expect($record->fresh()->getMedia('avatars')->pluck('uuid')->all())
            ->toBe([$secondMedia->fresh()->uuid, $firstMedia->fresh()->uuid]);
    });

    it('saves the position of new uploads between existing media', function (): void {
        Media::observe(MediaObserver::class);

        $record = MediaPost::factory()->create();

        foreach (['first', 'second'] as $name) {
            $record->addMediaFromString($name)
                ->usingName($name)
                ->usingFileName("{$name}.jpg")
                ->toMediaCollection('avatars');
        }

        [$firstMedia, $secondMedia] = $record->fresh()->getMedia('avatars')->all();

        livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->set('data.avatar.new-cover', UploadedFile::fake()->image('new-cover.jpg'))
            ->set('data.avatar.new-middle', UploadedFile::fake()->image('new-middle.jpg'))
            ->call('callSchemaComponentMethod', 'form.avatar', 'reorderUploadedFiles', [
                'fileKeys' => ['new-cover', $secondMedia->uuid, 'new-middle', $firstMedia->uuid],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($record->fresh()->getMedia('avatars')->pluck('name')->all())
            ->toBe(['new-cover', 'second', 'new-middle', 'first']);
    });

    it('ignores filter-excluded media submitted in reverse order while reordering permitted media', function (): void {
        $record = MediaPost::factory()->create();

        $firstPermittedMedia = $record->addMediaFromString('first-permitted')
            ->usingFileName('first-permitted.txt')
            ->withCustomProperties(['allowed' => true])
            ->withProperties(['order_column' => 1])
            ->toMediaCollection('avatars');
        $secondPermittedMedia = $record->addMediaFromString('second-permitted')
            ->usingFileName('second-permitted.txt')
            ->withCustomProperties(['allowed' => true])
            ->withProperties(['order_column' => 2])
            ->toMediaCollection('avatars');
        $firstExcludedMedia = $record->addMediaFromString('first-excluded')
            ->usingFileName('first-excluded.txt')
            ->withCustomProperties(['allowed' => false])
            ->withProperties(['order_column' => 7])
            ->toMediaCollection('avatars');
        $secondExcludedMedia = $record->addMediaFromString('second-excluded')
            ->usingFileName('second-excluded.txt')
            ->withCustomProperties(['allowed' => false])
            ->withProperties(['order_column' => 9])
            ->toMediaCollection('avatars');

        $firstPermittedMedia->refresh();
        $secondPermittedMedia->refresh();

        $originalExcludedOrder = [$firstExcludedMedia->fresh()->order_column, $secondExcludedMedia->fresh()->order_column];

        livewire(FilteredSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->assertFormSet(['avatar' => [
                $firstPermittedMedia->uuid,
                $secondPermittedMedia->uuid,
            ]])
            ->set('data.avatar', [
                $secondExcludedMedia->uuid => $secondExcludedMedia->uuid,
                strtoupper($secondPermittedMedia->uuid) => strtoupper($secondPermittedMedia->uuid),
                $firstExcludedMedia->uuid => $firstExcludedMedia->uuid,
                $firstPermittedMedia->uuid => $firstPermittedMedia->uuid,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect([$firstExcludedMedia->fresh()->order_column, $secondExcludedMedia->fresh()->order_column])
            ->toBe($originalExcludedOrder);
        expect((int) $secondPermittedMedia->fresh()->order_column)->toBe(1);
        expect((int) $firstPermittedMedia->fresh()->order_column)->toBe(2);
    });

    it('only updates stored media order when the dynamic `reorderable()` condition is `true`', function (): void {
        $record = MediaPost::factory()->create();
        $firstMedia = $record->addMediaFromString('first-file')
            ->usingFileName('first.txt')
            ->withProperties(['order_column' => 1])
            ->toMediaCollection('avatars');
        $secondMedia = $record->addMediaFromString('second-file')
            ->usingFileName('second.txt')
            ->withProperties(['order_column' => 2])
            ->toMediaCollection('avatars');

        $isReorderable = false;
        $field = SpatieMediaLibraryFileUpload::make('avatar')
            ->container(Schema::make(LivewireFixture::make())->statePath('data')->model($record))
            ->collection('avatars')
            ->multiple()
            ->reorderable(static function () use (&$isReorderable): bool {
                return $isReorderable;
            });
        $field->rawState([
            $secondMedia->uuid => $secondMedia->uuid,
            $firstMedia->uuid => $firstMedia->uuid,
        ]);

        $field->saveUploadedFiles();

        expect($record->fresh()->getMedia('avatars')->pluck('uuid')->all())
            ->toBe([$firstMedia->fresh()->uuid, $secondMedia->fresh()->uuid]);

        $isReorderable = true;
        $field->saveUploadedFiles();

        expect($record->fresh()->getMedia('avatars')->pluck('uuid')->all())
            ->toBe([$secondMedia->fresh()->uuid, $firstMedia->fresh()->uuid]);
    });

    it('keeps the stored media UUID in the state of a `reorderable()` field after saving an upload', function (): void {
        $record = MediaPost::factory()->create();

        $file = UploadedFile::fake()->image('avatar.jpg');

        $livewireComponent = livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->fillForm([
                'avatar' => [$file],
            ])
            ->call('save');

        $record->refresh();

        expect($record->getMedia('avatars'))->toHaveCount(1);

        $mediaUuid = $record->getMedia('avatars')->first()->uuid;

        $livewireComponent->assertFormSet(function (array $state) use ($mediaUuid): array {
            expect($state['avatar'])->toBeArray();
            expect(array_values($state['avatar']))->toBe([$mediaUuid]);

            return [];
        });
    });

    it('replaces a consumed `TemporaryUploadedFile` with the stored media UUID in state when uploading alongside existing media in a `reorderable()` field', function (): void {
        $record = MediaPost::factory()->create();

        $existingMedia = $record->addMediaFromString('existing-file')
            ->usingFileName('existing.jpg')
            ->toMediaCollection('avatars');

        $file = UploadedFile::fake()->image('new-avatar.jpg');

        $livewireComponent = livewire(ReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record->fresh()])
            ->fillForm([
                'avatar' => [
                    $existingMedia->uuid => $existingMedia->uuid,
                    'new-file-key' => $file,
                ],
            ])
            ->call('save');

        $record->refresh();

        expect($record->getMedia('avatars'))->toHaveCount(2);

        $existingMedia->refresh();

        $newMediaUuid = $record->getMedia('avatars')
            ->pluck('uuid')
            ->first(static fn (string $uuid): bool => $uuid !== $existingMedia->uuid);

        $livewireComponent->assertFormSet(function (array $state) use ($existingMedia, $newMediaUuid): array {
            expect($state['avatar'])->toBeArray();
            expect(array_values($state['avatar']))->toEqualCanonicalizing([$existingMedia->uuid, $newMediaUuid]);

            return [];
        });
    });

    // In a full form request, `Schema::getState()` reloads the state from the
    // relationship immediately after saving, which hides any state corruption
    // caused by the reorder callback. A `Repeater` validates its items against
    // the state before any reload happens, so the state must already be correct
    // when `saveUploadedFiles()` returns. This test asserts at that point.
    it('keeps the stored media UUID in state when `saveUploadedFiles()` runs on a `reorderable()` field with a newly uploaded file', function (): void {
        $record = MediaPost::factory()->create();

        $existingMedia = $record->addMediaFromString('existing-file')
            ->usingFileName('existing.jpg')
            ->toMediaCollection('avatars');

        Storage::fake('tmp-for-tests');

        $temporaryFileName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(
            UploadedFile::fake()->image('new-avatar.jpg'),
        );
        Storage::disk('tmp-for-tests')->put("livewire-tmp/{$temporaryFileName}", 'new-file-content');

        $temporaryFile = TemporaryUploadedFile::createFromLivewire($temporaryFileName);

        $field = SpatieMediaLibraryFileUpload::make('avatar')
            ->collection('avatars')
            ->multiple()
            ->reorderable()
            ->container(
                Schema::make(LivewireFixture::make())
                    ->statePath('data')
                    ->model($record),
            );

        $field->rawState([
            $existingMedia->uuid => $existingMedia->uuid,
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        $record->refresh();

        expect($record->getMedia('avatars'))->toHaveCount(2);

        $existingMedia->refresh();

        $newMediaUuid = $record->getMedia('avatars')
            ->pluck('uuid')
            ->first(static fn (string $uuid): bool => $uuid !== $existingMedia->uuid);

        expect(array_map(strtolower(...), array_values($field->getRawState())))
            ->toBe([strtolower($existingMedia->uuid), strtolower($newMediaUuid)]);
    });

    it('can save a single `reorderable()` file upload', function (): void {
        $record = MediaPost::factory()->create();

        $file = UploadedFile::fake()->image('avatar.jpg');

        livewire(SingleReorderableSpatieMediaLibraryFileUploadForm::class, ['record' => $record])
            ->fillForm([
                'avatar' => [$file],
            ])
            ->call('save');

        $record->refresh();

        expect($record->getMedia('avatars'))->toHaveCount(1);
        expect($record->getMedia('avatars')->first()->file_name)->toEndWith('.jpg');
    });
});

class ReorderableSpatieMediaLibraryFileUploadForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use WithFileUploads;

    public $data = [];

    public MediaPost $record;

    public function mount(MediaPost $record): void
    {
        $this->record = $record;
        $this->form->fill([]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                SpatieMediaLibraryFileUpload::make('avatar')
                    ->collection('avatars')
                    ->multiple()
                    ->reorderable(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
        $this->form->saveRelationships();
    }

    public function render(): View
    {
        return view('livewire.form');
    }
}

class SingleReorderableSpatieMediaLibraryFileUploadForm extends ReorderableSpatieMediaLibraryFileUploadForm
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                SpatieMediaLibraryFileUpload::make('avatar')
                    ->collection('avatars')
                    ->reorderable(),
            ])
            ->model($this->record)
            ->statePath('data');
    }
}

class FilteredSpatieMediaLibraryFileUploadForm extends ReorderableSpatieMediaLibraryFileUploadForm
{
    public function form(Schema $form): Schema
    {
        $form = parent::form($form);

        $form->getComponents()[0]
            ->filterMediaUsing(static fn (Collection $media): Collection => $media->where('custom_properties.allowed', true));

        return $form;
    }
}
