<?php

namespace Filament\Tests\Forms\Components;

use Aws\CommandInterface;
use Aws\S3\Exception\S3Exception;
use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\FakeS3Disk;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Models\UserWithJsonAccessor;
use Filament\Tests\TestCase;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Livewire\Facades\GenerateSignedUploadUrlFacade;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use RuntimeException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('file conversion', function (): void {
    it('converts `UploadedFile` objects to `TemporaryUploadedFile`', function (): void {
        livewire(TestComponentWithFileUpload::class)
            ->fillForm([
                'single-file' => UploadedFile::fake()->image('single-file.jpg'),
                'multiple-files' => [
                    UploadedFile::fake()->image('multiple-file1.jpg'),
                    UploadedFile::fake()->image('multiple-file2.jpg'),
                ],
            ])
            ->assertSchemaStateSet(function (array $data): void {
                expect($data['single-file'][0])->toBeInstanceOf(TemporaryUploadedFile::class)
                    ->and($data['multiple-files'][0])->toBeInstanceOf(TemporaryUploadedFile::class)
                    ->and($data['multiple-files'][1])->toBeInstanceOf(TemporaryUploadedFile::class);
            });
    });
});

describe('disk', function (): void {
    it('should have local disk by default', function (): void {
        $upload = FileUpload::make('test_file');
        expect($upload->getDiskName())->toBe('local');
    });

    it('overrides disk name using config', function (): void {
        config()->set('filament.default_filesystem_disk', 'public');

        $disk = config('filament.default_filesystem_disk');

        $upload = FileUpload::make('test_file');
        expect($upload->getDiskName())->toBe($disk);
    });

    it('prioritizes disk name from method', function (): void {
        $upload = FileUpload::make('test_file')
            ->disk('s3');
        expect($upload->getDiskName())->toBe('s3');
    });
});

describe('visibility', function (): void {
    it('should have private visibility by default', function (): void {
        $upload = FileUpload::make('test_file');
        expect($upload->getVisibility())->toBe('private');
    });

    it('overrides visibility from disk', function (): void {
        $upload1 = FileUpload::make('test_file')
            ->disk('public');
        expect($upload1->getVisibility())->toBe('public');

        $upload2 = FileUpload::make('test_file')
            ->disk('local');
        expect($upload2->getVisibility())->toBe('private');
    });

    it('prioritizes visibility from method', function (): void {
        $upload1 = FileUpload::make('test_file')
            ->visibility('public');
        expect($upload1->getVisibility())->toBe('public');

        $upload2 = FileUpload::make('test_file')
            ->visibility('private');
        expect($upload2->getVisibility())->toBe('private');
    });
});

describe('validation', function (): void {
    it('can use `requiredIf()` and fails validation when condition is met', function (): void {
        $rules = [];
        $errors = [];

        try {
            Schema::make(Livewire::make())
                ->statePath('data')
                ->components([
                    $field1 = (new Field('type'))
                        ->default('file'),
                    $field2 = FileUpload::make('document')
                        ->requiredIf('type', 'file'),
                ])
                ->fill()
                ->validate();
        } catch (ValidationException $exception) {
            $rules = array_keys($exception->validator->failed()[$field2->getStatePath()] ?? []);
            $errors = $exception->validator->errors()->get($field2->getStatePath());
        }

        expect($rules)
            ->toContain('RequiredIf');

        expect($errors)
            ->toContain('The document field is required when type is file.');
    });

    it('can use `requiredIf()` and passes validation when condition is not met', function (): void {
        $validationPassed = false;

        try {
            Schema::make(Livewire::make())
                ->statePath('data')
                ->components([
                    (new Field('type'))
                        ->default('text'),
                    FileUpload::make('document')
                        ->requiredIf('type', 'file'),
                ])
                ->fill()
                ->validate();

            $validationPassed = true;
        } catch (ValidationException) {
            $validationPassed = false;
        }

        expect($validationPassed)->toBeTrue();
    });

    it('can use `requiredUnless()` and fails validation when condition is not met', function (): void {
        $rules = [];
        $errors = [];

        try {
            Schema::make(Livewire::make())
                ->statePath('data')
                ->components([
                    $field1 = (new Field('type'))
                        ->default('text'),
                    $field2 = FileUpload::make('document')
                        ->requiredUnless('type', 'file'),
                ])
                ->fill()
                ->validate();
        } catch (ValidationException $exception) {
            $rules = array_keys($exception->validator->failed()[$field2->getStatePath()] ?? []);
            $errors = $exception->validator->errors()->get($field2->getStatePath());
        }

        expect($rules)
            ->toContain('RequiredUnless');

        expect($errors)
            ->toContain('The document field is required unless type is in file.');
    });

    it('can use `requiredUnless()` and passes validation when condition is met', function (): void {
        $validationPassed = false;

        try {
            Schema::make(Livewire::make())
                ->statePath('data')
                ->components([
                    (new Field('type'))
                        ->default('file'),
                    FileUpload::make('document')
                        ->requiredUnless('type', 'file'),
                ])
                ->fill()
                ->validate();

            $validationPassed = true;
        } catch (ValidationException) {
            $validationPassed = false;
        }

        expect($validationPassed)->toBeTrue();
    });

    it('applies `rule()` to individual files, not the array', function (): void {
        $field = FileUpload::make('document')
            ->rule('mimetypes:image/png');

        $rules = $field->getValidationRules();

        $stringRules = array_filter($rules, is_string(...));
        expect($stringRules)->not->toContain('mimetypes:image/png');
    });

    it('can use `maxSize()` and fails validation when file exceeds limit', function (): void {
        livewire(TestComponentWithMaxSizeFileUpload::class)
            ->fillForm([
                'document' => UploadedFile::fake()->create('document.pdf', 200),
            ])
            ->call('save')
            ->assertHasFormErrors(['document']);
    });

    it('can use `maxSize()` and passes validation when file is within limit', function (): void {
        livewire(TestComponentWithMaxSizeFileUpload::class)
            ->fillForm([
                'document' => UploadedFile::fake()->create('document.pdf', 50),
            ])
            ->call('save')
            ->assertHasNoFormErrors(['document']);
    });

    it('can use `minSize()` and fails validation when file is below limit', function (): void {
        livewire(TestComponentWithMinSizeFileUpload::class)
            ->fillForm([
                'document' => UploadedFile::fake()->create('document.pdf', 50),
            ])
            ->call('save')
            ->assertHasFormErrors(['document']);
    });

    it('can use `minSize()` and passes validation when file meets limit', function (): void {
        livewire(TestComponentWithMinSizeFileUpload::class)
            ->fillForm([
                'document' => UploadedFile::fake()->create('document.pdf', 150),
            ])
            ->call('save')
            ->assertHasNoFormErrors(['document']);
    });

    it('only validates the minimum size when `minSize()` does not return `null`', function (): void {
        $file = UploadedFile::fake()->create('document.pdf', 50);

        livewire(TestComponentWithConditionalMinSizeFileUpload::class, ['hasMinSize' => false])
            ->fillForm(['document' => $file])
            ->call('save')
            ->assertHasNoFormErrors(['document']);

        livewire(TestComponentWithConditionalMinSizeFileUpload::class, ['hasMinSize' => true])
            ->fillForm(['document' => $file])
            ->call('save')
            ->assertHasFormErrors(['document']);
    });

    it('can use `maxSize()` with nested state path and fails validation when file exceeds limit', function (): void {
        livewire(TestComponentWithNestedMaxSizeFileUpload::class)
            ->fillForm([
                'files' => [
                    'test' => UploadedFile::fake()->create('document.pdf', 200),
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['files.test']);
    });

    it('can use `maxSize()` with nested state path and passes validation when file is within limit', function (): void {
        livewire(TestComponentWithNestedMaxSizeFileUpload::class)
            ->fillForm([
                'files' => [
                    'test' => UploadedFile::fake()->create('document.pdf', 50),
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors(['files.test']);
    });

    it('can use `minSize()` with nested state path and fails validation when file is below limit', function (): void {
        livewire(TestComponentWithNestedMinSizeFileUpload::class)
            ->fillForm([
                'files' => [
                    'test' => UploadedFile::fake()->create('document.pdf', 50),
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['files.test']);
    });

    it('can use `minSize()` with nested state path and passes validation when file meets limit', function (): void {
        livewire(TestComponentWithNestedMinSizeFileUpload::class)
            ->fillForm([
                'files' => [
                    'test' => UploadedFile::fake()->create('document.pdf', 150),
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors(['files.test']);
    });

    it('rejects a `.php` client filename when `acceptedFileTypes()` is used', function (): void {
        Storage::fake('local');

        livewire(TestComponentWithAcceptedFileTypesUpload::class)
            ->fillForm([
                'avatar' => UploadedFile::fake()->image('shell.php'),
            ])
            ->call('save')
            ->assertHasFormErrors(['avatar']);
    });
});

describe('moving files to the record directory', function (): void {
    it('stores files uploaded on create in the directory resolved without a record by default', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class)
            ->fillForm(['status' => UploadedFile::fake()->image('image.png')])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(User::find($component->get('recordKey'))->status)->toBe('attachments/image.png')
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeTrue();
    });

    it('moves files uploaded on create to the record directory when using `moveFilesToRecordDirectory()`', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true])
            ->fillForm(['status' => UploadedFile::fake()->image('image.png')])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = User::find($component->get('recordKey'));

        expect($record->status)->toBe("attachments/{$record->getKey()}/image.png")
            ->and(Storage::disk('local')->exists("attachments/{$record->getKey()}/image.png"))->toBeTrue()
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeFalse();
    });

    it('leaves the record pointing to the existing file when the file cannot be moved', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true, 'shouldFailToMoveFiles' => true])
            ->fillForm(['status' => UploadedFile::fake()->image('image.png')])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = User::find($component->get('recordKey'));

        expect($record->status)->toBe('attachments/image.png')
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeTrue();
    });

    it('leaves the record pointing to the existing file when a model event cancels the save', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true])
            ->fillForm(['status' => UploadedFile::fake()->image('image.png')]);

        User::updating(static fn (): bool => false);

        $component->call('create');

        $record = User::find($component->get('recordKey'));

        expect($record->status)->toBe('attachments/image.png')
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeTrue();
    });

    it('moves multiple files with the same name to the record directory without replacing either', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true, 'layout' => 'multiple'])
            ->fillForm(['json' => [
                UploadedFile::fake()->createWithContent('image.png', 'first'),
                UploadedFile::fake()->createWithContent('image.png', 'second'),
            ]])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = User::find($component->get('recordKey'));

        expect($record->json)->toBe(["attachments/{$record->getKey()}/image.png", "attachments/{$record->getKey()}/image-1.png"])
            ->and(array_map(static fn (string $path): string => Storage::disk('local')->get($path), $record->json))->toBe(['first', 'second']);
    });

    it('does not replace a file with the same name that is already stored in the directory resolved without a record', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/image.png', 'original');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true])
            ->fillForm(['status' => UploadedFile::fake()->createWithContent('image.png', 'new')])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = User::find($component->get('recordKey'));

        expect(Storage::disk('local')->get('attachments/image.png'))->toBe('original')
            ->and(Storage::disk('local')->get($record->status))->toBe('new');
    });

    it('leaves files where they are stored when the record does not reference them', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true, 'shouldChangeStoredPath' => true])
            ->fillForm(['status' => UploadedFile::fake()->image('image.png')])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(User::find($component->get('recordKey'))->status)->toBe('local:attachments/image.png')
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeTrue();
    });

    it('keeps the paths of files in a repeater that stores its items as JSON', function (): void {
        Storage::fake('local');

        // The upload is named like a column of the record, but its state is stored inside the `json` column.
        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true, 'layout' => 'json-repeater'])
            ->fillForm(['json' => [['status' => [UploadedFile::fake()->image('image.png')]]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = User::find($component->get('recordKey'));

        expect(Arr::first($record->json)['status'])->toBe('attachments/image.png')
            ->and($record->status)->toBe('active')
            ->and(Storage::disk('local')->exists('attachments/image.png'))->toBeTrue();
    });

    it('moves files to the directory of records created by a layout component using `relationship()`', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentCreatingRecordWithFileUpload::class, ['shouldMoveFilesToRecordDirectory' => true, 'layout' => 'singular-relationship'])
            ->fillForm(['profile' => ['bio' => [UploadedFile::fake()->image('image.png')]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $profile = User::find($component->get('recordKey'))->profile;

        expect($profile->bio)->toBe("attachments/{$profile->getKey()}/image.png")
            ->and(Storage::disk('local')->exists($profile->bio))->toBeTrue();
    });
});

describe('preventing file overwriting', function (): void {
    it('overwrites an existing file with the same preserved name by default', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/image.png', 'original');

        $component = livewire(TestComponentWithPreservedFilenamesUpload::class)
            ->fillForm(['attachments' => [UploadedFile::fake()->image('image.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(array_values($component->get('savedState')['attachments']))->toBe(['attachments/image.png'])
            ->and(Storage::disk('local')->get('attachments/image.png'))->not->toBe('original');
    });

    it('stores the file under a numbered name when using `preventFileOverwriting()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('attachments/image.png', 'original');
        Storage::disk('local')->put('attachments/image-1.png', 'original');

        $component = livewire(TestComponentWithPreservedFilenamesUpload::class, ['shouldPreventFileOverwriting' => true])
            ->fillForm(['attachments' => [UploadedFile::fake()->image('image.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(array_values($component->get('savedState')['attachments']))->toBe(['attachments/image-2.png'])
            ->and(Storage::disk('local')->get('attachments/image.png'))->toBe('original')
            ->and(Storage::disk('local')->get('attachments/image-1.png'))->toBe('original')
            ->and(Storage::disk('local')->exists('attachments/image-2.png'))->toBeTrue();
    });

    it('stores files with the same name in the same request under different names when using `preventFileOverwriting()`', function (): void {
        Storage::fake('local');

        $component = livewire(TestComponentWithPreservedFilenamesUpload::class, ['shouldPreventFileOverwriting' => true])
            ->fillForm(['attachments' => [
                UploadedFile::fake()->image('image.png'),
                UploadedFile::fake()->image('image.png'),
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(array_values($component->get('savedState')['attachments']))->toBe(['attachments/image.png', 'attachments/image-1.png']);
    });

    it('numbers the path returned by `getAvailableFilePath()` when a file exists there', function (string $path, string $expectedPath): void {
        Storage::fake('local');
        Storage::disk('local')->put($path, 'original');

        expect(FileUpload::make('attachment')->disk('local')->getAvailableFilePath($path))->toBe($expectedPath);
    })->with([
        'without directory' => ['report.pdf', 'report-1.pdf'],
        'without extension' => ['attachments/README', 'attachments/README-1'],
        'with multiple dots' => ['attachments/report.final.pdf', 'attachments/report.final-1.pdf'],
    ]);
});

describe('preventing existing file path tampering', function (): void {
    it('allows a tampered string value to overwrite the record when `preventFilePathTampering()` is not used', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecord::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->call('save');

        expect($user->refresh()->status)->toBe('uploads/tampered.jpg');
    });

    it('does not normalize or restrict existing path values to `directory()`', function (): void {
        $path = 'shared\\drafts/../existing.txt';
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                FileUpload::make('document')
                    ->directory('photos/2')
                    ->fetchFileInformation(false),
            ])
            ->fill(['document' => $path]);

        expect($schema->getState()['document'])->toBe($path);
    });

    it('fails validation for a tampered string value when using `preventFilePathTampering()`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->call('save')
            ->assertHasFormErrors(['status']);

        expect($user->refresh()->status)->toBe('uploads/original.jpg');
    });

    it('leaves an unchanged string value alone when using `preventFilePathTampering()`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['uploads/original.jpg'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->refresh()->status)->toBe('uploads/original.jpg');
    });

    it('validates nested original paths rather than dirty current values with `preventFilePathTampering()`', function (bool $usesLayout, string $file, bool $shouldPass): void {
        $user = User::factory()->create(['json' => ['avatar' => 'uploads/original.jpg']]);
        $user->json = ['avatar' => 'uploads/evil.jpg'];

        $field = FileUpload::make($usesLayout ? 'avatar' : 'json.avatar')
            ->fetchFileInformation(false)
            ->preventFilePathTampering();

        $schema = Schema::make(Livewire::make()->data(['json' => ['avatar' => [$file]]]))
            ->model($user)
            ->statePath('data')
            ->components([
                $usesLayout ? Group::make([$field])->statePath('json') : $field,
            ]);

        if ($shouldPass) {
            expect(data_get($schema->validate(), 'data.json.avatar'))->toBe([$file]);

            return;
        }

        expect(fn (): array => $schema->validate())
            ->toThrow(function (ValidationException $exception): void {
                expect($exception->errors())->toHaveKey('data.json.avatar');
            });
    })->with(['dotted name' => [false], 'layout' => [true]])
        ->with(['original' => ['uploads/original.jpg', true], 'foreign' => ['uploads/evil.jpg', false]]);

    it('requires callback approval for nested paths without original data using `preventFilePathTampering()`', function (bool $usesAccessor, ?bool $isAllowed): void {
        $user = $usesAccessor ? new UserWithJsonAccessor : new User;
        $user->setRawAttributes(['id' => 1], sync: true);
        $user->exists = true;
        $user->json = ['avatar' => 'uploads/evil.jpg'];

        $schema = Schema::make(Livewire::make()->data(['json' => ['avatar' => ['uploads/evil.jpg']]]))
            ->model($user)
            ->statePath('data')
            ->components([
                FileUpload::make('json.avatar')
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering(
                        allowFilePathUsing: $isAllowed === null ? null : static fn (string $file): bool => $isAllowed && ($file === 'uploads/evil.jpg'),
                    ),
            ]);

        if ($isAllowed) {
            expect(data_get($schema->validate(), 'data.json.avatar'))->toBe(['uploads/evil.jpg']);

            return;
        }

        expect(fn (): array => $schema->validate())
            ->toThrow(function (ValidationException $exception): void {
                expect($exception->errors())->toHaveKey('data.json.avatar');
            });
    })->with(['array cast' => [false], 'accessor' => [true]])
        ->with(['no callback' => [null], 'denied' => [false], 'approved' => [true]]);

    it('authorizes nested paths against the relationship item record with `preventFilePathTampering()`', function (string $file, bool $shouldPass): void {
        $user = User::factory()->create(['json' => ['avatar' => 'uploads/parent.jpg']]);
        $post = Post::factory()->create(['author_id' => $user->getKey(), 'json' => ['avatar' => 'uploads/child.jpg']]);
        Post::factory()->create(['author_id' => $user->getKey(), 'json' => ['avatar' => 'uploads/sibling.jpg']]);

        $itemKey = 'record-' . $post->getKey();
        $statePath = "data.posts.{$itemKey}.json.avatar";

        $schema = Schema::make(Livewire::make()->data(['posts' => [$itemKey => ['json' => ['avatar' => [$file]]]]]))
            ->model($user)
            ->statePath('data')
            ->components([
                Repeater::make('posts')
                    ->relationship()
                    ->schema([
                        Group::make([
                            FileUpload::make('avatar')
                                ->fetchFileInformation(false)
                                ->preventFilePathTampering(),
                        ])->statePath('json'),
                    ]),
            ]);

        if ($shouldPass) {
            expect(data_get($schema->validate(), $statePath))->toBe([$file]);

            return;
        }

        expect(fn (): array => $schema->validate())
            ->toThrow(function (ValidationException $exception) use ($statePath): void {
                expect($exception->errors())->toHaveKey($statePath);
            });
    })->with([
        'own record' => ['uploads/child.jpg', true],
        'parent record' => ['uploads/parent.jpg', false],
        'sibling record' => ['uploads/sibling.jpg', false],
    ]);

    it('fails validation when a tampered path is mixed with originals in a multi-file value using `preventFilePathTampering()`', function (): void {
        $user = User::factory()->create(['json' => ['uploads/a.jpg', 'uploads/b.jpg']]);

        livewire(TestComponentWithMultipleFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.json', ['uploads/a.jpg', 'uploads/b.jpg', 'uploads/evil.jpg'])
            ->call('save')
            ->assertHasFormErrors(['json']);

        expect($user->refresh()->json)->toBe(['uploads/a.jpg', 'uploads/b.jpg']);
    });

    it('allows the file to be cleared when using `preventFilePathTampering()`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', null)
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->refresh()->status)->toBeNull();
    });

    it('fails validation for all string values when no record is bound and `preventFilePathTampering()` is used', function (): void {
        livewire(TestComponentWithFileUploadPreventingTamperingWithoutRecord::class)
            ->set('data.status', ['uploads/anything.jpg'])
            ->call('save')
            ->assertHasFormErrors(['status']);
    });

    it('keeps a submitted path when the `allowFilePathUsing` callback returns `true`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordAllowingTemplateFilePaths::class, ['record' => $user])
            ->set('data.status', ['templates/brochure.pdf'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->refresh()->status)->toBe('templates/brochure.pdf');
    });

    it('fails validation when the `allowFilePathUsing` callback returns `false`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordAllowingTemplateFilePaths::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->call('save')
            ->assertHasFormErrors(['status']);

        expect($user->refresh()->status)->toBe('uploads/original.jpg');
    });

    it('uses a custom validation message when `tampered` is defined in `validationMessages()`', function (): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordPreventingTamperingAndCustomMessage::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->call('save')
            ->assertHasFormErrors(['status' => 'The selected attachment is not permitted.']);
    });

    it('returns `null` for tampered paths from `getUploadedFiles()` when using `preventFilePathTampering()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/tampered.jpg', 'evil');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $component = livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->instance();

        $field = $component->form->getComponents()[0];
        $uploadedFiles = $field->getUploadedFiles();

        expect($uploadedFiles)->toBe([0 => null]);
    });

    it('does not gate `getUploadedFiles()` when `preventFilePathTampering()` is not used', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/tampered.jpg', 'evil');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $component = livewire(TestComponentWithFileUploadRecord::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->instance();

        $field = $component->form->getComponents()[0];
        $uploadedFiles = $field->getUploadedFiles();

        expect($uploadedFiles[0])->not->toBeNull();
    });

    it('does not delete a tampered string path via `deleteUploadedFile()` when using `preventFilePathTampering()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/tampered.jpg', 'evil');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $deletedFiles = [];

        $component = livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->instance();

        $field = $component->form->getComponents()[0];
        $field->deleteUploadedFileUsing(function (string $file) use (&$deletedFiles): void {
            $deletedFiles[] = $file;
        });

        $fileKey = array_key_first($field->getRawState());
        $field->deleteUploadedFile((string) $fileKey);

        expect($deletedFiles)->toBe([]);
        expect($field->getRawState())->toHaveKey($fileKey);
    });

    it('still deletes an authorized original path via `deleteUploadedFile()` when using `preventFilePathTampering()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/original.jpg', 'contents');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $deletedFiles = [];

        $component = livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['uploads/original.jpg'])
            ->instance();

        $field = $component->form->getComponents()[0];
        $field->deleteUploadedFileUsing(function (string $file) use (&$deletedFiles): void {
            $deletedFiles[] = $file;
        });

        $fileKey = array_key_first($field->getRawState());
        $field->deleteUploadedFile((string) $fileKey);

        expect($deletedFiles)->toBe(['uploads/original.jpg']);
    });

    it('deletes any string path via `deleteUploadedFile()` when `preventFilePathTampering()` is not used', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/tampered.jpg', 'evil');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $deletedFiles = [];

        $component = livewire(TestComponentWithFileUploadRecord::class, ['record' => $user])
            ->set('data.status', ['uploads/tampered.jpg'])
            ->instance();

        $field = $component->form->getComponents()[0];
        $field->deleteUploadedFileUsing(function (string $file) use (&$deletedFiles): void {
            $deletedFiles[] = $file;
        });

        $fileKey = array_key_first($field->getRawState());
        $field->deleteUploadedFile((string) $fileKey);

        expect($deletedFiles)->toBe(['uploads/tampered.jpg']);
    });

    it('fails validation for a non-string path when using `preventFilePathTampering()`', function (mixed $file): void {
        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['k' => $file])
            ->call('save')
            ->assertHasFormErrors(['status']);

        expect($user->refresh()->status)->toBe('uploads/original.jpg');
    })->with([
        'integer' => [7],
        'float' => [1.5],
        'boolean' => [true],
    ]);

    it('returns `null` for a non-string path from `getUploadedFiles()` when using `preventFilePathTampering()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('7', 'other');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $component = livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['k' => 7])
            ->instance();

        expect($component->form->getComponents()[0]->getUploadedFiles())->toBe(['k' => null]);
    });

    it('does not delete a non-string path via `deleteUploadedFile()` when using `preventFilePathTampering()`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('7', 'other');

        $user = User::factory()->create(['status' => 'uploads/original.jpg']);

        $deletedFiles = [];

        $component = livewire(TestComponentWithFileUploadRecordPreventingTampering::class, ['record' => $user])
            ->set('data.status', ['k' => 7])
            ->instance();

        $field = $component->form->getComponents()[0];
        $field->deleteUploadedFileUsing(function (string $file) use (&$deletedFiles): void {
            $deletedFiles[] = $file;
        });

        $field->deleteUploadedFile('k');

        expect($deletedFiles)->toBe([])
            ->and($field->getRawState())->toHaveKey('k');
    });
});

describe('`getUploadedFiles()` accumulation', function (): void {
    it('preserves every key without changing files or state when `getUploadedFileUsing()` is `null`', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/report.txt', 'report');
        Storage::disk('local')->put('uploads/notes.txt', 'meeting notes');
        Storage::fake('tmp-for-tests');
        Storage::disk('tmp-for-tests')->put('livewire-tmp/pending.txt', 'pending');

        $temporaryFile = TemporaryUploadedFile::createFromLivewire('pending.txt');
        $field = FileUpload::make('attachments')
            ->container(Schema::make(Livewire::make())->statePath('data'))
            ->disk('local')
            ->multiple()
            ->getUploadedFileUsing(null);

        $state = [
            'pending-key' => $temporaryFile,
            'report-key' => 'uploads/report.txt',
            'notes-key' => 'uploads/notes.txt',
        ];
        $field->rawState($state);

        expect($field->getUploadedFiles())->toBe([
            'pending-key' => null,
            'report-key' => null,
            'notes-key' => null,
        ])
            ->and($field->getRawState())->toBe($state)
            ->and($temporaryFile->exists())->toBeTrue()
            ->and(Storage::disk('local')->get('uploads/report.txt'))->toBe('report')
            ->and(Storage::disk('local')->get('uploads/notes.txt'))->toBe('meeting notes');
    });

    it('continues past unauthorized paths and `null` metadata without exposing paths to read callbacks', function (): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/hidden.txt', 'private');
        Storage::disk('local')->put('uploads/report.txt', 'report');

        $readFiles = [];
        $metadata = ['name' => 'Report', 'size' => 6, 'type' => 'text/plain', 'url' => 'https://example.com/report'];
        $field = FileUpload::make('attachments')
            ->container(Schema::make(Livewire::make())->statePath('data'))
            ->disk('local')
            ->multiple()
            ->preventFilePathTampering(allowFilePathUsing: static fn (string $file): bool => in_array($file, ['uploads/missing.txt', 'uploads/report.txt'], strict: true))
            ->getUploadedFileUsing(static function (string $file, array $storedFileNames) use (&$readFiles, $metadata): ?array {
                $readFiles[] = [$file, $storedFileNames];

                return ($file === 'uploads/report.txt') ? $metadata : null;
            });

        $field->rawState([
            'hidden-key' => 'uploads/hidden.txt',
            'missing-key' => 'uploads/missing.txt',
            'report-key' => 'uploads/report.txt',
        ]);

        expect($field->getUploadedFiles())->toBe([
            'hidden-key' => null,
            'missing-key' => null,
            'report-key' => $metadata,
        ])
            ->and($readFiles)->toBe([
                ['uploads/missing.txt', []],
                ['uploads/report.txt', []],
            ]);
    });
});

describe('openable and downloadable URLs', function (): void {
    $makeField = function (Closure $configure): FileUpload {
        $field = FileUpload::make('document')
            ->container(Schema::make(Livewire::make())->statePath('data'))
            ->multiple()
            ->getUploadedFileUsing(static fn (BaseFileUpload $component, string $file): array => [
                'name' => $file,
                'size' => 0,
                'type' => null,
                'url' => "https://cdn.example.com/{$file}",
            ]);

        $configure($field);

        $field->rawState(['key1' => 'doc.pdf']);

        return $field;
    };

    it('populates `openableUrl` when `openable()` and `getOpenableFileUrlUsing()` are set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->openable()
            ->getOpenableFileUrlUsing(static fn (string $file): string => "https://signed.example.com/open/{$file}"));

        expect($field->getUploadedFiles())
            ->toBe([
                'key1' => [
                    'name' => 'doc.pdf',
                    'size' => 0,
                    'type' => null,
                    'url' => 'https://cdn.example.com/doc.pdf',
                    'openableUrl' => 'https://signed.example.com/open/doc.pdf',
                ],
            ]);
    });

    it('populates `downloadableUrl` when `downloadable()` and `getDownloadableFileUrlUsing()` are set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->downloadable()
            ->getDownloadableFileUrlUsing(static fn (string $file): string => "https://signed.example.com/download/{$file}"));

        expect($field->getUploadedFiles())
            ->toBe([
                'key1' => [
                    'name' => 'doc.pdf',
                    'size' => 0,
                    'type' => null,
                    'url' => 'https://cdn.example.com/doc.pdf',
                    'downloadableUrl' => 'https://signed.example.com/download/doc.pdf',
                ],
            ]);
    });

    it('does not populate `openableUrl` when `openable()` is disabled', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->getOpenableFileUrlUsing(static fn (string $file): string => "https://signed.example.com/open/{$file}"));

        expect($field->getUploadedFiles()['key1'])
            ->not->toHaveKey('openableUrl');
    });

    it('does not populate `downloadableUrl` when `downloadable()` is disabled', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->getDownloadableFileUrlUsing(static fn (string $file): string => "https://signed.example.com/download/{$file}"));

        expect($field->getUploadedFiles()['key1'])
            ->not->toHaveKey('downloadableUrl');
    });

    it('does not populate URL keys when the callbacks are not set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field->openable()->downloadable());

        expect($field->getUploadedFiles()['key1'])
            ->not->toHaveKey('openableUrl')
            ->not->toHaveKey('downloadableUrl');
    });

    it('preserves `null` entries when `getUploadedFileUsing()` returns `null` even with openable URL callback set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->openable()
            ->getUploadedFileUsing(static fn (): ?array => null)
            ->getOpenableFileUrlUsing(static fn (string $file): string => "https://signed.example.com/open/{$file}"));

        expect($field->getUploadedFiles())
            ->toBe(['key1' => null]);
    });

    it('omits `openableUrl` when `getOpenableFileUrlUsing()` returns `null`', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->openable()
            ->getOpenableFileUrlUsing(static fn (): ?string => null));

        expect($field->getUploadedFiles()['key1'])
            ->not->toHaveKey('openableUrl');
    });

    it('omits `downloadableUrl` when `getDownloadableFileUrlUsing()` returns `null`', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->downloadable()
            ->getDownloadableFileUrlUsing(static fn (): ?string => null));

        expect($field->getUploadedFiles()['key1'])
            ->not->toHaveKey('downloadableUrl');
    });
});

class TestComponentWithFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('single-file'),
                FileUpload::make('multiple-files')->multiple(),
            ])
            ->statePath('data');
    }
}

class TestComponentWithMaxSizeFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('document')
                    ->maxSize(100),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

function uploadFileThroughLivewireAndSave(TestCase $testCase, string $fileName, string $contents, string $temporaryDisk): Testable
{
    $statePath = 'data.photo.' . Str::uuid();
    $fileInfo = [['name' => $fileName, 'size' => strlen($contents), 'type' => 'image/gif']];
    $component = livewire(TestComponentWithPreservedFileUpload::class);

    if ($temporaryDisk === 's3') {
        $s3Configuration = [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'us-east-1',
            'bucket' => 'test-bucket',
        ];
        config()->set('livewire.temporary_file_upload.disk', 's3');
        config()->set('filesystems.disks.s3', $s3Configuration);

        $temporaryStorage = Storage::disk('tmp-for-tests');
        $originalUrlGenerator = GenerateSignedUploadUrlFacade::getFacadeRoot();

        try {
            Storage::set('tmp-for-tests', Storage::build($s3Configuration));
            // Livewire stubs S3 signing in tests, so restore the real signer.
            GenerateSignedUploadUrlFacade::swap(app()->build(GenerateSignedUploadUrl::class));

            $component->call('_startUpload', $statePath, $fileInfo, false);

            $payload = collect($component->effects['dispatches'])
                ->firstWhere('name', 'upload:generatedSignedUrlForS3')['params']['payload'];
        } finally {
            Storage::set('tmp-for-tests', $temporaryStorage);
            GenerateSignedUploadUrlFacade::swap($originalUrlGenerator);
        }

        // Replace only the S3 PUT transport, keeping the server-generated signed reference.
        $temporaryFileName = TemporaryUploadedFile::extractPathFromSignedPath($payload['path']);
        $temporaryStorage->put(FileUploadConfiguration::path($temporaryFileName), $contents);
        $temporaryPaths = [$payload['path']];
    } else {
        $component->call('_startUpload', $statePath, $fileInfo, false);

        $uploadUrl = collect($component->effects['dispatches'])
            ->firstWhere('name', 'upload:generatedSignedUrl')['params']['url'];

        $temporaryPaths = $testCase
            ->post($uploadUrl, ['files' => [UploadedFile::fake()->createWithContent($fileName, $contents)->mimeType('image/gif')]])
            ->assertOk()
            ->json('paths');
    }

    return $component
        ->call('_finishUpload', $statePath, $temporaryPaths, false)
        ->call('save')
        ->assertHasNoErrors();
}

class TestComponentWithPreservedFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('photo')
                    ->disk('public')
                    ->directory('photos/2')
                    ->image()
                    ->preserveFilenames(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithMinSizeFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('document')
                    ->minSize(100),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithConditionalMinSizeFileUpload extends Livewire
{
    public bool $hasMinSize = false;

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('document')
                    ->minSize(fn (): ?int => $this->hasMinSize ? 100 : null),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithNestedMaxSizeFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('files.test')
                    ->maxSize(100),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithNestedMinSizeFileUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('files.test')
                    ->minSize(100),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

describe('configuration', function (): void {
    describe('presentation and image editing', function (): void {
        it('can set `avatar()` mode', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->isAvatar())->toBeFalse();

            $upload->avatar();

            expect($upload->isAvatar())->toBeTrue();
        });

        it('can set `panelLayout()`', function (): void {
            $upload = FileUpload::make('file');

            expect($upload->getPanelLayout())->toBe('compact');

            $upload->panelLayout('grid');

            expect($upload->getPanelLayout())->toBe('grid');
        });

        it('can set `panelAspectRatio()`', function (): void {
            $upload = FileUpload::make('file');

            expect($upload->getPanelAspectRatio())->toBeNull();

            $upload->panelAspectRatio('16:9');

            expect($upload->getPanelAspectRatio())->toBe('16:9');
        });

        it('can set `imageEditor()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->hasImageEditor())->toBeFalse();

            $upload->imageEditor();

            expect($upload->hasImageEditor())->toBeTrue();
        });

        it('can set `circleCropper()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->hasCircleCropper())->toBeFalse();

            $upload->circleCropper();

            expect($upload->hasCircleCropper())->toBeTrue();
        });

        it('can set `appendFiles()`', function (): void {
            $upload = FileUpload::make('files');

            expect($upload->shouldAppendFiles())->toBeFalse();

            $upload->appendFiles();

            expect($upload->shouldAppendFiles())->toBeTrue();
        });

        it('can set `orientImagesFromExif()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->shouldOrientImagesFromExif())->toBeTrue();

            $upload->orientImagesFromExif(false);

            expect($upload->shouldOrientImagesFromExif())->toBeFalse();
        });

        it('can set `imagePreviewHeight()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImagePreviewHeight())->toBeNull();

            $upload->imagePreviewHeight('200');

            expect($upload->getImagePreviewHeight())->toBe('200');
        });

        it('can set `imageEditorMode()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageEditorMode())->toBe(1);

            $upload->imageEditorMode(2);

            expect($upload->getImageEditorMode())->toBe(2);
        });

        it('can set `imageEditorEmptyFillColor()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageEditorEmptyFillColor())->toBeNull();

            $upload->imageEditorEmptyFillColor('#ffffff');

            expect($upload->getImageEditorEmptyFillColor())->toBe('#ffffff');
        });

        it('can set `imageCropAspectRatio()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageCropAspectRatio())->toBeNull();

            $upload->imageCropAspectRatio('16:9');

            expect($upload->getImageCropAspectRatio())->toBe('16:9');
        });

        it('can set `automaticallyCropImagesToAspectRatio()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->shouldAutomaticallyCropImagesToAspectRatio())->toBeFalse();

            $upload->automaticallyCropImagesToAspectRatio();

            expect($upload->shouldAutomaticallyCropImagesToAspectRatio())->toBeTrue();
        });

        it('can set `automaticallyResizeImagesMode()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getAutomaticallyResizeImagesMode())->toBeNull();

            $upload->automaticallyResizeImagesMode('cover');

            expect($upload->getAutomaticallyResizeImagesMode())->toBe('cover');
        });

        it('can set `automaticallyResizeImagesToHeight()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getAutomaticallyResizeImagesHeight())->toBeNull();

            $upload->automaticallyResizeImagesToHeight('600');

            expect($upload->getAutomaticallyResizeImagesHeight())->toBe('600');
        });

        it('can set `automaticallyResizeImagesToWidth()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getAutomaticallyResizeImagesWidth())->toBeNull();

            $upload->automaticallyResizeImagesToWidth('800');

            expect($upload->getAutomaticallyResizeImagesWidth())->toBe('800');
        });

        it('defaults `shouldAutomaticallyUpscaleImagesWhenResizing()` to `true`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->shouldAutomaticallyUpscaleImagesWhenResizing())->toBeTrue();

            $upload->automaticallyUpscaleImagesWhenResizing(false);

            expect($upload->shouldAutomaticallyUpscaleImagesWhenResizing())->toBeFalse();
        });

        it('can disable `editableSvgs()`', function (): void {
            $upload = FileUpload::make('icon');

            expect($upload->canEditSvgs())->toBeTrue();

            $upload->editableSvgs(false);

            expect($upload->canEditSvgs())->toBeFalse();
        });

        it('can set `confirmSvgEditing()`', function (): void {
            $upload = FileUpload::make('icon');

            expect($upload->shouldConfirmSvgEditing())->toBeFalse()
                ->and($upload->isSvgEditingConfirmed())->toBeFalse();

            $upload->confirmSvgEditing();

            expect($upload->shouldConfirmSvgEditing())->toBeTrue()
                ->and($upload->isSvgEditingConfirmed())->toBeTrue();

            $upload->confirmSvgEditing(false);

            expect($upload->shouldConfirmSvgEditing())->toBeFalse()
                ->and($upload->isSvgEditingConfirmed())->toBeFalse();
        });

        it('can set `imageEditorViewportWidth()` and `imageEditorViewportHeight()`', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageEditorViewportWidth())->toBeNull();
            expect($upload->getImageEditorViewportHeight())->toBeNull();

            $upload->imageEditorViewportWidth(1920)->imageEditorViewportHeight(1080);

            expect($upload->getImageEditorViewportWidth())->toBe(1920);
            expect($upload->getImageEditorViewportHeight())->toBe(1080);
        });

        it('can set `mimeTypeMap()`', function (): void {
            $upload = FileUpload::make('file');

            expect($upload->getMimeTypeMap())->toBe([]);

            $upload->mimeTypeMap(['jpg' => 'image/jpeg', 'png' => 'image/png']);

            expect($upload->getMimeTypeMap())->toBe(['jpg' => 'image/jpeg', 'png' => 'image/png']);
        });

        it('can set position properties', function (): void {
            $upload = FileUpload::make('file');

            expect($upload->getLoadingIndicatorPosition())->toBe('right');
            expect($upload->getRemoveUploadedFileButtonPosition())->toBe('left');
            expect($upload->getUploadButtonPosition())->toBe('right');
            expect($upload->getUploadProgressIndicatorPosition())->toBe('right');

            $upload
                ->loadingIndicatorPosition('left')
                ->removeUploadedFileButtonPosition('right')
                ->uploadButtonPosition('left')
                ->uploadProgressIndicatorPosition('left');

            expect($upload->getLoadingIndicatorPosition())->toBe('left');
            expect($upload->getRemoveUploadedFileButtonPosition())->toBe('right');
            expect($upload->getUploadButtonPosition())->toBe('left');
            expect($upload->getUploadProgressIndicatorPosition())->toBe('left');
        });

        it('can set `imageEditor()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditor(static fn (): bool => true);

            expect($upload->hasImageEditor())->toBeTrue();
        });

        it('can set `circleCropper()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->circleCropper(static fn (): bool => true);

            expect($upload->hasCircleCropper())->toBeTrue();
        });

    });

    describe('boolean properties', function (): void {
        it('defaults `isDeletable()` to `true`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isDeletable())->toBeTrue();
        });

        it('can set `deletable()` to `false`', function (): void {
            $upload = FileUpload::make('file')->deletable(false);
            expect($upload->isDeletable())->toBeFalse();
        });

        it('can set `deletable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->deletable(static fn (): bool => false);
            expect($upload->isDeletable())->toBeFalse();
        });

        it('defaults `isDownloadable()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isDownloadable())->toBeFalse();
        });

        it('can set `downloadable()`', function (): void {
            $upload = FileUpload::make('file')->downloadable();
            expect($upload->isDownloadable())->toBeTrue();
        });

        it('can set `downloadable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->downloadable(static fn (): bool => true);
            expect($upload->isDownloadable())->toBeTrue();
        });

        it('defaults `isOpenable()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isOpenable())->toBeFalse();
        });

        it('can set `openable()`', function (): void {
            $upload = FileUpload::make('file')->openable();
            expect($upload->isOpenable())->toBeTrue();
        });

        it('can set `openable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->openable(static fn (): bool => true);
            expect($upload->isOpenable())->toBeTrue();
        });

        it('defaults `isPasteable()` to `true`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isPasteable())->toBeTrue();
        });

        it('can set `pasteable()` to `false`', function (): void {
            $upload = FileUpload::make('file')->pasteable(false);
            expect($upload->isPasteable())->toBeFalse();
        });

        it('can set `pasteable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->pasteable(static fn (): bool => false);
            expect($upload->isPasteable())->toBeFalse();
        });

        it('defaults `isPreviewable()` to `true`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isPreviewable())->toBeTrue();
        });

        it('can set `previewable()` to `false`', function (): void {
            $upload = FileUpload::make('file')->previewable(false);
            expect($upload->isPreviewable())->toBeFalse();
        });

        it('can set `previewable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->previewable(static fn (): bool => false);
            expect($upload->isPreviewable())->toBeFalse();
        });

        it('defaults `isReorderable()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isReorderable())->toBeFalse();
        });

        it('can set `reorderable()`', function (): void {
            $upload = FileUpload::make('file')->reorderable();
            expect($upload->isReorderable())->toBeTrue();
        });

        it('can set `reorderable()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->reorderable(static fn (): bool => true);
            expect($upload->isReorderable())->toBeTrue();
        });

        it('defaults `isMultiple()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->isMultiple())->toBeFalse();
        });

        it('can set `multiple()`', function (): void {
            $upload = FileUpload::make('file')->multiple();
            expect($upload->isMultiple())->toBeTrue();
        });

        it('can set `multiple()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->multiple(static fn (): bool => true);
            expect($upload->isMultiple())->toBeTrue();
        });

        it('defaults `shouldPreserveFilenames()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->shouldPreserveFilenames())->toBeFalse();
        });

        it('can set `preserveFilenames()`', function (): void {
            $upload = FileUpload::make('file')->preserveFilenames();
            expect($upload->shouldPreserveFilenames())->toBeTrue();
        });

        it('can set `preserveFilenames()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->preserveFilenames(static fn (): bool => true);
            expect($upload->shouldPreserveFilenames())->toBeTrue();
        });

        it('defaults `shouldMoveFiles()` to `false`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->shouldMoveFiles())->toBeFalse();
        });

        it('can set `moveFiles()`', function (): void {
            $upload = FileUpload::make('file')->moveFiles();
            expect($upload->shouldMoveFiles())->toBeTrue();
        });

        it('can set `moveFiles()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->moveFiles(static fn (): bool => true);
            expect($upload->shouldMoveFiles())->toBeTrue();
        });

        it('defaults `shouldStoreFiles()` to `true`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->shouldStoreFiles())->toBeTrue();
        });

        it('can set `storeFiles()` to `false`', function (): void {
            $upload = FileUpload::make('file')->storeFiles(false);
            expect($upload->shouldStoreFiles())->toBeFalse();
        });

        it('can set `storeFiles()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->storeFiles(static fn (): bool => false);
            expect($upload->shouldStoreFiles())->toBeFalse();
        });

        it('defaults `shouldFetchFileInformation()` to `true`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->shouldFetchFileInformation())->toBeTrue();
        });

        it('can set `fetchFileInformation()` to `false`', function (): void {
            $upload = FileUpload::make('file')->fetchFileInformation(false);
            expect($upload->shouldFetchFileInformation())->toBeFalse();
        });

        it('can set `fetchFileInformation()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->fetchFileInformation(static fn (): bool => false);
            expect($upload->shouldFetchFileInformation())->toBeFalse();
        });
    });

    describe('file constraints', function (): void {
        it('returns `null` for `getAcceptedFileTypes()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getAcceptedFileTypes())->toBeNull();
        });

        it('can set `acceptedFileTypes()`', function (): void {
            $upload = FileUpload::make('file')
                ->acceptedFileTypes(['image/jpeg', 'image/png']);

            expect($upload->getAcceptedFileTypes())->toBe(['image/jpeg', 'image/png']);
        });

        it('can set `acceptedFileTypes()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->acceptedFileTypes(static fn (): array => ['application/pdf']);

            expect($upload->getAcceptedFileTypes())->toBe(['application/pdf']);
        });

        it('returns `null` for `getDirectory()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getDirectory())->toBeNull();
        });

        it('can set `directory()`', function (): void {
            $upload = FileUpload::make('file')->directory('uploads/photos');
            expect($upload->getDirectory())->toBe('uploads/photos');
        });

        it('can set `directory()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->directory(static fn (): string => 'dynamic/path');

            expect($upload->getDirectory())->toBe('dynamic/path');
        });

        it('returns `null` for `getMaxFiles()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getMaxFiles())->toBeNull();
        });

        it('can set `maxFiles()`', function (): void {
            $upload = FileUpload::make('file')->maxFiles(5);
            expect($upload->getMaxFiles())->toBe(5);
        });

        it('can set `maxFiles()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->maxFiles(static fn (): int => 10);

            expect($upload->getMaxFiles())->toBe(10);
        });

        it('returns `null` for `getMinFiles()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getMinFiles())->toBeNull();
        });

        it('can set `minFiles()`', function (): void {
            $upload = FileUpload::make('file')->minFiles(2);
            expect($upload->getMinFiles())->toBe(2);
        });

        it('can set `minFiles()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->minFiles(static fn (): int => 3);

            expect($upload->getMinFiles())->toBe(3);
        });

        it('returns `null` for `getMaxSize()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getMaxSize())->toBeNull();
        });

        it('can set `maxSize()`', function (): void {
            $upload = FileUpload::make('file')->maxSize(1024);
            expect($upload->getMaxSize())->toBe(1024);
        });

        it('can set `maxSize()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->maxSize(static fn (): int => 2048);

            expect($upload->getMaxSize())->toBe(2048);
        });

        it('returns `null` for `getMinSize()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getMinSize())->toBeNull();
        });

        it('can set `minSize()`', function (): void {
            $upload = FileUpload::make('file')->minSize(100);
            expect($upload->getMinSize())->toBe(100);
        });

        it('can set `minSize()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->minSize(static fn (): int => 50);

            expect($upload->getMinSize())->toBe(50);
        });

        it('returns `null` for `getMaxParallelUploads()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getMaxParallelUploads())->toBeNull();
        });

        it('can set `maxParallelUploads()`', function (): void {
            $upload = FileUpload::make('file')->maxParallelUploads(3);
            expect($upload->getMaxParallelUploads())->toBe(3);
        });

        it('can set `maxParallelUploads()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->maxParallelUploads(static fn (): int => 5);

            expect($upload->getMaxParallelUploads())->toBe(5);
        });
    });

    describe('disk name logic', function (): void {
        it('falls back to `local` when default disk is `public` and custom visibility is `private`', function (): void {
            Config::set('filament.default_filesystem_disk', 'public');

            $upload = FileUpload::make('file')->visibility('private');

            expect($upload->getDiskName())->toBe('local');
        });

        it('uses `public` disk when default is `public` and no custom visibility', function (): void {
            Config::set('filament.default_filesystem_disk', 'public');

            $upload = FileUpload::make('file');

            expect($upload->getDiskName())->toBe('public');
        });

        it('can set `disk()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->disk(static fn (): string => 's3');

            expect($upload->getDiskName())->toBe('s3');
        });
    });

    describe('visibility logic', function (): void {
        it('returns `private` for `getVisibility()` when disk is `local`', function (): void {
            $upload = FileUpload::make('file')->disk('local');
            expect($upload->getVisibility())->toBe('private');
        });

        it('returns `public` for `getVisibility()` when disk is `public`', function (): void {
            $upload = FileUpload::make('file')->disk('public');
            expect($upload->getVisibility())->toBe('public');
        });

        it('returns custom visibility from `getCustomVisibility()` when set', function (): void {
            $upload = FileUpload::make('file')->visibility('public');
            expect($upload->getCustomVisibility())->toBe('public');
        });

        it('returns `null` from `getCustomVisibility()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getCustomVisibility())->toBeNull();
        });

        it('can set `visibility()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->visibility(static fn (): string => 'public');

            expect($upload->getVisibility())->toBe('public');
        });
    });

    describe('aspect ratio', function (): void {
        it('can set `imageAspectRatio()` with a colon-separated string', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio('16:9');
            expect($upload->getImageAspectRatio())->toBe('16:9');
        });

        it('normalizes slash-separated aspect ratio to colon format', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio('16/9');
            expect($upload->getImageAspectRatio())->toBe('16:9');
        });

        it('normalizes numeric aspect ratio to `N:1` format', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio('2');
            expect($upload->getImageAspectRatio())->toBe('2:1');
        });

        it('returns `null` for `getImageAspectRatio()` by default', function (): void {
            $upload = FileUpload::make('photo');
            expect($upload->getImageAspectRatio())->toBeNull();
        });

        it('can set `imageAspectRatio()` with an array', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio(['16:9', '4:3']);
            expect($upload->getImageAspectRatio())->toBe(['16:9', '4:3']);
        });

        it('normalizes aspect ratios in array format', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio(['16/9', '4']);
            expect($upload->getImageAspectRatio())->toBe(['16:9', '4:1']);
        });

        it('can set `imageAspectRatio()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio(static fn (): string => '1:1');

            expect($upload->getImageAspectRatio())->toBe('1:1');
        });

        it('returns `null` from `normalizeAspectRatio()` for non-numeric strings', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio('invalid');
            expect($upload->getImageAspectRatio())->toBeNull();
        });
    });

    describe('image editor mode validation', function (): void {
        it('throws `InvalidArgumentException` for `imageEditorMode()` with mode `0`', function (): void {
            FileUpload::make('photo')->imageEditorMode(0);
        })->throws(InvalidArgumentException::class);

        it('throws `InvalidArgumentException` for `imageEditorMode()` with mode `4`', function (): void {
            FileUpload::make('photo')->imageEditorMode(4);
        })->throws(InvalidArgumentException::class);

        it('accepts valid `imageEditorMode()` values `1`, `2`, `3`', function (int $mode): void {
            $upload = FileUpload::make('photo')->imageEditorMode($mode);
            expect($upload->getImageEditorMode())->toBe($mode);
        })->with([1, 2, 3]);
    });

    describe('item panel aspect ratio', function (): void {
        it('returns `1` for `getItemPanelAspectRatio()` when panel layout is `grid` and no explicit ratio', function (): void {
            $upload = FileUpload::make('file')->panelLayout('grid');
            expect($upload->getItemPanelAspectRatio())->toBe(1);
        });

        it('returns `null` for `getItemPanelAspectRatio()` by default with compact layout', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getItemPanelAspectRatio())->toBeNull();
        });

        it('converts string ratio in `getItemPanelAspectRatio()` to float', function (): void {
            $upload = FileUpload::make('file')->itemPanelAspectRatio('16:9');
            $ratio = $upload->getItemPanelAspectRatio();
            expect($ratio)->toBeFloat();
            expect(round($ratio, 2))->toBe(1.78);
        });

        it('returns numeric ratio as-is from `getItemPanelAspectRatio()`', function (): void {
            $upload = FileUpload::make('file')->itemPanelAspectRatio(1.5);
            expect($upload->getItemPanelAspectRatio())->toBe(1.5);
        });
    });

    describe('`hasImageEditor()` implicit activation', function (): void {
        it('returns `true` for `hasImageEditor()` when `automaticallyOpenImageEditorForAspectRatio()` is enabled', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyOpenImageEditorForAspectRatio();

            expect($upload->hasImageEditor())->toBeTrue();
        });

        it('returns `isImageEditorExplicitlyEnabled()` as `false` even when implicitly active', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyOpenImageEditorForAspectRatio();

            expect($upload->isImageEditorExplicitlyEnabled())->toBeFalse();
        });
    });

    describe('`automaticallyOpenImageEditorForAspectRatio()` validation', function (): void {
        it('throws when used with `multiple()`', function (): void {
            $upload = FileUpload::make('photo')
                ->multiple()
                ->imageAspectRatio('16:9')
                ->automaticallyOpenImageEditorForAspectRatio();

            $upload->shouldAutomaticallyOpenImageEditorForAspectRatio();
        })->throws(InvalidArgumentException::class);

        it('throws when no `imageAspectRatio()` is set', function (): void {
            $upload = FileUpload::make('photo')
                ->automaticallyOpenImageEditorForAspectRatio();

            $upload->shouldAutomaticallyOpenImageEditorForAspectRatio();
        })->throws(InvalidArgumentException::class);

        it('throws when `imageAspectRatio()` has multiple ratios', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio(['16:9', '4:3'])
                ->automaticallyOpenImageEditorForAspectRatio();

            $upload->shouldAutomaticallyOpenImageEditorForAspectRatio();
        })->throws(InvalidArgumentException::class);
    });

    describe('`storeFileNamesIn()`', function (): void {
        it('returns `null` for `getFileNamesStatePath()` by default', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getFileNamesStatePath())->toBeNull()
                ->and($upload->getFileNamesStatePath(isAbsolute: false))->toBeNull();
        });

        it('can set `storeFileNamesIn()` and resolve the state path', function (): void {
            $livewire = Livewire::make();

            Schema::make($livewire)
                ->statePath('data')
                ->components([
                    $upload = FileUpload::make('file')->storeFileNamesIn('original_filename'),
                ])
                ->fill();

            expect($upload->getFileNamesStatePath())->toBe('data.original_filename')
                ->and($upload->getFileNamesStatePath(isAbsolute: false))->toBe('original_filename');
        });

        it('can store, read, and remove file names using a `Closure` path', function (bool $isMultiple, string $prefix, string $expectedPath): void {
            $livewire = Livewire::make()->data(['unrelated' => 'keep']);
            $upload = FileUpload::make('attachment')
                ->container(Schema::make($livewire)->statePath('data.section'))
                ->multiple($isMultiple)
                ->storeFileNamesIn(static fn (BaseFileUpload $component): string => "{$prefix}{$component->getName()}_names");

            expect($upload->getFileNamesStatePath())->toBe($expectedPath)
                ->and($upload->getFileNamesStatePath(isAbsolute: false))->toBe("{$prefix}attachment_names");

            $upload->storeFileName('uploads/notes.txt', 'Meeting notes.txt');
            $upload->storeFileName('uploads/report.txt', 'Annual report.txt');

            $expectedNames = $isMultiple ? [
                'uploads/notes.txt' => 'Meeting notes.txt',
                'uploads/report.txt' => 'Annual report.txt',
            ] : 'Annual report.txt';

            expect(data_get($livewire, $expectedPath))->toBe($expectedNames)
                ->and($upload->getStoredFileNames())->toBe($expectedNames);

            $upload->removeStoredFileName('uploads/report.txt');

            $expectedNames = $isMultiple ? ['uploads/notes.txt' => 'Meeting notes.txt'] : null;

            expect(data_get($livewire, $expectedPath))->toBe($expectedNames)
                ->and($upload->getStoredFileNames())->toBe($expectedNames)
                ->and($livewire->data['unrelated'])->toBe('keep');
        })->with([false, true])->with([
            'sibling' => ['', 'data.section.attachment_names'],
            'parent' => ['../', 'data.attachment_names'],
            'absolute' => ['/data.', 'data.attachment_names'],
        ]);

        it('reevaluates the `Closure` path and skips file name changes when it returns `null`', function (bool $isMultiple): void {
            $livewire = Livewire::make()->data([]);
            $statePath = 'original_names';
            $upload = FileUpload::make('attachment')
                ->container(Schema::make($livewire)->statePath('data'))
                ->multiple($isMultiple)
                ->storeFileNamesIn(static function () use (&$statePath): ?string {
                    return $statePath;
                });

            $upload->storeFileName('uploads/report.txt', 'Original report.txt');

            $statePath = 'revised_names';
            expect($upload->getFileNamesStatePath())->toBe('data.revised_names');
            $upload->storeFileName('uploads/report.txt', 'Revised report.txt');

            $expectedData = [
                'original_names' => $isMultiple ? ['uploads/report.txt' => 'Original report.txt'] : 'Original report.txt',
                'revised_names' => $isMultiple ? ['uploads/report.txt' => 'Revised report.txt'] : 'Revised report.txt',
            ];

            expect($livewire->data)->toBe($expectedData)
                ->and($upload->getStoredFileNames())->toBe($expectedData['revised_names']);

            $statePath = null;
            $upload->storeFileName('uploads/report.txt', 'Ignored report.txt');
            $upload->removeStoredFileName('uploads/report.txt');

            expect($upload->getFileNamesStatePath())->toBeNull()
                ->and($upload->getStoredFileNames())->toBe($isMultiple ? [] : null)
                ->and($livewire->data)->toBe($expectedData);
        })->with([false, true]);

        it('uses the `Closure` path for file metadata, validation, and dehydration', function (): void {
            Storage::fake('local');
            Storage::disk('local')->put('uploads/report.txt', 'report');

            $statePath = 'original_names';
            $schema = Schema::make(Livewire::make())
                ->statePath('data.section')
                ->components([
                    $upload = FileUpload::make('attachments')
                        ->disk('local')
                        ->multiple()
                        ->storeFileNamesIn(static function () use (&$statePath): ?string {
                            return $statePath;
                        }),
                ])
                ->fill([
                    'attachments' => ['uploads/report.txt'],
                    'original_names' => ['uploads/report.txt' => 'Annual report.txt'],
                ]);

            expect(array_column($upload->getUploadedFiles(), 'name'))->toBe(['Annual report.txt'])
                ->and($schema->getValidationRules()['data.section.original_names'])->toBe(['nullable'])
                ->and($schema->getState())->toBe([
                    'attachments' => ['uploads/report.txt'],
                    'original_names' => ['uploads/report.txt' => 'Annual report.txt'],
                ]);

            $statePath = null;

            expect(array_column($upload->getUploadedFiles(), 'name'))->toBe(['report.txt'])
                ->and($schema->getValidationRules())->not->toHaveKey('data.section.original_names')
                ->and($schema->getState())->toBe([
                    'attachments' => ['uploads/report.txt'],
                ]);
        });

        it('dehydrates stored file names only when the upload is dehydrated', function (string $configuration, bool $shouldDehydrate): void {
            $livewire = Livewire::make();
            $upload = FileUpload::make('attachment')
                ->fetchFileInformation(false)
                ->storeFileNamesIn(statePath: static fn (): string => 'metadata.original_name');
            $group = Group::make([$upload]);

            match ($configuration) {
                'disabled' => $upload->disabled(),
                'ancestor disabled' => $group->disabled(),
                'not saved' => $upload->saved(false),
                'not dehydrated' => $upload->dehydrated(false),
                'disabled but saved' => $upload->disabled()->saved(),
                'disabled but dehydrated' => $upload->disabled()->dehydrated(),
                'ancestor disabled but saved' => $group->disabled()->saved(),
                default => null,
            };

            $schema = Schema::make($livewire)
                ->statePath('data.section')
                ->components([
                    Field::make('title'),
                    Field::make('metadata.caption'),
                    $group,
                ])
                ->fill([
                    'title' => 'Keep this title',
                    'attachment' => 'uploads/report.txt',
                    'metadata' => [
                        'caption' => 'Keep this caption',
                        'original_name' => 'Original report.txt',
                    ],
                ]);

            // Simulate a client-supplied filename after hydration.
            $livewire->data['section']['metadata']['original_name'] = 'Client-supplied report.txt';

            $state = $schema->getState();

            expect($state['title'])->toBe('Keep this title')
                ->and($state['metadata']['caption'])->toBe('Keep this caption');

            if ($shouldDehydrate) {
                expect($state['attachment'])->toBe('uploads/report.txt')
                    ->and($state['metadata']['original_name'])->toBe('Client-supplied report.txt');
            } else {
                expect($state)->not->toHaveKey('attachment')
                    ->and($state['metadata'] ?? [])->not->toHaveKey('original_name');
            }
        })->with([
            'enabled' => ['enabled', true],
            'directly disabled' => ['disabled', false],
            'ancestor disabled' => ['ancestor disabled', false],
            'not saved' => ['not saved', false],
            'not dehydrated' => ['not dehydrated', false],
            'explicit save opt-in' => ['disabled but saved', true],
            'explicit dehydration opt-in' => ['disabled but dehydrated', true],
            'ancestor save opt-in' => ['ancestor disabled but saved', true],
        ]);

        it('only dehydrates stored file names of files in the upload', function (bool $isMultiple): void {
            $livewire = Livewire::make();
            $schema = Schema::make($livewire)
                ->statePath('data')
                ->components([
                    FileUpload::make('attachment')
                        ->fetchFileInformation(false)
                        ->multiple($isMultiple)
                        ->storeFileNamesIn('original_names'),
                    FileUpload::make('empty')
                        ->fetchFileInformation(false)
                        ->multiple($isMultiple)
                        ->storeFileNamesIn('empty_names'),
                ])
                ->fill([
                    'attachment' => $isMultiple ? ['uploads/report.txt'] : 'uploads/report.txt',
                    'original_names' => $isMultiple ? ['uploads/report.txt' => 'Report.txt'] : 'Report.txt',
                ]);

            if ($isMultiple) {
                $livewire->data['original_names']['uploads/other.txt'] = 'Submitted.txt';
            }

            $livewire->data['empty_names'] = $isMultiple ? ['uploads/other.txt' => 'Submitted.txt'] : 'Submitted.txt';

            $state = $schema->getState();

            expect($state['original_names'])->toBe($isMultiple ? ['uploads/report.txt' => 'Report.txt'] : 'Report.txt')
                ->and($state['empty_names'])->toBe($isMultiple ? [] : null);
        })->with(['single' => false, 'multiple' => true]);

        it('keeps stored file names when `dehydrateStateUsing()` changes the paths', function (bool $isMultiple): void {
            $livewire = Livewire::make();
            $schema = Schema::make($livewire)
                ->statePath('data')
                ->components([
                    FileUpload::make('attachment')
                        ->fetchFileInformation(false)
                        ->multiple($isMultiple)
                        ->storeFileNamesIn('original_names')
                        ->dehydrateStateUsing(static fn (): string => 'changed'),
                ])
                ->fill([
                    'attachment' => $isMultiple ? ['uploads/report.txt'] : 'uploads/report.txt',
                    'original_names' => $isMultiple ? ['uploads/report.txt' => 'Report.txt'] : 'Report.txt',
                ]);

            expect($schema->getState())->toBe([
                'attachment' => 'changed',
                'original_names' => $isMultiple ? ['uploads/report.txt' => 'Report.txt'] : 'Report.txt',
            ]);
        })->with(['single' => false, 'multiple' => true]);

        it('dehydrates parent-relative file names only when a state-path ancestor is dehydrated', function (string $configuration, bool $shouldDehydrate): void {
            $group = Group::make([
                FileUpload::make('attachment')
                    ->fetchFileInformation(false)
                    ->storeFileNamesIn('../original_name'),
            ])->statePath('section');

            match ($configuration) {
                'disabled' => $group->disabled(),
                'disabled but saved' => $group->disabled()->saved(),
                'disabled but dehydrated' => $group->disabled()->dehydrated(),
                default => null,
            };

            $schema = Schema::make(Livewire::make())
                ->statePath('data')
                ->components([Field::make('title'), $group])
                ->fill([
                    'title' => 'Keep this title',
                    'section' => ['attachment' => 'uploads/report.txt'],
                    'original_name' => 'Client-supplied report.txt',
                ]);

            expect($schema->getState())->toBe($shouldDehydrate ? [
                'title' => 'Keep this title',
                'section' => ['attachment' => 'uploads/report.txt'],
                'original_name' => 'Client-supplied report.txt',
            ] : ['title' => 'Keep this title']);
        })->with([
            'enabled' => ['enabled', true],
            'disabled' => ['disabled', false],
            'explicit save opt-in' => ['disabled but saved', true],
            'explicit dehydration opt-in' => ['disabled but dehydrated', true],
        ]);

        it('uses an overridden `getFileNamesStatePath()` for resolving, storing, reading, and removing file names', function (): void {
            $livewire = Livewire::make()->data([]);
            $upload = (new class('attachment') extends FileUpload
            {
                public function getFileNamesStatePath(bool $isAbsolute = true): ?string
                {
                    return $isAbsolute ? 'data.original_names' : '../original_names';
                }
            })
                ->container(Schema::make($livewire)->statePath('data.section'))
                ->storeFileNamesIn('unused_names');

            expect($upload->getFileNamesStatePath())->toBe('data.original_names');

            $upload->storeFileName('uploads/report.txt', 'Annual report.txt');

            expect($livewire->data)->toBe(['original_names' => 'Annual report.txt'])
                ->and($upload->getStoredFileNames())->toBe('Annual report.txt');

            $upload->removeStoredFileName('uploads/report.txt');

            expect($livewire->data)->toBe(['original_names' => null]);
        });
    });

    describe('uploading message', function (): void {
        it('returns a default `getUploadingMessage()`', function (): void {
            $upload = FileUpload::make('file');
            expect($upload->getUploadingMessage())->toBeString();
            expect($upload->getUploadingMessage())->not->toBeEmpty();
        });

        it('can set `uploadingMessage()`', function (): void {
            $upload = FileUpload::make('file')->uploadingMessage('Please wait...');
            expect($upload->getUploadingMessage())->toBe('Please wait...');
        });

        it('can set `uploadingMessage()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->uploadingMessage(static fn (): string => 'Uploading your file...');

            expect($upload->getUploadingMessage())->toBe('Uploading your file...');
        });
    });

    describe('`image()` convenience method', function (): void {
        it('sets accepted file types to `image/*`', function (): void {
            $upload = FileUpload::make('photo')->image();
            expect($upload->getAcceptedFileTypes())->toBe(['image/*']);
        });
    });

    describe('`getValidationRules()` structure', function (): void {
        it('includes `maxFiles` rule when `maxFiles()` is set', function (): void {
            $upload = FileUpload::make('files')->maxFiles(5);
            $rules = $upload->getValidationRules();
            $stringRules = array_filter($rules, is_string(...));

            expect($stringRules)->toContain('max:5');
        });

        it('includes `minFiles` rule when `minFiles()` is set', function (): void {
            $upload = FileUpload::make('files')->minFiles(2);
            $rules = $upload->getValidationRules();
            $stringRules = array_filter($rules, is_string(...));

            expect($stringRules)->toContain('min:2');
        });

        it('always includes `array` rule', function (): void {
            $upload = FileUpload::make('files');
            $rules = $upload->getValidationRules();
            $stringRules = array_filter($rules, is_string(...));

            expect($stringRules)->toContain('array');
        });
    });

    describe('`getAutomaticallyCropImagesAspectRatio()` logic', function (): void {
        it('returns `null` when `automaticallyCropImagesToAspectRatio()` is not enabled', function (): void {
            $upload = FileUpload::make('photo')->imageAspectRatio('16:9');
            expect($upload->getAutomaticallyCropImagesAspectRatio())->toBeNull();
        });

        it('returns `null` when enabled but no aspect ratio set', function (): void {
            $upload = FileUpload::make('photo')->automaticallyCropImagesToAspectRatio();
            expect($upload->getAutomaticallyCropImagesAspectRatio())->toBeNull();
        });

        it('returns the first ratio from an array when enabled', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio(['16:9', '4:3'])
                ->automaticallyCropImagesToAspectRatio();

            expect($upload->getAutomaticallyCropImagesAspectRatio())->toBe('16:9');
        });

        it('returns the string ratio when enabled', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('4:3')
                ->automaticallyCropImagesToAspectRatio();

            expect($upload->getAutomaticallyCropImagesAspectRatio())->toBe('4:3');
        });
    });

    describe('`getImageEditorViewportHeight()` logic', function (): void {
        it('returns explicit value when no resize height or crop ratio', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorViewportHeight(600);

            expect($upload->getImageEditorViewportHeight())->toBe(600);
        });

        it('returns `null` by default', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageEditorViewportHeight())->toBeNull();
        });

        it('computes from `automaticallyResizeImagesToHeight()` when set', function (): void {
            $upload = FileUpload::make('photo')
                ->automaticallyResizeImagesToHeight('400')
                ->automaticallyResizeImagesToWidth('800');

            $height = $upload->getImageEditorViewportHeight();

            expect($height)->toBeInt();
            expect($height)->toBeGreaterThan(0);
        });

        it('computes from crop aspect ratio when no resize height', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyCropImagesToAspectRatio();

            expect($upload->getImageEditorViewportHeight())->toBe(9);
        });
    });

    describe('`getImageEditorViewportWidth()` logic', function (): void {
        it('returns explicit value when no resize width or crop ratio', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorViewportWidth(800);

            expect($upload->getImageEditorViewportWidth())->toBe(800);
        });

        it('returns `null` by default', function (): void {
            $upload = FileUpload::make('photo');

            expect($upload->getImageEditorViewportWidth())->toBeNull();
        });

        it('computes from `automaticallyResizeImagesToWidth()` when set', function (): void {
            $upload = FileUpload::make('photo')
                ->automaticallyResizeImagesToWidth('800')
                ->automaticallyResizeImagesToHeight('400');

            $width = $upload->getImageEditorViewportWidth();

            expect($width)->toBeInt();
            expect($width)->toBeGreaterThan(0);
        });

        it('computes from crop aspect ratio when no resize width', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyCropImagesToAspectRatio();

            expect($upload->getImageEditorViewportWidth())->toBe(16);
        });
    });

    describe('`getAutomaticallyOpenImageEditorForAspectRatio()` logic', function (): void {
        it('returns `null` when not enabled', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9');

            expect($upload->getAutomaticallyOpenImageEditorForAspectRatio())->toBeNull();
        });

        it('returns a float when enabled with a string ratio', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyOpenImageEditorForAspectRatio();

            $ratio = $upload->getAutomaticallyOpenImageEditorForAspectRatio();

            expect($ratio)->toBeFloat();
            expect(round($ratio, 4))->toBe(round(16 / 9, 4));
        });

        it('returns a float from array ratio (uses first element)', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio(['4:3'])
                ->automaticallyOpenImageEditorForAspectRatio();

            $ratio = $upload->getAutomaticallyOpenImageEditorForAspectRatio();

            expect($ratio)->toBeFloat();
            expect(round($ratio, 4))->toBe(round(4 / 3, 4));
        });
    });

    describe('`getImageEditorAspectRatioOptionsForJs()` logic', function (): void {
        it('returns empty array when fewer than 2 options', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorAspectRatioOptions(['16:9']);

            expect($upload->getImageEditorAspectRatioOptionsForJs())->toBe([]);
        });

        it('returns mapped options when 2 or more options provided', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorAspectRatioOptions(['16:9', '4:3']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();

            expect($options)->toHaveCount(2);
            expect(array_keys($options))->toBe(['16:9', '4:3']);
        });

        it('includes `null` option as "no fixed" label', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorAspectRatioOptions([null, '16:9']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();

            expect($options)->toHaveCount(2);
            expect(array_values($options)[1])->toBeFloat();
        });

        it('includes automatic crop ratio when set', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('1:1')
                ->automaticallyCropImagesToAspectRatio()
                ->imageEditorAspectRatioOptions(['16:9']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();

            expect($options)->toHaveCount(2);
        });

        it('deduplicates ratios', function (): void {
            $upload = FileUpload::make('photo')
                ->imageAspectRatio('16:9')
                ->automaticallyCropImagesToAspectRatio()
                ->imageEditorAspectRatioOptions(['16:9', '4:3']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();

            expect($options)->toHaveCount(2);
        });
    });

    describe('`imageEditorAspectRatioOptions()`', function (): void {
        it('can set `imageEditorAspectRatioOptions()`', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorAspectRatioOptions(['16:9', '4:3', '1:1']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();
            expect($options)->toHaveCount(3);
        });

        it('can set `imageEditorAspectRatioOptions()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->imageEditorAspectRatioOptions(static fn (): array => ['16:9', '1:1']);

            $options = $upload->getImageEditorAspectRatioOptionsForJs();
            expect($options)->toHaveCount(2);
        });
    });

    describe('`Closure` support for `FileUpload` configuration', function (): void {
        it('can set `appendFiles()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->appendFiles(static fn (): bool => true);

            expect($upload->shouldAppendFiles())->toBeTrue();
        });

        it('can set `orientImagesFromExif()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->orientImagesFromExif(static fn (): bool => false);

            expect($upload->shouldOrientImagesFromExif())->toBeFalse();
        });

        it('can set `automaticallyCropImagesToAspectRatio()` with a `Closure`', function (): void {
            $upload = FileUpload::make('photo')
                ->automaticallyCropImagesToAspectRatio(static fn (): bool => true);

            expect($upload->shouldAutomaticallyCropImagesToAspectRatio())->toBeTrue();
        });

        it('can set `editableSvgs()` with a `Closure`', function (): void {
            $upload = FileUpload::make('icon')
                ->editableSvgs(static fn (): bool => false);

            expect($upload->canEditSvgs())->toBeFalse();
        });

        it('can set `confirmSvgEditing()` with a `Closure`', function (): void {
            $shouldConfirm = true;
            $upload = FileUpload::make('icon')
                ->confirmSvgEditing(static function () use (&$shouldConfirm): bool {
                    return $shouldConfirm;
                });

            expect($upload->shouldConfirmSvgEditing())->toBeTrue()
                ->and($upload->isSvgEditingConfirmed())->toBeTrue();

            $shouldConfirm = false;

            expect($upload->shouldConfirmSvgEditing())->toBeFalse()
                ->and($upload->isSvgEditingConfirmed())->toBeFalse();
        });

        it('can set `panelLayout()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->panelLayout(static fn (): string => 'grid');

            expect($upload->getPanelLayout())->toBe('grid');
        });

        it('can set `panelAspectRatio()` with a `Closure`', function (): void {
            $upload = FileUpload::make('file')
                ->panelAspectRatio(static fn (): string => '16:9');

            expect($upload->getPanelAspectRatio())->toBe('16:9');
        });
    });

});

describe('rendering', function (): void {
    it('can render with `avatar()`', function (): void {
        livewire(RenderFileUploadWithAvatar::class)
            ->assertSuccessful();
    });

    it('can render with `panelLayout()` set to `grid`', function (): void {
        livewire(RenderFileUploadWithGridLayout::class)
            ->assertSuccessful();
    });

    it('can render with `panelLayout()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosurePanelLayout::class)
            ->assertSuccessful();
    });

    it('can render with `panelAspectRatio()`', function (): void {
        livewire(RenderFileUploadWithPanelAspectRatio::class)
            ->assertSuccessful();
    });

    it('can render with `panelAspectRatio()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosurePanelAspectRatio::class)
            ->assertSuccessful();
    });

    it('can render with `imageEditor()`', function (): void {
        livewire(RenderFileUploadWithImageEditor::class)
            ->assertSuccessful();
    });

    it('can render with `imageEditor()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureImageEditor::class)
            ->assertSuccessful();
    });

    it('can render with `circleCropper()`', function (): void {
        livewire(RenderFileUploadWithCircleCropper::class)
            ->assertSuccessful();
    });

    it('can render with `circleCropper()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureCircleCropper::class)
            ->assertSuccessful();
    });

    it('can render with `multiple()`', function (): void {
        livewire(RenderFileUploadWithMultiple::class)
            ->assertSuccessful();
    });

    it('can render with `multiple()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureMultiple::class)
            ->assertSuccessful();
    });

    it('can render with `deletable(false)`', function (): void {
        livewire(RenderFileUploadWithNotDeletable::class)
            ->assertSuccessful();
    });

    it('can render with `deletable()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureDeletable::class)
            ->assertSuccessful();
    });

    it('can render with `downloadable()`', function (): void {
        livewire(RenderFileUploadWithDownloadable::class)
            ->assertSuccessful();
    });

    it('can render with `downloadable()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureDownloadable::class)
            ->assertSuccessful();
    });

    it('can render with `openable()`', function (): void {
        livewire(RenderFileUploadWithOpenable::class)
            ->assertSuccessful();
    });

    it('can render with `openable()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureOpenable::class)
            ->assertSuccessful();
    });

    it('can render with `pasteable(false)`', function (): void {
        livewire(RenderFileUploadWithNotPasteable::class)
            ->assertSuccessful();
    });

    it('can render with `previewable(false)`', function (): void {
        livewire(RenderFileUploadWithNotPreviewable::class)
            ->assertSuccessful();
    });

    it('can render with `reorderable()`', function (): void {
        livewire(RenderFileUploadWithReorderable::class)
            ->assertSuccessful();
    });

    it('can render with `reorderable()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureReorderable::class)
            ->assertSuccessful();
    });

    it('can render with `appendFiles()`', function (): void {
        livewire(RenderFileUploadWithAppendFiles::class)
            ->assertSuccessful();
    });

    it('can render with `appendFiles()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureAppendFiles::class)
            ->assertSuccessful();
    });

    it('can render with `orientImagesFromExif(false)`', function (): void {
        livewire(RenderFileUploadWithNoExifOrientation::class)
            ->assertSuccessful();
    });

    it('can render with `orientImagesFromExif()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureExifOrientation::class)
            ->assertSuccessful();
    });

    it('can render with `imagePreviewHeight()`', function (): void {
        livewire(RenderFileUploadWithImagePreviewHeight::class)
            ->assertSuccessful();
    });

    it('can render with `imageEditorMode()`', function (): void {
        livewire(RenderFileUploadWithImageEditorMode::class)
            ->assertSuccessful();
    });

    it('can render with `imageEditorEmptyFillColor()`', function (): void {
        livewire(RenderFileUploadWithImageEditorEmptyFillColor::class)
            ->assertSuccessful();
    });

    it('can render with `imageCropAspectRatio()`', function (): void {
        livewire(RenderFileUploadWithImageCropAspectRatio::class)
            ->assertSuccessful();
    });

    it('can render with `acceptedFileTypes()`', function (): void {
        livewire(RenderFileUploadWithAcceptedFileTypes::class)
            ->assertSuccessful();
    });

    it('can render with `acceptedFileTypes()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureAcceptedFileTypes::class)
            ->assertSuccessful();
    });

    it('can render with `maxFiles()`', function (): void {
        livewire(RenderFileUploadWithMaxFiles::class)
            ->assertSuccessful();
    });

    it('can render with `maxFiles()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureMaxFiles::class)
            ->assertSuccessful();
    });

    it('can render with `maxParallelUploads()`', function (): void {
        livewire(RenderFileUploadWithMaxParallelUploads::class)
            ->assertSuccessful();
    });

    it('can render with `mimeTypeMap()`', function (): void {
        livewire(RenderFileUploadWithMimeTypeMap::class)
            ->assertSuccessful();
    });

    it('can render with position properties', function (): void {
        livewire(RenderFileUploadWithPositions::class)
            ->assertSuccessful();
    });

    it('can render with `uploadingMessage()`', function (): void {
        livewire(RenderFileUploadWithUploadingMessage::class)
            ->assertSuccessful();
    });

    it('can render with `uploadingMessage()` set via `Closure`', function (): void {
        livewire(RenderFileUploadWithClosureUploadingMessage::class)
            ->assertSuccessful();
    });

    it('can render with `editableSvgs(false)`', function (): void {
        livewire(RenderFileUploadWithNoEditableSvgs::class)
            ->assertSuccessful();
    });

    it('can render with `confirmSvgEditing()`', function (): void {
        livewire(RenderFileUploadWithConfirmSvgEditing::class)
            ->assertSuccessful();
    });

    it('does not show escaped line breaks in SVG editing confirmation translations', function (): void {
        foreach (glob(__DIR__ . '/../../../../packages/forms/resources/lang/*/components.php') as $translationFile) {
            $locale = basename(dirname($translationFile));

            expect(__('filament-forms::components.file_upload.editor.svg.messages.confirmation', [], $locale))
                ->not->toContain('\\n');
        }

        expect(__('filament-forms::components.file_upload.editor.svg.messages.confirmation', [], 'en'))
            ->toContain("\n");
    });

    it('can render with `imageEditorViewportWidth()` and `imageEditorViewportHeight()`', function (): void {
        livewire(RenderFileUploadWithImageEditorViewport::class)
            ->assertSuccessful();
    });

    it('can render with `automaticallyResizeImagesToWidth()` and `automaticallyResizeImagesToHeight()`', function (): void {
        livewire(RenderFileUploadWithAutoResize::class)
            ->assertSuccessful();
    });

    it('can render with `automaticallyUpscaleImagesWhenResizing(false)`', function (): void {
        livewire(RenderFileUploadWithNoAutoUpscale::class)
            ->assertSuccessful();
    });

    it('can render with `automaticallyResizeImagesMode()`', function (): void {
        livewire(RenderFileUploadWithAutoResizeMode::class)
            ->assertSuccessful();
    });

    it('can render with `imageEditorAspectRatioOptions()`', function (): void {
        livewire(RenderFileUploadWithAspectRatioOptions::class)
            ->assertSuccessful();
    });

    it('can render with `image()`', function (): void {
        livewire(RenderFileUploadWithImage::class)
            ->assertSuccessful();
    });

    it('can render with `preserveFilenames()`', function (): void {
        livewire(RenderFileUploadWithPreserveFilenames::class)
            ->assertSuccessful();
    });

    it('can render with `storeFiles(false)`', function (): void {
        livewire(RenderFileUploadWithNoStoreFiles::class)
            ->assertSuccessful();
    });

    it('can render with `fetchFileInformation(false)`', function (): void {
        livewire(RenderFileUploadWithNoFetchFileInfo::class)
            ->assertSuccessful();
    });
});

describe('browser rendering', function (): void {
    it('can render `FileUpload` in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/file-upload-browser-test');

        $page
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $page->inDarkMode()
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();
    });

    it('only adds files from drops and pastes, not linked URLs', function (): void {
        $this->actingAs(User::factory()->create());

        $field = '[data-testid="attachment-upload"]';

        $page = visit('/file-upload-browser-test')
            ->assertVisible("{$field} [data-testid=\"filepond\"]");

        $page->page()->evaluate(<<<'JS'
            (() => {
                const field = document.querySelector('[data-testid="attachment-upload"] [data-testid="filepond"]')
                const { left, top, width, height } = field.getBoundingClientRect()
                const position = { clientX: left + (width / 2), clientY: top + (height / 2) }
                const target = document.elementFromPoint(position.clientX, position.clientY)

                const link = new DataTransfer()
                link.setData('text/uri-list', `${location.origin}/storage/dropped-link.txt`)

                for (const type of ['dragenter', 'dragover', 'drop']) {
                    target.dispatchEvent(new DragEvent(type, { ...position, dataTransfer: link, bubbles: true, cancelable: true }))
                }

                const pastedLink = new DataTransfer()
                pastedLink.setData('text/uri-list', `${location.origin}/storage/pasted-link.txt`)
                document.dispatchEvent(new ClipboardEvent('paste', { clipboardData: pastedLink, bubbles: true, cancelable: true }))

                const pastedHtml = new DataTransfer()
                pastedHtml.setData('text/html', `<p>Copied content</p><img src="${location.origin}/storage/pasted-image.txt">`)
                document.dispatchEvent(new ClipboardEvent('paste', { clipboardData: pastedHtml, bubbles: true, cancelable: true }))

                const pastedFile = new DataTransfer()
                pastedFile.items.add(new File(['Report'], 'pasted-file.txt', { type: 'text/plain' }))
                document.dispatchEvent(new ClipboardEvent('paste', { clipboardData: pastedFile, bubbles: true, cancelable: true }))
            })()
            JS);

        $page
            ->assertPresent("{$field} fieldset:has(legend:text-is(\"pasted-file.txt\"))")
            ->assertNotPresent("{$field} fieldset:has(legend:text-is(\"dropped-link.txt\"))")
            ->assertNotPresent("{$field} fieldset:has(legend:text-is(\"pasted-link.txt\"))")
            ->assertNotPresent("{$field} fieldset:has(legend:text-is(\"pasted-image.txt\"))")
            ->assertScript("performance.getEntriesByType('resource').filter((entry) => entry.name.includes('/storage/')).length", 0)
            ->assertNoSmoke();
    });

    it('only gives pasted files to the upload that is focused or under the pointer', function (): void {
        $this->actingAs(User::factory()->create());

        $attachments = '[data-testid="attachments-upload"]';
        $cover = '[data-testid="cover-upload"]';

        $page = visit('/file-upload-paste-browser-test')
            ->assertVisible("{$cover} [data-testid=\"filepond\"]");

        $page->page()->evaluate(<<<'JS'
            window.pasteFiles = (...names) => {
                const clipboardData = new DataTransfer()

                for (const name of names) {
                    clipboardData.items.add(new File(['Report'], name, { type: 'text/plain' }))
                }

                document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
            }
            JS);

        $attachmentsPond = $page->page()->locator("{$attachments} [data-testid=\"filepond\"]");
        $attachmentsPond->hover();
        $page->page()->evaluate("pasteFiles('pointed.txt')");
        $page->page()->locator("{$attachments} fieldset:has(legend:text-is(\"pointed.txt\"))")->waitFor();
        $page->assertNotPresent("{$cover} fieldset:has(legend:text-is(\"pointed.txt\"))");

        $page->page()->locator('[data-testid="caption-input"]')->focus();
        $page->page()->evaluate("pasteFiles('typing.txt')");

        $page->page()->locator('.fi-header-heading')->click();
        $page->page()->evaluate("pasteFiles('elsewhere.txt')");

        $page->page()->locator("{$cover} .filepond--browser")->focus();
        $page->page()->evaluate("pasteFiles('focused.txt')");
        $page->page()->locator("{$cover} fieldset:has(legend:text-is(\"focused.txt\"))")->waitFor();

        $page
            ->assertNotPresent("{$attachments} fieldset:has(legend:text-is(\"focused.txt\"))")
            ->assertNotPresent('fieldset:has(legend:text-is("typing.txt"))')
            ->assertNotPresent('fieldset:has(legend:text-is("elsewhere.txt"))');

        $page->page()->locator("{$cover} .filepond--browser")->focus();
        $page->page()->evaluate(<<<'JS'
            (async () => {
                const canvas = document.createElement('canvas')
                canvas.width = 20
                canvas.height = 20

                const image = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'))
                const clipboardData = new DataTransfer()
                clipboardData.items.add(new File([image], 'photo.png', { type: 'image/png' }))

                document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
            })()
            JS);
        $editButton = "{$cover} fieldset:has(legend:text-is(\"photo.png\")) .filepond--action-edit-item";
        $page->page()->locator($editButton)->click();
        $editor = $page->page()->locator("{$cover} [role=\"dialog\"]");
        $editor->locator('img[src^="data:"]')->first()->waitFor(['state' => 'attached']);
        $page->assertPresent("{$cover} [role=\"dialog\"]:focus-within");
        $page->page()->evaluate("pasteFiles('while-editing.txt')");
        $editor->getByRole('button', ['name' => 'Cancel', 'exact' => true])->click();
        $editor->waitFor(['state' => 'hidden']);
        $page->assertPresent("{$editButton}:focus");

        $page->page()->locator("{$attachments} .filepond--browser")->focus();
        $page->assertPresent("{$attachments}:focus-within");
        $page->page()->evaluate("pasteFiles('after-editing.txt')");
        $page->page()->locator("{$attachments} fieldset:has(legend:text-is(\"after-editing.txt\"))")->waitFor();

        $page
            ->assertPresent("{$cover} fieldset:has(legend:text-is(\"photo.png\"))")
            ->assertNotPresent('fieldset:has(legend:text-is("while-editing.txt"))');

        $page->page()->locator('.fi-header-heading')->click();
        $attachmentsPond->hover();
        $page->page()->evaluate("pasteFiles('over-limit.txt', 'also-over-limit.txt')");
        $page->page()->evaluate("pasteFiles('fits.txt')");
        $page->page()->locator("{$attachments} fieldset:has(legend:text-is(\"fits.txt\"))")->waitFor();

        $page
            ->assertNotPresent('fieldset:has(legend:text-is("over-limit.txt"))')
            ->assertNotPresent('fieldset:has(legend:text-is("also-over-limit.txt"))');

        $page->page()->locator('.fi-header-heading')->click();
        $page->page()->evaluate("document.querySelector('[data-testid=\"attachments-upload\"]').style.display = 'none'");
        $page->page()->evaluate("pasteFiles('only-shown.txt')");
        $page->page()->locator("{$cover} fieldset:has(legend:text-is(\"only-shown.txt\"))")->waitFor();

        $page->assertNoSmoke();
    });

    it('can remove a stored file through the Alpine scope', function (): void {
        $this->actingAs(User::factory()->create());

        $deletedFiles = [];
        $remainingFiles = [];

        FileUpload::configureUsing(
            static function (FileUpload $component) use (&$deletedFiles, &$remainingFiles): void {
                $component
                    ->default(['first.txt', 'second.txt'])
                    ->deleteUploadedFileUsing(static function (FileUpload $component, string $file) use (&$deletedFiles, &$remainingFiles): void {
                        $deletedFiles[] = $file;
                        $remainingFiles = array_values($component->getRawState());
                    });
            },
            during: static function () use (&$deletedFiles, &$remainingFiles): void {
                $page = visit('/file-upload-browser-test');

                $page->assertPresent('[data-testid="attachment-upload"] fieldset:has(legend:text-is("first.txt"))');
                $page->page()->locator('[data-testid="attachment-upload"] fieldset:has(legend:text-is("second.txt")) button:enabled')->click();

                $page
                    ->assertNotPresent('[data-testid="attachment-upload"] fieldset:has(legend:text-is("second.txt"))')
                    ->assertPresent('[data-testid="attachment-upload"] fieldset:has(legend:text-is("first.txt"))')
                    ->assertNoSmoke()
                    ->assertNoAccessibilityIssues();

                expect($deletedFiles)->toBe(['second.txt'])
                    ->and($remainingFiles)->toBe(['first.txt']);

                $page->inDarkMode()->assertNoAccessibilityIssues();
            },
        );
    });
});

class RenderFileUploadWithAvatar extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->avatar()])->statePath('data');
    }
}

class RenderFileUploadWithGridLayout extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->panelLayout('grid')])->statePath('data');
    }
}

class RenderFileUploadWithClosurePanelLayout extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->panelLayout(static fn (): string => 'grid')])->statePath('data');
    }
}

class RenderFileUploadWithPanelAspectRatio extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->panelAspectRatio('16:9')])->statePath('data');
    }
}

class RenderFileUploadWithClosurePanelAspectRatio extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->panelAspectRatio(static fn (): string => '16:9')])->statePath('data');
    }
}

class RenderFileUploadWithImageEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()])->statePath('data');
    }
}

class RenderFileUploadWithClosureImageEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithCircleCropper extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->circleCropper()])->statePath('data');
    }
}

class RenderFileUploadWithClosureCircleCropper extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->circleCropper(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithMultiple extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()])->statePath('data');
    }
}

class RenderFileUploadWithClosureMultiple extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithNotDeletable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->deletable(false)])->statePath('data');
    }
}

class RenderFileUploadWithClosureDeletable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->deletable(static fn (): bool => false)])->statePath('data');
    }
}

class RenderFileUploadWithDownloadable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->downloadable()])->statePath('data');
    }
}

class RenderFileUploadWithClosureDownloadable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->downloadable(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithOpenable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->openable()])->statePath('data');
    }
}

class RenderFileUploadWithClosureOpenable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->openable(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithNotPasteable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->pasteable(false)])->statePath('data');
    }
}

class RenderFileUploadWithNotPreviewable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->previewable(false)])->statePath('data');
    }
}

class RenderFileUploadWithReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->reorderable()])->statePath('data');
    }
}

class RenderFileUploadWithClosureReorderable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->reorderable(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithAppendFiles extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->appendFiles()])->statePath('data');
    }
}

class RenderFileUploadWithClosureAppendFiles extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->appendFiles(static fn (): bool => true)])->statePath('data');
    }
}

class RenderFileUploadWithNoExifOrientation extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->orientImagesFromExif(false)])->statePath('data');
    }
}

class RenderFileUploadWithClosureExifOrientation extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->orientImagesFromExif(static fn (): bool => false)])->statePath('data');
    }
}

class RenderFileUploadWithImagePreviewHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imagePreviewHeight('200')])->statePath('data');
    }
}

class RenderFileUploadWithImageEditorMode extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->imageEditorMode(2)])->statePath('data');
    }
}

class RenderFileUploadWithImageEditorEmptyFillColor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->imageEditorEmptyFillColor('#ffffff')])->statePath('data');
    }
}

class RenderFileUploadWithImageCropAspectRatio extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageCropAspectRatio('16:9')])->statePath('data');
    }
}

class RenderFileUploadWithAcceptedFileTypes extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->acceptedFileTypes(['image/jpeg', 'image/png'])])->statePath('data');
    }
}

class RenderFileUploadWithClosureAcceptedFileTypes extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->acceptedFileTypes(static fn (): array => ['application/pdf'])])->statePath('data');
    }
}

class RenderFileUploadWithMaxFiles extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->maxFiles(5)])->statePath('data');
    }
}

class RenderFileUploadWithClosureMaxFiles extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('files')->multiple()->maxFiles(static fn (): int => 10)])->statePath('data');
    }
}

class RenderFileUploadWithMaxParallelUploads extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->maxParallelUploads(3)])->statePath('data');
    }
}

class RenderFileUploadWithMimeTypeMap extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->mimeTypeMap(['jpg' => 'image/jpeg'])])->statePath('data');
    }
}

class RenderFileUploadWithPositions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            FileUpload::make('file')
                ->loadingIndicatorPosition('left')
                ->removeUploadedFileButtonPosition('right')
                ->uploadButtonPosition('left')
                ->uploadProgressIndicatorPosition('left'),
        ])->statePath('data');
    }
}

class RenderFileUploadWithUploadingMessage extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->uploadingMessage('Please wait...')])->statePath('data');
    }
}

class RenderFileUploadWithClosureUploadingMessage extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->uploadingMessage(static fn (): string => 'Uploading your file...')])->statePath('data');
    }
}

class RenderFileUploadWithNoEditableSvgs extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('icon')->editableSvgs(false)])->statePath('data');
    }
}

class RenderFileUploadWithConfirmSvgEditing extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('icon')->confirmSvgEditing()])->statePath('data');
    }
}

class RenderFileUploadWithImageEditorViewport extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->imageEditorViewportWidth(1920)->imageEditorViewportHeight(1080)])->statePath('data');
    }
}

class RenderFileUploadWithAutoResize extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->automaticallyResizeImagesToWidth('800')->automaticallyResizeImagesToHeight('600')])->statePath('data');
    }
}

class RenderFileUploadWithNoAutoUpscale extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->automaticallyUpscaleImagesWhenResizing(false)])->statePath('data');
    }
}

class RenderFileUploadWithAutoResizeMode extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->automaticallyResizeImagesMode('cover')])->statePath('data');
    }
}

class RenderFileUploadWithAspectRatioOptions extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->imageEditor()->imageEditorAspectRatioOptions(['16:9', '4:3'])])->statePath('data');
    }
}

class RenderFileUploadWithImage extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('photo')->image()])->statePath('data');
    }
}

class RenderFileUploadWithPreserveFilenames extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->preserveFilenames()])->statePath('data');
    }
}

class RenderFileUploadWithNoStoreFiles extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->storeFiles(false)])->statePath('data');
    }
}

class RenderFileUploadWithNoFetchFileInfo extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([FileUpload::make('file')->fetchFileInformation(false)])->statePath('data');
    }
}

class TestComponentWithFileUploadRecord extends Livewire
{
    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('status')
                    ->fetchFileInformation(false),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }
}

class TestComponentWithFileUploadRecordAndName extends TestComponentWithFileUploadRecord
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                TextInput::make('name'),
                FileUpload::make('status'),
            ])
            ->model($this->record)
            ->statePath('data');
    }
}

class TestComponentWithFileUploadRecordPreventingTampering extends Livewire
{
    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('status')
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }
}

class TestComponentWithFileUploadPreventingTamperingWithoutRecord extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('status')
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithFileUploadRecordAllowingTemplateFilePaths extends Livewire
{
    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('status')
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering(
                        allowFilePathUsing: static fn (string $file): bool => str_starts_with($file, 'templates/'),
                    ),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }
}

class TestComponentWithAcceptedFileTypesUpload extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('avatar')
                    ->disk('local')
                    ->directory('avatars')
                    ->acceptedFileTypes(['image/png']),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithMultipleFileUploadRecordPreventingTampering extends Livewire
{
    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('json')
                    ->multiple()
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering(),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }
}

class TestComponentWithFileUploadRecordPreventingTamperingAndCustomMessage extends Livewire
{
    public User $record;

    public function mount(): void
    {
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('status')
                    ->fetchFileInformation(false)
                    ->preventFilePathTampering()
                    ->validationMessages([
                        'tampered' => 'The selected attachment is not permitted.',
                    ]),
            ])
            ->model($this->record)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }
}

describe('state hydration', function (): void {
    $makeS3Disk = static fn (int $statusCode): FilesystemAdapter => Storage::build([
        'driver' => 's3',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'region' => 'us-east-1',
        'bucket' => 'test-bucket',
        'retries' => 0,
        'handler' => static fn (CommandInterface $command): PromiseInterface => Create::rejectionFor(
            new S3Exception('Unavailable', $command, ['response' => new Response($statusCode)]),
        ),
    ]);

    $makeField = function (callable $configure): FileUpload {
        $field = FileUpload::make('document');

        $configure($field);

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$field]);

        $field->container($schema);

        return $field;
    };

    it('filters out files that do not exist on disk when `$shouldFetchFileInformation` is true', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/exists.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field) => $field->multiple());
        $field->getContainer()->fill(['document' => ['uploads/exists.jpg', 'uploads/missing.jpg']]);

        expect(array_values($field->getRawState()))->toBe(['uploads/exists.jpg']);
    });

    it('filters out stored paths that the disk cannot resolve', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/exists.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field) => $field->multiple());
        $field->getContainer()->fill(['document' => ['uploads/exists.jpg', '../../outside-the-disk.jpg', "uploads/a\x01b.jpg"]]);

        expect(array_values($field->getRawState()))->toBe(['uploads/exists.jpg']);
    });

    it('keeps the stored path of a record that is saved after the disk could not be reached', function (FilesystemAdapter $disk): void {
        Storage::set('local', $disk);

        $user = User::factory()->create(['name' => 'Old name', 'status' => 'uploads/contract.pdf']);

        $component = livewire(TestComponentWithFileUploadRecordAndName::class, ['record' => $user]);

        $uploadedFiles = array_values($component->instance()->form->getComponent('status')->getUploadedFiles());

        $component
            ->set('data.name', 'New name')
            ->call('save')
            ->assertHasNoFormErrors();

        expect($user->refresh())
            ->name->toBe('New name')
            ->status->toBe('uploads/contract.pdf');

        // The file is still displayed, so that it can be replaced or removed.
        expect($uploadedFiles)->toHaveCount(1)
            ->and($uploadedFiles[0]['name'])->toBe('contract.pdf')
            ->and($uploadedFiles[0]['size'])->toBe(0)
            ->and($uploadedFiles[0]['type'])->toBe('application/octet-stream')
            ->and($uploadedFiles[0]['url'])->toContain('uploads/contract.pdf');
    })->with([
        'S3 is unavailable' => fn (): FilesystemAdapter => $makeS3Disk(503),
        'S3 denies access' => fn (): FilesystemAdapter => $makeS3Disk(403),
        'connection fails' => function (): FilesystemAdapter {
            // The FTP adapter throws its own exceptions when it cannot connect.
            $adapter = new class(sys_get_temp_dir()) extends LocalFilesystemAdapter
            {
                public function fileExists(string $location): bool
                {
                    throw new class extends RuntimeException implements FilesystemException {};
                }

                public function fileSize(string $path): FileAttributes
                {
                    throw new class extends RuntimeException implements FilesystemException {};
                }
            };

            return new FilesystemAdapter(new Filesystem($adapter), $adapter);
        },
    ]);

    it('filters out blank string files', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/file.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field) => $field->multiple());
        $field->getContainer()->fill(['document' => ['uploads/file.jpg', '']]);

        expect(array_values($field->getRawState()))->toBe(['uploads/file.jpg']);
    });

    it('keeps all non-blank entries when `fetchFileInformation(false)` is set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field
            ->multiple()
            ->fetchFileInformation(false));
        $field->getContainer()->fill(['document' => ['uploads/imaginary-1.jpg', 'uploads/imaginary-2.jpg']]);

        expect(array_values($field->getRawState()))->toBe(['uploads/imaginary-1.jpg', 'uploads/imaginary-2.jpg']);
    });
});

describe('`getUploadedFile()` branches', function (): void {
    $makeField = function (callable $configure): FileUpload {
        $field = FileUpload::make('document')
            ->container(Schema::make(Livewire::make())->statePath('data'));

        $configure($field);

        return $field;
    };

    it('returns `null` when the file does not exist and `$shouldFetchFileInformation` is true', function () use ($makeField): void {
        Storage::fake('local');

        $field = $makeField(static fn (FileUpload $field): FileUpload => $field);

        expect($field->getUploadedFile('uploads/missing.jpg', null))->toBeNull();
    });

    it('returns `null` when the disk cannot resolve the path and `$shouldFetchFileInformation` is true', function () use ($makeField): void {
        Storage::fake('local');

        $field = $makeField(static fn (FileUpload $field): FileUpload => $field);

        expect($field->getUploadedFile('../../outside-the-disk.jpg', null))->toBeNull();
    });

    it('uses `storedFileNames[$file]` as the display name when the field is multiple', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/abc.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field) => $field->multiple());

        $result = $field->getUploadedFile(
            'uploads/abc.jpg',
            ['uploads/abc.jpg' => 'pretty-name.jpg'],
        );

        expect($result['name'])->toBe('pretty-name.jpg');
    });

    it('uses `storedFileNames` as a string when the field is single', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/abc.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field): FileUpload => $field);

        $result = $field->getUploadedFile('uploads/abc.jpg', 'single-name.jpg');

        expect($result['name'])->toBe('single-name.jpg');
    });

    it('returns `size: 0` and `type: null` when `fetchFileInformation(false)` is set', function () use ($makeField): void {
        $field = $makeField(static fn (FileUpload $field) => $field->fetchFileInformation(false));

        $result = $field->getUploadedFile('uploads/never-stored.jpg', null);

        expect($result)->toBeArray();
        expect($result['size'])->toBe(0);
        expect($result['type'])->toBeNull();
    });

    it('falls back to `Storage::url()` for `private` visibility when `temporaryUrl()` is unsupported', function () use ($makeField): void {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/private.jpg', 'data');

        $field = $makeField(static fn (FileUpload $field) => $field->visibility('private'));

        $result = $field->getUploadedFile('uploads/private.jpg', null);

        expect($result)->toBeArray();
        expect($result['url'])->not->toBeEmpty();
    });
});

describe('`saveUploadedFile()` branches', function (): void {
    $makeField = function (callable $configure): FileUpload {
        $field = FileUpload::make('document')
            ->container(Schema::make(Livewire::make())->statePath('data'));

        $configure($field);

        return $field;
    };

    $makeTemporaryUploadedFile = function (string $filename = 'hello.txt', string $content = 'data', bool $isRemote = false): TemporaryUploadedFile {
        if ($isRemote) {
            $temporaryDisk = FakeS3Disk::make();
            config()->set('filesystems.disks.tmp-for-tests', $temporaryDisk->getConfig());
            Storage::set('tmp-for-tests', $temporaryDisk);
        } else {
            Storage::fake('tmp-for-tests');
        }

        $temporaryFileName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(
            UploadedFile::fake()->create($filename),
        );
        Storage::disk('tmp-for-tests')->put("livewire-tmp/{$temporaryFileName}", $content);

        return TemporaryUploadedFile::createFromLivewire($temporaryFileName);
    };

    it('rejects custom file names outside the configured `directory()` before storing or moving', function (bool $moveFiles) use ($makeField, $makeTemporaryUploadedFile): void {
        $file = $makeTemporaryUploadedFile();
        $diskName = $moveFiles ? 'tmp-for-tests' : 'public';

        if (! $moveFiles) {
            Storage::fake($diskName);
        }
        $disk = Storage::disk($diskName);
        $disk->put('photos/1/document.txt', 'Existing document');
        $filesBefore = $disk->allFiles();
        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk($diskName)
            ->directory('photos/2')
            ->moveFiles()
            ->getUploadedFileNameForStorageUsing(static fn (): string => '..\\1\\document.txt'));

        expect(fn () => $field->saveUploadedFile($file))
            ->toThrow(InvalidArgumentException::class, 'The file name must be a relative path to a file within the configured directory.');

        expect($disk->allFiles())->toBe($filesBefore)
            ->and($disk->get('photos/1/document.txt'))->toBe('Existing document')
            ->and($file->exists())->toBeTrue();
    })->with(['move' => true, 'store' => false]);

    it('stores custom file names and normalized descendants beneath `directory()`', function (bool $moveFiles, bool $isRemote, ?string $directory, string $fileName, string $expectedPath) use ($makeField, $makeTemporaryUploadedFile): void {
        $file = $makeTemporaryUploadedFile(content: 'New document', isRemote: $isRemote);
        $diskName = $moveFiles ? 'tmp-for-tests' : 'public';

        if (! $moveFiles) {
            Storage::set($diskName, $isRemote ? FakeS3Disk::make() : Storage::fake($diskName));
        }
        $disk = Storage::disk($diskName);
        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk($diskName)
            ->directory($directory)
            ->moveFiles()
            ->getUploadedFileNameForStorageUsing(static fn (): string => $fileName));

        expect($field->saveUploadedFile($file))->toBe($expectedPath)
            ->and($disk->get($expectedPath))->toBe('New document')
            ->and($file->exists())->toBe(! $moveFiles);
    })->with([
        'local move into directory' => [true, false, 'photos/2', 'nested\\drafts/..\\report.txt', 'photos/2/nested/report.txt'],
        'S3 storage into directory' => [false, true, 'photos/2', 'nested\\drafts/..\\report.txt', 'photos/2/nested/report.txt'],
        'S3 move at disk root' => [true, true, null, 'custom.txt', 'custom.txt'],
        'local storage at disk root' => [false, false, null, 'custom.txt', 'custom.txt'],
    ]);

    it('does not allow preserved file names to escape the configured `directory()`', function (string $temporaryDisk): void {
        Storage::fake('public');
        Storage::fake('tmp-for-tests');
        Storage::disk('public')->put('photos/1/me.gif', 'GIF89a uploaded by victim');

        $attackerFileName = 'x.y-meta' . str_replace('/', '_', base64_encode('../1/me.gif')) . '-';

        uploadFileThroughLivewireAndSave($this, $attackerFileName, 'GIF89a uploaded by attacker', $temporaryDisk);

        expect(Storage::disk('public')->get('photos/1/me.gif'))
            ->toBe('GIF89a uploaded by victim');

        Storage::disk('public')->assertExists("photos/2/{$attackerFileName}");
    })->with(['local', 's3']);

    it('does not decode a preserved file name to a PHP extension after validation', function (string $temporaryDisk): void {
        Storage::fake('public');
        Storage::fake('tmp-for-tests');

        $attackerFileName = 'x.y-meta' . base64_encode('shell.php') . '-';

        uploadFileThroughLivewireAndSave($this, $attackerFileName, 'GIF89a <?php echo 1;', $temporaryDisk);

        Storage::disk('public')->assertMissing('photos/2/shell.php');
        Storage::disk('public')->assertExists("photos/2/{$attackerFileName}");
    })->with(['local', 's3']);

    it('only stores uploads during `getState()` when the field and its containing schemas are enabled', function (bool $isSchemaDisabled, bool $isParentDisabled, bool $isFieldDisabled) use ($makeTemporaryUploadedFile): void {
        Storage::fake('public');
        Storage::disk('public')->put('uploads/existing.txt', 'Existing document');
        $temporaryFile = $makeTemporaryUploadedFile('new-document.txt', 'New document');

        $field = FileUpload::make('document')
            ->disk('public')
            ->directory('uploads')
            ->multiple()
            ->preserveFilenames()
            ->disabled($isFieldDisabled)
            ->saved();
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->disabled($isSchemaDisabled)
            ->components([
                Field::make('name')->default('Original name'),
                Group::make([$field])->disabled($isParentDisabled)->saved(),
            ])
            ->fill();
        $field->rawState([
            'existing-file' => 'uploads/existing.txt',
            'new-file' => $temporaryFile,
        ]);

        $state = $schema->getState();
        $shouldStore = (! $isSchemaDisabled) && (! $isParentDisabled) && (! $isFieldDisabled);

        if ($shouldStore) {
            Storage::disk('public')->assertExists('uploads/new-document.txt');
            expect($state['document'])->toBe(['uploads/existing.txt', 'uploads/new-document.txt']);
        } else {
            Storage::disk('public')->assertMissing('uploads/new-document.txt');
            expect($state)->toBe($isSchemaDisabled ? [] : ['name' => 'Original name', 'document' => ['uploads/existing.txt']]);
        }

        expect($state['name'] ?? null)->toBe($isSchemaDisabled ? null : 'Original name')
            ->and(Storage::disk('public')->get('uploads/existing.txt'))->toBe('Existing document')
            ->and($temporaryFile->exists())->toBe(! $shouldStore);
    })->with([false, true])->with([false, true])->with([false, true]);

    it('uses `storeAs()` when disks differ between the field and the temp file', function () use ($makeField, $makeTemporaryUploadedFile): void {
        Storage::fake('public');

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('public')
            ->directory('uploads'));

        $temp = $makeTemporaryUploadedFile('hello.txt');
        $path = $field->saveUploadedFile($temp);

        expect($path)->toStartWith('uploads/');
        expect(Storage::disk('public')->exists($path))->toBeTrue();
    });

    it('uses `hashName()` to derive the stored file extension from its MIME type', function () use ($makeField, $makeTemporaryUploadedFile): void {
        Storage::fake('public');

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('public')
            ->directory('uploads'));

        $gifContents = UploadedFile::fake()->image('image.gif')->getContent();
        $file = $makeTemporaryUploadedFile('image.html', $gifContents);
        $path = $field->saveUploadedFile($file);

        expect($file->getMimeType())->toBe('image/gif')
            ->and($file->getClientOriginalExtension())->toBe('html')
            ->and(basename($path))->toBe($file->hashName())
            ->and($path)
            ->toStartWith('uploads/')
            ->toEndWith('.gif')
            ->not->toEndWith('.html')
            ->and(Storage::disk('public')->exists($path))->toBeTrue();
    });

    it('stores the server-detected `mimetype` instead of the temporary storage metadata', function () use ($makeField): void {
        Storage::fake('tmp-for-tests');
        Storage::fake('public');

        $temporaryDiskRoot = Storage::disk('tmp-for-tests')->path('');
        $temporaryDiskAdapter = new LocalFilesystemAdapter(
            $temporaryDiskRoot,
            null,
            LOCK_EX,
            LocalFilesystemAdapter::DISALLOW_LINKS,
            new ExtensionMimeTypeDetector,
        );
        $temporaryDisk = new FilesystemAdapter(
            new Filesystem($temporaryDiskAdapter),
            $temporaryDiskAdapter,
            ['root' => $temporaryDiskRoot],
        );

        Storage::set('tmp-for-tests', $temporaryDisk);

        $pngContents = UploadedFile::fake()->image('image.png')->getContent();
        $temporaryDisk->put('livewire-tmp/image.webp', $pngContents);

        expect($temporaryDisk->mimeType('livewire-tmp/image.webp'))->toBe('image/webp');

        $file = new class('image.webp', 'tmp-for-tests') extends TemporaryUploadedFile
        {
            /** @var array<string, string> */
            public array $storedOptions = [];

            public function storeAs($path, $name = null, $options = [])
            {
                $this->storedOptions = $options;

                return parent::storeAs($path, $name, $options);
            }
        };

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('public')
            ->directory('uploads')
            ->visibility('private'));

        $path = $field->saveUploadedFile($file);

        expect($path)
            ->toStartWith('uploads/')
            ->toEndWith('.png')
            ->and($file->storedOptions)->toBe([
                'disk' => 'public',
                'mimetype' => 'image/png',
            ])
            ->and(Storage::disk('public')->get($path))->toBe($pngContents);
    });

    it('stores the server-detected `mimetype` instead of the temporary storage metadata when moving files', function () use ($makeField): void {
        $temporaryDisk = FakeS3Disk::make();
        config()->set('filesystems.disks.tmp-for-tests', $temporaryDisk->getConfig());
        Storage::set('tmp-for-tests', $temporaryDisk);

        $pngContents = UploadedFile::fake()->image('image.png')->getContent();
        $temporaryFileName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(UploadedFile::fake()->create('image.png'));
        Storage::disk('tmp-for-tests')->put("livewire-tmp/{$temporaryFileName}", $pngContents, ['mimetype' => 'text/html']);

        expect(Storage::disk('tmp-for-tests')->mimeType("livewire-tmp/{$temporaryFileName}"))->toBe('text/html');

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('tmp-for-tests')
            ->directory('uploads')
            ->moveFiles());

        $path = $field->saveUploadedFile(TemporaryUploadedFile::createFromLivewire($temporaryFileName));

        expect(Storage::disk('tmp-for-tests')->get($path))->toBe($pngContents)
            ->and(Storage::disk('tmp-for-tests')->mimeType($path))->toBe('image/png')
            ->and(Storage::disk('tmp-for-tests')->exists("livewire-tmp/{$temporaryFileName}"))->toBeFalse();
    });

    it('persists the file to the configured local disk when visibility is `private`', function () use ($makeField, $makeTemporaryUploadedFile): void {
        Storage::fake('local');

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('local')
            ->directory('uploads')
            ->visibility('private'));

        $temp = $makeTemporaryUploadedFile('private-file.txt');
        $path = $field->saveUploadedFile($temp);

        expect($path)->toStartWith('uploads/');
        expect(Storage::disk('local')->exists($path))->toBeTrue();
    });

    it('persists the file to the configured public disk when visibility is public', function () use ($makeField, $makeTemporaryUploadedFile): void {
        Storage::fake('public');

        $field = $makeField(static fn (FileUpload $field) => $field
            ->disk('public')
            ->directory('uploads')
            ->visibility('public'));

        $temp = $makeTemporaryUploadedFile('public-file.txt');
        $path = $field->saveUploadedFile($temp);

        expect($path)->toStartWith('uploads/');
        expect(Storage::disk('public')->exists($path))->toBeTrue();
    });
});

describe('`saveUploadedFiles()` reordering', function (): void {
    $makeTemporaryUploadedFile = function (string $filename = 'hello.txt', string $content = 'data'): TemporaryUploadedFile {
        Storage::fake('tmp-for-tests');

        $temporaryFileName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(
            UploadedFile::fake()->create($filename),
        );
        Storage::disk('tmp-for-tests')->put("livewire-tmp/{$temporaryFileName}", $content);

        return TemporaryUploadedFile::createFromLivewire($temporaryFileName);
    };

    $makeField = function (): FileUpload {
        Storage::fake('public');

        return FileUpload::make('attachments')
            ->container(Schema::make(Livewire::make())->statePath('data'))
            ->disk('public')
            ->directory('uploads')
            ->multiple()
            ->reorderable();
    };

    it('evaluates a dynamic `reorderable()` condition on every save before applying the callback order', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile('report.txt', 'new report');
        $isReorderable = false;
        $reorderCallbackCount = 0;
        $savedFiles = [];

        $field = $makeField()
            ->preserveFilenames()
            ->reorderable(static function () use (&$isReorderable): bool {
                return $isReorderable;
            })
            ->saveUploadedFileUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file) use (&$savedFiles): ?string {
                $savedFiles[] = $file->getClientOriginalName();

                return $component->saveUploadedFile($file);
            })
            ->reorderUploadedFilesUsing(static function (array $rawState) use (&$reorderCallbackCount): array {
                $reorderCallbackCount++;

                return array_reverse($rawState, preserve_keys: true);
            });

        Storage::disk('public')->put('uploads/existing.txt', 'existing');
        $field->rawState([
            'existing-key' => 'uploads/existing.txt',
            'new-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        expect($field->getRawState())->toBe([
            'existing-key' => 'uploads/existing.txt',
            'new-key' => 'uploads/report.txt',
        ])
            ->and($reorderCallbackCount)->toBe(0)
            ->and($savedFiles)->toBe(['report.txt'])
            ->and($temporaryFile->exists())->toBeFalse()
            ->and(Storage::disk('public')->get('uploads/report.txt'))->toBe('new report');

        $isReorderable = true;
        $field->saveUploadedFiles();

        expect($field->getRawState())->toBe([
            'new-key' => 'uploads/report.txt',
            'existing-key' => 'uploads/existing.txt',
        ])
            ->and($reorderCallbackCount)->toBe(1);

        $isReorderable = false;
        $field->saveUploadedFiles();

        expect($field->getRawState())->toBe([
            'new-key' => 'uploads/report.txt',
            'existing-key' => 'uploads/existing.txt',
        ])
            ->and($reorderCallbackCount)->toBe(1)
            ->and($savedFiles)->toBe(['report.txt']);
    });

    it('passes the saved files to a `reorderUploadedFilesUsing()` callback `$state` parameter', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile();

        $capturedState = null;

        $field = $makeField()
            ->reorderUploadedFilesUsing(static function (array $state) use (&$capturedState): array {
                $capturedState = $state;

                return $state;
            });

        $field->rawState([
            'existing-file-key' => 'uploads/existing.txt',
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        expect($capturedState)->toBeArray();
        expect(array_keys($capturedState))->toBe(['existing-file-key', 'new-file-key']);
        expect($capturedState['existing-file-key'])->toBe('uploads/existing.txt');
        expect($capturedState['new-file-key'])->toBeString()->toStartWith('uploads/');
    });

    it('passes the saved files to a `reorderUploadedFilesUsing()` callback `$rawState` parameter', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile();

        $capturedState = null;

        $field = $makeField()
            ->reorderUploadedFilesUsing(static function (array $rawState) use (&$capturedState): array {
                $capturedState = $rawState;

                return $rawState;
            });

        $field->rawState([
            'existing-file-key' => 'uploads/existing.txt',
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        expect($capturedState)->toBeArray();
        expect(array_keys($capturedState))->toBe(['existing-file-key', 'new-file-key']);
        expect($capturedState['existing-file-key'])->toBe('uploads/existing.txt');
        expect($capturedState['new-file-key'])->toBeString()->toStartWith('uploads/');
    });

    it('does not leave a consumed `TemporaryUploadedFile` in the state when the `reorderUploadedFilesUsing()` callback returns its `$rawState` parameter', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile();

        $field = $makeField()
            ->reorderUploadedFilesUsing(static fn (array $rawState): array => $rawState);

        $field->rawState([
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        $rawState = $field->getRawState();

        expect($rawState)->toBeArray();
        expect($rawState['new-file-key'])->toBeString()->toStartWith('uploads/');
        expect(Storage::disk('public')->exists($rawState['new-file-key']))->toBeTrue();
    });

    it('uses the `reorderUploadedFilesUsing()` callback return value as the new state', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile();

        $field = $makeField()
            ->reorderUploadedFilesUsing(static fn (array $state): array => array_reverse($state, preserve_keys: true));

        $field->rawState([
            'existing-file-key' => 'uploads/existing.txt',
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        $rawState = $field->getRawState();

        expect(array_keys($rawState))->toBe(['new-file-key', 'existing-file-key']);
        expect($rawState['existing-file-key'])->toBe('uploads/existing.txt');
        expect($rawState['new-file-key'])->toBeString()->toStartWith('uploads/');
    });

    it('does not call the `reorderUploadedFilesUsing()` callback when the field is not `reorderable()`', function () use ($makeField, $makeTemporaryUploadedFile): void {
        $temporaryFile = $makeTemporaryUploadedFile();

        $isCallbackCalled = false;

        $field = $makeField()
            ->reorderable(false)
            ->reorderUploadedFilesUsing(static function (array $state) use (&$isCallbackCalled): array {
                $isCallbackCalled = true;

                return $state;
            });

        $field->rawState([
            'new-file-key' => $temporaryFile,
        ]);

        $field->saveUploadedFiles();

        expect($isCallbackCalled)->toBeFalse();
        expect($field->getRawState()['new-file-key'])->toBeString()->toStartWith('uploads/');
    });
});

class TestComponentWithPreservedFilenamesUpload extends Livewire
{
    public bool $shouldPreventFileOverwriting = false;

    /**
     * @var array<string, mixed>
     */
    public array $savedState = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                FileUpload::make('attachments')
                    ->disk('local')
                    ->directory('attachments')
                    ->multiple()
                    ->preserveFilenames()
                    ->preventFileOverwriting($this->shouldPreventFileOverwriting),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->savedState = $this->form->getState();
    }
}

class TestComponentCreatingRecordWithFileUpload extends Livewire
{
    public bool $shouldMoveFilesToRecordDirectory = false;

    public bool $shouldFailToMoveFiles = false;

    public bool $shouldChangeStoredPath = false;

    public string $layout = 'single';

    public ?int $recordKey = null;

    public function form(Schema $form): Schema
    {
        $makeUpload = fn (string $name): FileUpload => FileUpload::make($name)
            ->disk('local')
            ->directory(static fn (?Model $record): string => filled($record) ? "attachments/{$record->getKey()}" : 'attachments')
            ->preserveFilenames()
            ->moveFilesToRecordDirectory($this->shouldMoveFilesToRecordDirectory);

        return $form
            ->components(match ($this->layout) {
                'single' => [$makeUpload('status')],
                'multiple' => [$makeUpload('json')->multiple()],
                'json-repeater' => [Repeater::make('json')->schema([$makeUpload('status')])],
                'singular-relationship' => [Group::make([$makeUpload('bio')])->relationship('profile')],
            })
            ->model(User::class)
            ->statePath('data');
    }

    public function create(): void
    {
        if ($this->shouldFailToMoveFiles) {
            $disk = Storage::disk('local');

            Storage::set('local', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
            {
                public function move($from, $to): bool
                {
                    return false;
                }
            });
        }

        $data = $this->form->getState();

        if ($this->shouldChangeStoredPath) {
            $data['status'] = "local:{$data['status']}";
        }

        $record = User::factory()->create(['status' => 'active', ...$data]);
        $this->recordKey = $record->getKey();

        $this->form->model($record)->saveRelationships();
    }
}
