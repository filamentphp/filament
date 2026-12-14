<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FileUploadImage;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\Section;
use Filament\Upload;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    // A 2 × 3 PNG.
    $this->portrait = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAADAQMAAACDJEzCAAAAA1BMVEUAgACc+aWRAAAAC0lEQVQI12NgAAEAAAYAAWb0yWwAAAAASUVORK5CYII=');
    $this->multipart = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'];
    $this->upload = Upload::make('documents', 1024, static fn (): string => 'member');
    $this->submit = ['component' => 'files', 'method' => 'submit'];
    $this->disk = Storage::fake('local');
});

it('derives direct upload settings from the selected policy and evaluates contextual controls', function (): void {
    config(['filesystems.disks.images' => ['driver' => 's3', 'bucket' => 'private-images']]);
    $this->upload->temporaryStorage('images')->direct();
    $replaced = static fn (): never => throw new RuntimeException('Replaced callback ran.');
    $form = Form::make('files')->schema([
        TextInput::make('mode')->default('profile'),
        FileUpload::make('portrait')->upload(Upload::make('old', 1, $replaced))->upload($this->upload)->layout('avatar')
            ->multiple()->multiple(false)->withFileNames()->withFileNames(false)
            ->appendFiles(false)->removable(Expression::state('mode')->is('profile'))
            ->pasteable(false)->previewable(false)->openable()->downloadable(static fn (Get $get): bool => $get('mode') === 'profile')
            ->placeholder($replaced)->placeholder('Choose portrait')->uploadingMessage(static fn (FileUpload $component): string => $component->getName())
            ->uploadFailedMessage($replaced)->uploadFailedMessage(null)->image(FileUploadImage::make())->image(null),
        FileUpload::make('photos')->upload($this->upload)->maxFiles(3)->multiple()->maxFiles(null)->fetchFileInformation(false)
            ->image(FileUploadImage::make(circle: true, aspectRatio: 1, resizeWidth: 100, resizeHeight: 100, resizeMode: 'cover', upscale: true, viewportWidth: 500, viewportHeight: 300, fillColor: '#fff')),
    ]);
    Panel::make('admin')->path('staff')->pages([Page::make('edit')->schema([$form])])->register();

    $response = $this->get('/staff/edit?record=42&name=A%26B', ['X-Inertia' => 'true'])->assertOk();
    $schema = $response->json('props.page.schema.0.schema');
    $response->assertJsonPath('props.page.methodsUrl', '/staff/edit?name=A%26B&record=42');
    expect($schema[1]['props'])->not->toHaveKey('uploadUrl')->toMatchArray([
        'direct' => true,
        'acceptedMimeTypes' => ['image/jpeg', 'image/png'], 'minBytes' => 1, 'maxBytes' => 1024, 'chunkBytes' => null, 'fetchFileInformation' => true,
        'layout' => 'avatar', 'image' => null, 'multiple' => false, 'maxFiles' => 1, 'withFileNames' => false,
        'appendFiles' => false, 'removable' => true, 'pasteable' => false, 'previewable' => false, 'openable' => true, 'downloadable' => true,
        'placeholder' => 'Choose portrait', 'uploadingMessage' => 'portrait', 'uploadFailedMessage' => null,
    ])->and($schema[1]['expressions'])->toHaveKey('removable')
        ->and($schema[2]['props']['maxFiles'])->toBe(30)
        ->and($schema[2]['props']['fetchFileInformation'])->toBeFalse()
        ->and($schema[2]['props']['image'])->toBe([
            'editor' => false, 'importSvg' => false, 'cropOnly' => false, 'validateOnly' => false, 'orientFromExif' => true, 'circle' => true,
            'aspectRatio' => 1, 'aspectRatioOptions' => [], 'resizeWidth' => 100, 'resizeHeight' => 100,
            'resizeMode' => 'cover', 'upscale' => true, 'viewportWidth' => 500, 'viewportHeight' => 300, 'fillColor' => '#fff',
        ]);
});

it('fills missing multiple uploads with an empty list before `fillUsing()` but preserves explicit `null`', function (): void {
    $form = Form::make('files')->fillUsing(static fn (): array => ['loaded' => null])->schema([
        FileUpload::make('missing')->upload($this->upload)->multiple()->fillUsing(static fn (array $state): array => [...$state, 'first']),
        FileUpload::make('explicit')->upload($this->upload)->default(null)->multiple()->fillUsing(static fn (null $state): array => ['second']),
        FileUpload::make('loaded')->upload($this->upload)->multiple()->fillUsing(static fn (null $state): array => ['third']),
        FileUpload::make('single')->upload($this->upload)->multiple()->multiple(false)->fillUsing(static fn (null $state): string => 'fourth'),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state', [
        'missing' => ['first'], 'explicit' => ['second'], 'loaded' => ['third'], 'single' => 'fourth',
    ]);
});

it('sends sparse accepted types as a list and `mimeTypeMap()` as an object without changing server acceptance', function (): void {
    $upload = Upload::make('documents', 1024, static fn (): string => 'member', [2 => 'image/png', 5 => 'image/jpeg']);
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->mimeTypeMap(['pdf' => 'application/pdf'])->mimeTypeMap(['jfif' => 'image/jpeg'])->upload($upload),
        FileUpload::make('portrait')->upload($upload)->mimeTypeMap(['png' => 'image/png'])->mimeTypeMap([]),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $response = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk();
    $fields = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->props->page->schema[0]->schema;
    expect($fields[0]->props->acceptedMimeTypes)->toBe(['image/png', 'image/jpeg'])
        ->and($fields[0]->props->mimeTypeMap)->toEqual((object) ['jfif' => 'image/jpeg'])
        ->and($fields[1]->props->mimeTypeMap)->toBeInstanceOf(stdClass::class)->toEqual(new stdClass);

    $file = UploadedFile::fake()->createWithContent('photo.jfif', "%PDF-1.7\n")->mimeType('image/jpeg');
    $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertUnprocessable();
});

it('resolves file type, size, count and image settings together from the current form state', function (): void {
    $form = Form::make('files')->schema([
        TextInput::make('kind')->live()->default('documents'),
        Section::make('Attachments')->key('attachments')->schema(static function (Get $get): array {
            $portraits = $get('kind') === 'portraits';

            return [
                FileUpload::make('photos')->multiple()->maxFiles($portraits ? 1 : 3)
                    ->image($portraits ? FileUploadImage::make(aspectRatio: 1, orientFromExif: false) : null)
                    ->upload(Upload::make(
                        'attachments',
                        $portraits ? 128 : 1024,
                        static fn (): string => 'member',
                        $portraits ? ['image/png'] : ['image/png', 'application/pdf'],
                    )),
            ];
        }),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $initial = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.1.schema.0.props');
    expect($initial)->toMatchArray(['acceptedMimeTypes' => ['image/png', 'application/pdf'], 'maxBytes' => 1024, 'maxFiles' => 3, 'image' => null]);
    $changed = $this->postJson('/admin/edit', [
        'component' => 'files', 'method' => 'afterStateUpdated', 'updated' => ['kind'], 'state' => ['kind' => 'portraits'],
    ])->assertOk()->json('schema.1.schema.0.props');
    expect($changed)->toMatchArray(['acceptedMimeTypes' => ['image/png'], 'maxBytes' => 128, 'maxFiles' => 1])
        ->and($changed['image'])->toMatchArray(['aspectRatio' => 1, 'orientFromExif' => false]);

    $upload = fn (string $contents, string $kind) => $this->post('/admin/edit', [
        'form' => 'files', 'component' => 'files.attachments.photos', 'state' => json_encode(compact('kind')),
        'file' => UploadedFile::fake()->createWithContent('file.png', $contents),
    ], $this->multipart);
    $submit = fn (array $photos, string $kind) => $this->postJson('/admin/edit', [...$this->submit, 'state' => compact('kind', 'photos')])->assertOk();
    $square = $upload($this->png, 'portraits')->assertCreated()->json('reference');
    $submit([$square], 'portraits')->assertJsonStructure(['submitted']);
    $rectangle = $upload($this->portrait, 'portraits')->assertCreated()->json('reference');
    $submit([$rectangle], 'portraits')->assertJsonPath('errors.photos', 'The photos field has invalid image dimensions.');
    $submit([$rectangle], 'documents')->assertJsonStructure(['submitted']);
    $second = $upload($this->png, 'documents')->assertCreated()->json('reference');
    $submit([$square, $second], 'portraits')->assertJsonStructure(['errors' => ['photos']]);
    $submit([$square, $second], 'documents')->assertJsonStructure(['submitted']);

    foreach (["%PDF-1.7\n", str_pad($this->png, 129)] as $contents) {
        $upload($contents, 'portraits')->assertUnprocessable();
        $reference = $upload($contents, 'documents')->assertCreated()->json('reference');
        $submit([$reference], 'portraits')->assertJsonStructure(['errors' => ['photos']]);
        $submit([$reference], 'documents')->assertJsonStructure(['submitted']);
    }
});

it('uses `avatar()` to replace the layout, file count and image settings without choosing an upload', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('portrait')->upload($this->upload)->multiple()->maxFiles(4)->layout('grid')->image(FileUploadImage::make(editor: true))->avatar(),
        FileUpload::make('badge')->avatar()->upload($this->upload)->image(FileUploadImage::make(editor: true, circle: true, aspectRatio: 1)),
        FileUpload::make('single_list')->upload($this->upload)->layout('avatar')->multiple()->maxFiles(1),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $fields = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect($fields[0]['props'])->toMatchArray(['layout' => 'avatar', 'multiple' => false, 'maxFiles' => 1, 'maxBytes' => 1024])
        ->and($fields[0]['props']['image'])->toMatchArray([
            'aspectRatio' => 1, 'resizeWidth' => 500, 'resizeHeight' => 500, 'resizeMode' => 'cover', 'upscale' => false, 'editor' => false, 'circle' => false,
        ])->and($fields[1]['props']['image'])->toMatchArray(['editor' => true, 'circle' => true, 'resizeWidth' => null, 'resizeHeight' => null])
        ->and($fields[2]['props'])->toMatchArray(['layout' => 'avatar', 'multiple' => true, 'maxFiles' => 1, 'image' => null]);
});

it('rechecks temporary access even with `validated(false)` and copies only in a successful submit handler', function (): void {
    $this->freezeTime();
    $upload = Upload::make('documents', 1024, static fn (Request $request): ?string => $request->query('owner'), ['image/png']);
    $path = null;
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($upload)->required()->validated(false),
        TextInput::make('title')->required(),
    ])->submitUsing(static function (Context $context, array $data) use (&$path): void {
        $path = $context->upload('files.cover')->store($data['cover']);
    });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.php', $this->png);
    $reference = $this->post('/admin/edit?owner=1', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $request = [...$this->submit, 'state' => ['cover' => $reference, 'title' => 'Cover']];
    $upload->previewUrlUsing(static fn (): never => throw new RuntimeException('Validation generated links.'));

    foreach (['/admin/edit', '/admin/edit?owner=2'] as $url) {
        $this->postJson($url, $request)->assertOk()->assertJsonPath('errors.cover', 'The selected cover is invalid.');
    }
    $this->postJson('/admin/edit?owner=1', [...$this->submit, 'state' => ['cover' => $reference]])->assertOk()->assertJsonStructure(['errors' => ['title']]);
    expect($path)->toBeNull();
    $this->disk->assertDirectoryEmpty('uploads');
    $this->postJson('/admin/edit?owner=1', $request)->assertOk()->assertJsonPath('submitted.state.cover', null);
    expect($path)->toMatch('~^uploads/[a-f0-9]{64}\.png$~')->and($this->disk->get($path))->toBe($this->png);
    $this->disk->assertCount('filament-uploads', 1);

    $this->travel(1)->hour();
    $this->postJson('/admin/edit?owner=1', $request)->assertOk()->assertJsonStructure(['errors' => ['cover']]);
    $this->disk->assertCount('uploads', 1);
});

it('stores paths or durable IDs in order only on submission, not when an action validates the parent', function (bool $named): void {
    $this->disk->put('private/photo.png', $this->png);
    $stored = [];
    $submitted = null;
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->withFileNames($named)
            ->storeFileUsing(static fn (): never => throw new RuntimeException('Replaced handler ran.'))->storeFiles(),
        FileUpload::make('gallery')->upload($this->upload)->multiple()->withFileNames($named)->storeFiles(),
        FileUpload::make('photos')->upload($this->upload)->multiple()->withFileNames($named)->storeFiles()
            ->storeFileUsing(static function (Context $context, string $reference, FileUpload $component) use (&$stored): string {
                expect($component->getName())->toBe('photos');
                $stored[$reference] = $context->upload()->contents($reference);

                return 'id-' . count($stored);
            }),
        FileUpload::make('other')->upload($this->upload)->storeFiles()->storeFileUsing(null),
        FileUpload::make('original')->upload($this->upload)->storeFileUsing(static fn (): string => 'replaced')->storeFiles(false),
        FileUpload::make('empty')->upload($this->upload)->storeFiles(),
        TextInput::make('title')->required(),
        Action::make('preview')->validateParentForm()->action(static fn (array $parentData): array => $parentData),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $upload = fn (string $field, string $contents) => $this->post('/admin/edit', [
        'component' => "files.{$field}", 'file' => UploadedFile::fake()->createWithContent('file.png', $contents),
    ], $this->multipart)->assertCreated()->json('reference');
    $file = static fn (string $reference, string $name): array | string => $named ? compact('reference', 'name') : $reference;
    $cover = $upload('cover', $this->png);
    $gallery = $upload('gallery', $this->portrait);
    $first = $upload('photos', $this->png);
    $second = $upload('photos', $this->portrait);
    $state = [
        'cover' => $file($cover, 'Cover.php'),
        'gallery' => [$file('saved', 'Saved'), $file($gallery, 'Gallery')],
        'photos' => [$file($second, 'Second'), $file('saved', 'Saved'), $file($first, 'First')],
        'other' => $upload('other', $this->png), 'original' => $upload('original', $this->png), 'empty' => null, 'title' => 'Album',
    ];
    $submit = fn (array $values) => $this->postJson('/admin/edit', [...$this->submit, 'state' => $values])->assertOk();
    $forged = [$file('private/photo.png', 'Saved')];
    $submit([...$state, 'gallery' => $forged, 'photos' => $forged])->assertJsonStructure(['errors' => ['gallery', 'photos']]);
    $this->upload->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'saved' ? 'private/photo.png' : null);
    $submit([...$state, 'gallery' => $forged])->assertJsonStructure(['errors' => ['gallery']]);
    $submit([...$state, 'title' => ''])->assertJsonStructure(['errors' => ['title']]);
    $preview = ['form' => 'files', 'component' => 'files.preview', 'method' => 'action'];
    $this->postJson('/admin/edit', $preview + ['state' => [...$state, 'gallery' => (object) []]])->assertOk()->assertJsonStructure(['errors' => ['gallery']]);
    $this->postJson('/admin/edit', $preview + compact('state'))->assertOk()->assertJsonPath('result', $state);
    expect($submitted)->toBeNull()->and($stored)->toBeEmpty();
    $this->disk->assertDirectoryEmpty('uploads');

    $submit($state)->assertJsonStructure(['submitted']);
    $coverPath = $named ? $submitted['cover']['reference'] : $submitted['cover'];
    $galleryPath = $named ? $submitted['gallery'][1]['reference'] : $submitted['gallery'][1];
    expect($stored)->toBe([$second => $this->portrait, $first => $this->png])
        ->and($this->disk->get($coverPath))->toBe($this->png)
        ->and($this->disk->get($galleryPath))->toBe($this->portrait)
        ->and($submitted)->toBe([
            ...$state,
            'cover' => $file($coverPath, 'Cover.php'),
            'gallery' => [$file('private/photo.png', 'Saved'), $file($galleryPath, 'Gallery')],
            'photos' => [$file('id-1', 'Second'), $file('saved', 'Saved'), $file('id-2', 'First')],
        ]);
    $this->disk->assertCount('uploads', 2);
})->with([false, true]);

it('skips storage when the form only validates or the field is omitted', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->storeFiles(),
        FileUpload::make('gallery')->upload($this->upload)->storeFileUsing(static fn (): never => throw new RuntimeException('Unexpected storage.')),
    ]);
    $other = Form::make('other')->schema([
        FileUpload::make('cover')->upload($this->upload)->storeFiles()->submitted(false),
    ])->submitUsing(static function (array $data): void {
        expect($data)->toBeEmpty();
    });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form, $other])])->register();
    $upload = fn (string $component) => $this->post('/admin/edit', [
        'component' => $component, 'file' => UploadedFile::fake()->createWithContent('photo.png', $this->png),
    ], $this->multipart)->assertCreated()->json('reference');
    $state = ['cover' => $upload('files.cover'), 'gallery' => $upload('files.gallery')];
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    $this->postJson('/admin/edit', ['component' => 'other', 'method' => 'submit', 'state' => ['cover' => $upload('other.cover')]])
        ->assertOk()->assertJsonStructure(['submitted']);
    $this->disk->assertDirectoryEmpty('uploads');
});

it('requires a durable string ID from `storeFileUsing()`', function (): void {
    $field = FileUpload::make('cover')->upload($this->upload);
    $form = Form::make('files')->schema([$field])->submitUsing(static fn (): never => throw new RuntimeException('Unexpected submission.'));
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $cover = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->withoutExceptionHandling();

    foreach ([null, 1, '', ' ', $cover, 'stage:ticket'] as $invalid) {
        $field->storeFileUsing(static fn () => $invalid);
        expect(fn () => $this->postJson('/admin/edit', [...$this->submit, 'state' => ['cover' => $cover]]))->toThrow(LogicException::class, 'permanent file ID');
    }
});

it('checks `minBytes` on submission even with `fetchFileInformation(false)`', function (): void {
    $minimum = strlen($this->png) + 1;
    config(['filesystems.disks.receipts' => ['driver' => 's3', 'bucket' => 'expense-files']]);
    $upload = Upload::make('documents', 8 * 1024 * 1024, static fn (): string => 'member', minBytes: $minimum, chunkBytes: 5 * 1024 * 1024)
        ->temporaryStorage('receipts')->direct()
        ->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([FileUpload::make('cover')->upload($upload)->fetchFileInformation(false)]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.minBytes', $minimum)
        ->assertJsonPath('props.page.schema.0.schema.0.props.direct', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.chunkBytes', 5 * 1024 * 1024);

    $request = [...$this->submit, 'state' => ['cover' => 'saved']];
    $this->disk->put('saved.png', $this->png);
    $this->postJson('/admin/edit', ['component' => 'files.cover', 'reference' => 'saved'], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['errors' => ['cover']]);
    $this->disk->put('saved.png', $this->png . 'x');
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['submitted']);
});

it('checks counts, names and distinct references before any file reads and preserves order in the handler', function (): void {
    $lookups = [];
    $this->upload->resolveExistingUsing(static function (string $reference) use (&$lookups): ?string {
        $lookups[] = $reference;

        return in_array($reference, [' first ', '2'], true) ? 'saved.png' : null;
    });
    $this->disk->put('saved.png', $this->png);
    $submitted = null;
    $form = Form::make('files')->schema([
        FileUpload::make('photos')->upload($this->upload)->multiple()->minFiles(1)->maxFiles(2)->withFileNames()
            ->validationMessages(['file' => 'Invalid :attribute.', 'min_files' => 'Minimum :min.', 'max_files' => 'Maximum :max.']),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $first = ['reference' => ' first ', 'name' => 'one.png'];
    $second = ['reference' => '2', 'name' => str_repeat('é', 127) . 'a'];
    $submit = fn (mixed $photos) => $this->postJson('/admin/edit', [...$this->submit, 'state' => compact('photos')])->assertOk();
    $submit([])->assertJsonPath('errors.photos', 'Minimum 1.');
    $submit([$first, $second, $first])->assertJsonPath('errors.photos', 'Maximum 2.');

    foreach ([null, '2', $first, (object) [$first], ['2'], [$first, [...$first, 'name' => 'renamed']], [$first + ['path' => 'x']], [['name' => 'a']], [['reference' => 1, 'name' => 'a']]] as $invalid) {
        $submit($invalid)->assertJsonPath('errors.photos', 'Invalid photos.');
    }

    foreach (['', ' ', 'a/b', 'a\\b', "a\0", "b\n", "c\x7f", str_repeat('é', 128), 1, []] as $name) {
        $submit([$first, [...$second, 'name' => $name]])->assertJsonPath('errors.photos', 'Invalid photos.');
    }
    expect($lookups)->toBe([]);
    $submit([$first, [...$second, 'reference' => 'missing']])->assertJsonPath('errors.photos', 'Invalid photos.');
    expect($lookups)->toBe([' first ', 'missing'])->and($submitted)->toBeNull();
    $submit([$second, $first])->assertJsonPath('submitted.state.photos', []);
    expect($submitted)->toBe(['photos' => [$second, $first]]);
});

it('checks protected and editable references, including nested fields, but skips excluded fields', function (): void {
    $this->disk->put('saved.png', $this->png);
    $allowed = false;
    $this->upload->resolveExistingUsing(static function (string $reference) use (&$allowed): ?string {
        return $reference === 'saved' && $allowed ? 'saved.png' : null;
    });
    $submitted = null;
    $form = Form::make('files')->schema([
        FileUpload::make('previous')->upload($this->upload)->disabled()->submittedWhenDisabled()->default('saved'),
        FileUpload::make('excluded')->upload($this->upload)->hidden()->submittedWhenHidden()->default('missing')->rules(['exclude']),
        FileUpload::make('ignored')->upload($this->upload)->rules(['exclude']),
        Section::make('Gallery')->statePath('gallery')->schema([
            FileUpload::make('photos')->upload($this->upload)->multiple(),
        ]),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $state = ['previous' => 'forged', 'ignored' => 'missing', 'gallery.photos' => ['saved']];
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonStructure(['errors' => ['previous', 'gallery.photos']]);
    $allowed = true;
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['gallery.photos' => (object) []]])->assertOk()->assertJsonStructure(['errors' => ['gallery.photos']]);
    expect($submitted)->toBeNull();
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['previous' => 'saved', 'gallery' => ['photos' => ['saved']]]);
});

it('enables `importSvg` in the editor without accepting SVG uploads', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('logo')->upload($this->upload)->image(FileUploadImage::make(editor: true, importSvg: true)),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.importSvg', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.acceptedMimeTypes', ['image/jpeg', 'image/png']);

    $file = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
    $this->post('/admin/edit', ['component' => 'files.logo', 'file' => $file], $this->multipart)->assertUnprocessable();
    $file = UploadedFile::fake()->createWithContent('logo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.logo', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['logo' => $reference]])->assertOk()->assertJsonStructure(['submitted']);
});

it('checks image headers and the rounded aspect ratio on submission, not the client name or resize settings', function (): void {
    $this->upload->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'cover' ? 'saved.jpg' : null);
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->withFileNames()->image(FileUploadImage::make(editor: true, aspectRatio: 1, aspectRatioOptions: [4 / 3, 16 / 9], resizeWidth: 160)),
        FileUpload::make('thumbnail')->upload($this->upload)->image(FileUploadImage::make(aspectRatio: 1, cropOnly: true)),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $cover = ['name' => 'cover.png', 'reference' => 'cover'];
    $request = [...$this->submit, 'state' => ['cover' => $cover, 'thumbnail' => 'cover']];
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.aspectRatioOptions', [4 / 3, 16 / 9])
        ->assertJsonPath('props.page.schema.0.schema.1.props.image.cropOnly', true)
        ->assertJsonPath('props.page.schema.0.schema.1.props.image.editor', false);

    expect(FileUploadImage::make(editor: true, aspectRatioOptions: [1])->accepts($this->portrait))->toBeTrue();

    foreach ([$this->portrait, "\xff\xd8\xff\xe0\x00\x10JFIF\x00"] as $invalid) {
        $this->disk->put('saved.jpg', $invalid);
        $this->postJson('/admin/edit', $request)->assertOk()
            ->assertJsonPath('errors.cover', 'The cover field has invalid image dimensions.')
            ->assertJsonPath('errors.thumbnail', 'The thumbnail field has invalid image dimensions.');
    }

    $this->disk->put('saved.jpg', $this->png);
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['submitted']);

    // A 5 × 3 JPEG, allowing the crop to round the height from 2.8125 pixels.
    $this->disk->put('saved.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/2wBDAQMDAwQDBAgEBAgQCwkLEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBD/wAARCAADAAUDAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAVAQEBAAAAAAAAAAAAAAAAAAAHCf/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/ADoDFU3/2Q=='));
    $this->postJson('/admin/edit', [...$this->submit, 'state' => compact('cover')])->assertOk()->assertJsonStructure(['submitted']);
});

it('checks required and alternative ratios with `validateOnly` and accepts WebP only when opted in', function (): void {
    $photos = Upload::make('photos', 1024, static fn (): string => 'member', ['image/png', 'image/webp'])
        ->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([
        FileUpload::make('gallery')->upload($photos)->multiple()
            ->image(FileUploadImage::make(aspectRatio: 1, aspectRatioOptions: [4 / 3], fillColor: '', validateOnly: true)),
        FileUpload::make('cover')->upload($this->upload),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.validateOnly', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.fillColor', null)
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.aspectRatioOptions', [4 / 3]);

    // A 4 × 3 WebP.
    $contents = base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoEAAMAAUAmJaQAA3AA/v02aAA=');
    $file = UploadedFile::fake()->createWithContent('photo.webp', $contents);
    $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertUnprocessable();
    $reference = $this->post('/admin/edit', ['component' => 'files.gallery', 'file' => $file], $this->multipart)->assertCreated()->assertJsonPath('mimeType', 'image/webp')->json('reference');
    $request = [...$this->submit, 'state' => ['gallery' => [$reference, 'saved']]];
    $this->disk->put('saved.png', $this->png);
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['submitted']);

    $this->disk->put('saved.png', $this->portrait);
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonPath('errors.gallery', 'The gallery field has invalid image dimensions.');
});

it('enforces inclusive server-only image bounds on new and existing files with or without processing', function (bool $validateOnly): void {
    $this->upload->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([
        FileUpload::make('portrait')->upload($this->upload)->multiple()
            ->image(FileUploadImage::make(validateOnly: $validateOnly, minWidth: 2, maxWidth: 2, minHeight: 3, maxHeight: 3)),
        FileUpload::make('narrow')->upload($this->upload)->image(FileUploadImage::make(validateOnly: $validateOnly, minWidth: 3)),
        FileUpload::make('wide')->upload($this->upload)->image(FileUploadImage::make(validateOnly: $validateOnly, maxWidth: 1)),
        FileUpload::make('short')->upload($this->upload)->image(FileUploadImage::make(validateOnly: $validateOnly, minHeight: 4)),
        FileUpload::make('tall')->upload($this->upload)->image(FileUploadImage::make(validateOnly: $validateOnly, maxHeight: 2)),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $image = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props.image');
    expect($image)->not->toHaveKeys(['minWidth', 'maxWidth', 'minHeight', 'maxHeight']);

    $this->disk->put('saved.png', $this->portrait);
    $file = UploadedFile::fake()->createWithContent('portrait.png', $this->portrait);
    $reference = $this->post('/admin/edit', ['component' => 'files.portrait', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['portrait' => [$reference, 'saved']]])->assertOk()->assertJsonStructure(['submitted']);

    $temporary = [];

    foreach (['narrow', 'wide', 'short', 'tall'] as $field) {
        $temporary[$field] = $this->post('/admin/edit', ['component' => "files.{$field}", 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    }

    foreach ([$temporary, array_fill_keys(array_keys($temporary), 'saved')] as $state) {
        $response = $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk();

        foreach (array_keys($state) as $field) {
            $response->assertJsonPath("errors.{$field}", "The {$field} field has invalid image dimensions.");
        }
    }
})->with([false, true]);

it('moves only the authorized temporary file after a successful copy and never deletes existing files', function (): void {
    config(['filesystems.disks.archive.driver' => 'local']);
    $archive = Storage::fake('archive');
    $archive->put('saved.png', $this->png);
    $upload = $this->upload->storage('archive')->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'saved' ? 'saved.png' : null);
    $paths = [];
    $form = Form::make('files')->schema([FileUpload::make('cover')->upload($upload)->required()])
        ->submitUsing(static function (Context $context, array $data) use (&$paths): void {
            $paths[] = $context->upload('files.cover')->move($data['cover']);
        });
    Panel::make('admin')->pages([Page::make('edit')->schema([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $request = [...$this->submit, 'state' => ['cover' => $reference]];

    $failure = Mockery::mock(Filesystem::class);
    $failure->expects('exists')->andReturnFalse();
    $failure->expects('put')->andReturnFalse();
    Storage::set('archive', $failure);
    $this->postJson('/admin/edit', $request)->assertServerError();
    $this->disk->assertCount('filament-uploads', 1);
    Storage::set('archive', $archive);

    $deleteFailure = Mockery::mock($this->disk);
    $deleteFailure->expects('delete')->andReturnFalse();
    Storage::set('local', $deleteFailure);
    $this->postJson('/admin/edit', $request)->assertServerError();
    expect($paths)->toBeEmpty();
    $archive->assertCount('uploads', 1);
    $this->disk->assertCount('filament-uploads', 1);
    Storage::set('local', $this->disk);

    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['submitted']);
    $archive->assertCount('uploads', 2);
    $this->disk->assertDirectoryEmpty('filament-uploads');
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['errors' => ['cover']]);
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['cover' => 'saved']])->assertOk()->assertJsonStructure(['submitted']);
    expect($paths)->toHaveCount(2)->and($archive->get($paths[0]))->toBe($this->png)->and($paths[1])->toBe('saved.png');
    $archive->assertExists('saved.png');
});

it('rejects invalid settings, missing policies and incompatible types at panel registration', function (): void {
    $documents = Upload::make('mixed', 100, static fn (): never => throw new RuntimeException('Scope ran at registration.'), ['image/png', 'text/plain']);
    $jpeg = Upload::make('jpeg', 100, static fn (): string => 'member', ['image/jpeg']);
    $field = FileUpload::make('photo')->upload($this->upload);

    foreach ([
        FileUpload::make('photo'),
        (clone $field)->upload(null),
        (clone $field)->minFiles(-1),
        (clone $field)->maxFiles(2),
        (clone $field)->multiple()->maxFiles(0),
        (clone $field)->multiple()->maxFiles(2)->minFiles(3),
        (clone $field)->maxParallelUploads(0),
        (clone $field)->layout('unknown'),
        (clone $field)->layout('avatar')->multiple(),
        (clone $field)->multiple()->maxFiles(2)->layout('avatar'),
        (clone $field)->mimeTypeMap(['image/png']),
        (clone $field)->mimeTypeMap(['' => 'image/png']),
        (clone $field)->mimeTypeMap(['.png' => 'image/png']),
        (clone $field)->mimeTypeMap(['PNG' => 'image/png']),
        (clone $field)->mimeTypeMap(['png' => 'application/pdf']),
        (clone $field)->mimeTypeMap(['jpeg' => 'image/jpeg'])->upload($documents),
        (clone $field)->upload($documents)->avatar(),
        (clone $field)->upload($documents)->image(FileUploadImage::make()),
        (clone $field)->image(FileUploadImage::make(aspectRatio: INF)),
        (clone $field)->image(FileUploadImage::make(aspectRatio: 0)),
        (clone $field)->image(FileUploadImage::make(importSvg: true)),
        (clone $field)->upload($jpeg)->image(FileUploadImage::make(editor: true, importSvg: true)),
        (clone $field)->image(FileUploadImage::make(cropOnly: true)),
        (clone $field)->image(FileUploadImage::make(editor: true, aspectRatio: 1, cropOnly: true)),
        (clone $field)->image(FileUploadImage::make(circle: true)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, editor: true)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, aspectRatio: 1, cropOnly: true)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, aspectRatio: 1, circle: true)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, importSvg: true)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, resizeWidth: 100)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, resizeHeight: 100)),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, fillColor: '#fff')),
        (clone $field)->image(FileUploadImage::make(validateOnly: true, aspectRatioOptions: [1])),
        (clone $field)->image(FileUploadImage::make(aspectRatioOptions: [1])),
        (clone $field)->image(FileUploadImage::make(editor: true, circle: true, aspectRatio: 1, aspectRatioOptions: [1])),
        (clone $field)->image(FileUploadImage::make(editor: true, aspectRatioOptions: [1, 0])),
        (clone $field)->image(FileUploadImage::make(editor: true, aspectRatioOptions: [INF])),
        (clone $field)->image(FileUploadImage::make(editor: true, aspectRatioOptions: ['1'])),
        (clone $field)->image(FileUploadImage::make(editor: true, aspectRatioOptions: ['square' => 1])),
        (clone $field)->image(FileUploadImage::make(resizeWidth: -1)),
        (clone $field)->image(FileUploadImage::make(viewportHeight: 0)),
        (clone $field)->image(FileUploadImage::make(resizeMode: 'unknown')),
        (clone $field)->image(FileUploadImage::make(minWidth: 0)),
        (clone $field)->image(FileUploadImage::make(maxWidth: -1)),
        (clone $field)->image(FileUploadImage::make(minHeight: -1)),
        (clone $field)->image(FileUploadImage::make(maxHeight: 0)),
        (clone $field)->image(FileUploadImage::make(minWidth: 2, maxWidth: 1)),
        (clone $field)->image(FileUploadImage::make(minHeight: 2, maxHeight: 1)),
    ] as $invalid) {
        $page = Page::make('edit')->schema([Form::make('files')->schema([$invalid])]);
        expect(fn () => Panel::make('admin')->pages([$page])->register())->toThrow(LogicException::class);
    }

    Panel::make('admin')->pages([Page::make('edit')->schema([Form::make('files')->schema([$field])])])->register();
});
