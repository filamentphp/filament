<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Upload;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    // A 2 × 3 PNG.
    $this->portrait = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAADAQMAAACDJEzCAAAAA1BMVEUAgACc+aWRAAAAC0lEQVQI12NgAAEAAAYAAWb0yWwAAAAASUVORK5CYII=');
    $this->multipart = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'];
    $this->upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->maxSize(1)->directory('uploads');
    $this->submit = ['component' => 'files', 'method' => 'submit'];
    $this->disk = Storage::fake('local');
});

it('derives direct upload settings from the selected policy and evaluates contextual controls', function (): void {
    config(['filesystems.disks.images' => ['driver' => 's3', 'bucket' => 'private-images']]);
    $this->upload->temporaryDisk('images')->direct();
    $replaced = static fn (): never => throw new RuntimeException('Replaced callback ran.');
    $form = Form::make('files')->schema([
        TextInput::make('mode')->default('profile'),
        FileUpload::make('portrait')->upload(Upload::make('old')->scopeUsing($replaced))->upload($this->upload)->panelLayout('grid')
            ->multiple()->multiple(false)->withFileNames()->withFileNames(false)
            ->deletable(Expression::state('mode')->is('profile'))
            ->pasteable(false)->previewable(false)->openable()->downloadable(static fn (Get $get): bool => $get('mode') === 'profile')
            ->placeholder($replaced)->placeholder('Choose portrait')->uploadingMessage(static fn (FileUpload $component): string => $component->getName())
            ->uploadFailedMessage($replaced)->uploadFailedMessage(null)->imageEditor()->imageEditor(false),
        FileUpload::make('photos')->upload($this->upload)->maxFiles(3)->multiple()->maxFiles(null)->fetchFileInformation(false)
            ->circleCropper()->imageAspectRatio('1:1')->automaticallyCropImagesToAspectRatio()
            ->automaticallyResizeImagesToWidth(100)->automaticallyResizeImagesToHeight(100)->automaticallyResizeImagesMode('cover')
            ->automaticallyUpscaleImagesWhenResizing()->imageEditorEmptyFillColor('#fff'),
    ]);
    Panel::make('admin')->path('staff')->pages([Page::make('edit')->content([$form])])->register();

    $response = $this->get('/staff/edit?record=42&name=A%26B', ['X-Inertia' => 'true'])->assertOk();
    $schema = $response->json('props.page.schema.0.schema');
    $response->assertJsonPath('props.page.methodsUrl', '/staff/edit?name=A%26B&record=42');
    expect($schema[1]['props'])->not->toHaveKey('uploadUrl')->not->toHaveKeys(['appendFiles', 'removable', 'layout'])->toMatchArray([
        'direct' => true,
        'acceptedFileTypes' => ['image/jpeg', 'image/png'], 'minSize' => null, 'maxSize' => 1, 'chunkSize' => null, 'fetchFileInformation' => true,
        'panelLayout' => 'grid', 'avatar' => false, 'image' => null, 'multiple' => false, 'maxFiles' => 1, 'withFileNames' => false,
        'deletable' => true, 'pasteable' => false, 'previewable' => false, 'openable' => true, 'downloadable' => true,
        'placeholder' => 'Choose portrait', 'uploadingMessage' => 'portrait', 'uploadFailedMessage' => 'Upload failed.',
    ])->and($schema[1]['expressions'])->toHaveKey('deletable')
        ->and($schema[2]['props']['maxFiles'])->toBe(30)
        ->and($schema[2]['props']['fetchFileInformation'])->toBeFalse()
        ->and($schema[2]['props']['image'])->toBe([
            'imageEditor' => false, 'circleCropper' => true, 'editableSvgs' => false, 'orientImagesFromExif' => true,
            'imageAspectRatio' => 1, 'automaticallyCropImagesToAspectRatio' => true, 'automaticallyOpenImageEditorForAspectRatio' => false,
            'imageEditorAspectRatioOptions' => [], 'automaticallyResizeImagesMode' => 'cover', 'automaticallyResizeImagesToWidth' => 100,
            'automaticallyResizeImagesToHeight' => 100, 'automaticallyUpscaleImagesWhenResizing' => true,
            'imageEditorEmptyFillColor' => '#fff',
        ]);
});

it('fills missing multiple uploads with an empty list before `fillUsing()` but preserves explicit `null`', function (): void {
    $form = Form::make('files')->fillUsing(static fn (): array => ['loaded' => null])->schema([
        FileUpload::make('missing')->upload($this->upload)->multiple()->fillUsing(static fn (array $state): array => [...$state, 'first']),
        FileUpload::make('explicit')->upload($this->upload)->default(null)->multiple()->fillUsing(static fn (null $state): array => ['second']),
        FileUpload::make('loaded')->upload($this->upload)->multiple()->fillUsing(static fn (null $state): array => ['third']),
        FileUpload::make('single')->upload($this->upload)->multiple()->multiple(false)->fillUsing(static fn (null $state): string => 'fourth'),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state', [
        'missing' => ['first'], 'explicit' => ['second'], 'loaded' => ['third'], 'single' => 'fourth',
    ]);
});

it('sends sparse accepted types as a list and `mimeTypeMap()` as an object without changing server acceptance', function (): void {
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes([2 => 'image/png', 5 => 'image/jpeg'])->maxSize(1);
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->mimeTypeMap(['pdf' => 'application/pdf'])->mimeTypeMap(['jfif' => 'image/jpeg'])->upload($upload),
        FileUpload::make('portrait')->upload($upload)->mimeTypeMap(['png' => 'image/png'])->mimeTypeMap([]),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $response = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk();
    $fields = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->props->page->schema[0]->schema;
    expect($fields[0]->props->acceptedFileTypes)->toBe(['image/png', 'image/jpeg'])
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
                    ->imageAspectRatio($portraits ? '1:1' : null)->automaticallyCropImagesToAspectRatio($portraits)->orientImagesFromExif(! $portraits)
                    ->upload(Upload::make('attachments')->scopeUsing(static fn (): string => 'member')
                        ->maxSize($portraits ? 1 : 2)
                        ->acceptedFileTypes($portraits ? ['image/png'] : ['image/png', 'application/pdf'])),
            ];
        }),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $initial = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.1.schema.0.props');
    expect($initial)->toMatchArray(['acceptedFileTypes' => ['image/png', 'application/pdf'], 'maxSize' => 2, 'maxFiles' => 3, 'image' => null]);
    $changed = $this->postJson('/admin/edit', [
        'component' => 'files', 'method' => 'afterStateUpdated', 'updated' => ['kind'], 'state' => ['kind' => 'portraits'],
    ])->assertOk()->json('schema.1.schema.0.props');
    expect($changed)->toMatchArray(['acceptedFileTypes' => ['image/png'], 'maxSize' => 1, 'maxFiles' => 1])
        ->and($changed['image'])->toMatchArray(['imageAspectRatio' => 1, 'automaticallyCropImagesToAspectRatio' => true, 'orientImagesFromExif' => false]);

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

    foreach (["%PDF-1.7\n", str_pad($this->png, 1025)] as $contents) {
        $upload($contents, 'portraits')->assertUnprocessable();
        $reference = $upload($contents, 'documents')->assertCreated()->json('reference');
        $submit([$reference], 'portraits')->assertJsonStructure(['errors' => ['photos']]);
        $submit([$reference], 'documents')->assertJsonStructure(['submitted']);
    }
});

it('uses `avatar()` to set the avatar flag, file count, image types and image settings without choosing an upload', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('portrait')->upload($this->upload)->multiple()->maxFiles(4)->imageEditor()->avatar(),
        FileUpload::make('badge')->avatar()->upload($this->upload)->imageEditor()->circleCropper()
            ->automaticallyResizeImagesToWidth(null)->automaticallyResizeImagesToHeight(null),
        FileUpload::make('single_list')->upload($this->upload)->panelLayout('grid')->multiple()->maxFiles(1),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $fields = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect($fields[0]['props'])->toMatchArray([
        'avatar' => true, 'panelLayout' => null, 'multiple' => false, 'maxFiles' => 1, 'maxSize' => 1,
        'acceptedFileTypes' => ['image/jpeg', 'image/png', 'image/webp'],
    ])->and($fields[0]['props']['image'])->toMatchArray([
        'imageAspectRatio' => 1, 'automaticallyCropImagesToAspectRatio' => true, 'automaticallyResizeImagesToWidth' => 500, 'automaticallyResizeImagesToHeight' => 500,
        'automaticallyResizeImagesMode' => 'cover', 'automaticallyUpscaleImagesWhenResizing' => false, 'imageEditor' => true, 'circleCropper' => false,
    ])->and($fields[1]['props']['image'])->toMatchArray([
        'imageEditor' => true, 'circleCropper' => true, 'automaticallyResizeImagesToWidth' => null, 'automaticallyResizeImagesToHeight' => null,
    ])->and($fields[2]['props'])->toMatchArray([
        'avatar' => false, 'panelLayout' => 'grid', 'multiple' => true, 'maxFiles' => 1, 'image' => null, 'acceptedFileTypes' => ['image/jpeg', 'image/png'],
    ]);
});

it('rechecks temporary access even with `validated(false)` and copies only in a successful submit handler', function (): void {
    $this->freezeTime();
    $upload = Upload::make('documents')->scopeUsing(static fn (Request $request): ?string => $request->query('owner'))
        ->acceptedFileTypes(['image/png'])->maxSize(1)->directory('uploads');
    $path = null;
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($upload)->required()->validated(false)->storeFiles(false),
        TextInput::make('title')->required(),
    ])->submitUsing(static function (Context $context, array $data) use (&$path): void {
        $path = $context->upload('files.cover')->store($data['cover']);
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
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
        FileUpload::make('cover')->upload($this->upload)->withFileNames($named)->moveFiles()
            ->saveUploadedFileUsing(static fn (): never => throw new RuntimeException('Replaced handler ran.'))->saveUploadedFileUsing(null),
        FileUpload::make('gallery')->upload($this->upload)->multiple()->withFileNames($named)->storeFiles(false)->storeFiles(),
        FileUpload::make('photos')->upload($this->upload)->multiple()->withFileNames($named)
            ->saveUploadedFileUsing(static function (Context $context, string $reference, FileUpload $component) use (&$stored): string {
                expect($component->getName())->toBe('photos');
                $stored[$reference] = $context->upload()->contents($reference);

                return 'id-' . count($stored);
            }),
        FileUpload::make('other')->upload($this->upload)->saveUploadedFileUsing(null),
        FileUpload::make('original')->upload($this->upload)->saveUploadedFileUsing(static fn (): string => 'replaced')->storeFiles(false),
        FileUpload::make('empty')->upload($this->upload)->storeFiles(),
        TextInput::make('title')->required(),
        Action::make('preview')->validateParentForm()->action(static fn (array $parentData): array => $parentData),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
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
        ->and($this->disk->get($submitted['other']))->toBe($this->png)
        ->and($submitted)->toBe([
            ...$state,
            'cover' => $file($coverPath, 'Cover.php'),
            'gallery' => [$file('saved', 'Saved'), $file($galleryPath, 'Gallery')],
            'photos' => [$file('id-1', 'Second'), $file('saved', 'Saved'), $file('id-2', 'First')],
            'other' => $submitted['other'],
        ]);
    $this->disk->assertCount('uploads', 3);
})->with([false, true]);

it('skips storage when the form only validates or the field is omitted', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->storeFiles(),
        FileUpload::make('gallery')->upload($this->upload)->saveUploadedFileUsing(static fn (): never => throw new RuntimeException('Unexpected storage.')),
    ]);
    $other = Form::make('other')->schema([
        FileUpload::make('cover')->upload($this->upload)->storeFiles()->submitted(false),
    ])->submitUsing(static function (array $data): void {
        expect($data)->toBeEmpty();
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form, $other])])->register();
    $upload = fn (string $component) => $this->post('/admin/edit', [
        'component' => $component, 'file' => UploadedFile::fake()->createWithContent('photo.png', $this->png),
    ], $this->multipart)->assertCreated()->json('reference');
    $state = ['cover' => $upload('files.cover'), 'gallery' => $upload('files.gallery')];
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    $this->postJson('/admin/edit', ['component' => 'other', 'method' => 'submit', 'state' => ['cover' => $upload('other.cover')]])
        ->assertOk()->assertJsonStructure(['submitted']);
    $this->disk->assertDirectoryEmpty('uploads');
});

it('requires a durable string ID from `saveUploadedFileUsing()`', function (): void {
    $field = FileUpload::make('cover')->upload($this->upload);
    $form = Form::make('files')->schema([$field])->submitUsing(static fn (): never => throw new RuntimeException('Unexpected submission.'));
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $cover = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->withoutExceptionHandling();

    foreach ([null, 1, '', ' ', $cover, 'stage:ticket'] as $invalid) {
        $field->saveUploadedFileUsing(static fn () => $invalid);
        expect(fn () => $this->postJson('/admin/edit', [...$this->submit, 'state' => ['cover' => $cover]]))->toThrow(LogicException::class, 'permanent file ID');
    }
});

it('checks `minSize()` on submission even with `fetchFileInformation(false)`', function (): void {
    config(['filesystems.disks.receipts' => ['driver' => 's3', 'bucket' => 'expense-files']]);
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->maxSize(8 * 1024)->minSize(1)->chunkSize(5 * 1024)
        ->temporaryDisk('receipts')->direct()
        ->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([FileUpload::make('cover')->upload($upload)->fetchFileInformation(false)]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.minSize', 1)
        ->assertJsonPath('props.page.schema.0.schema.0.props.direct', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.chunkSize', 5 * 1024);

    $request = [...$this->submit, 'state' => ['cover' => 'saved']];
    $this->disk->put('saved.png', str_pad($this->png, 1023));
    $this->postJson('/admin/edit', ['component' => 'files.cover', 'reference' => 'saved'], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['errors' => ['cover']]);
    $this->disk->put('saved.png', str_pad($this->png, 1024));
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
        FileUpload::make('photos')->upload($this->upload)->multiple()->minFiles(1)->maxFiles(2)->withFileNames()->storeFiles(false)
            ->validationMessages(['file' => 'Invalid :attribute.', 'min' => 'Minimum :min.', 'max' => 'Maximum :max.']),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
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

it('shows and submits files the form fills without a policy, in any repeater item, but denies other paths', function (): void {
    foreach (['covers/a.png', 'rows/b.png', 'rows/c.png', 'secret.png'] as $path) {
        $this->disk->put($path, $this->png);
    }
    $submitted = null;
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload),
        Repeater::make('rows')->schema([FileUpload::make('photo')->upload($this->upload)]),
    ])->fillUsing(static fn (): array => ['cover' => 'covers/a.png', 'rows' => [['photo' => 'rows/b.png'], ['photo' => 'rows/c.png']]])
        ->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $metadata = fn (string $component, string $reference, array $state = []) => $this->postJson('/admin/edit', ['component' => $component, 'reference' => $reference, 'state' => (object) $state], ['X-Filament-Upload' => 'metadata']);

    $metadata('files.cover', 'covers/a.png')->assertOk()->assertJsonPath('reference', 'covers/a.png')->assertJsonPath('mimeType', 'image/png');
    $metadata('files.cover', 'secret.png')->assertNotFound();
    // Items are matched in any order: a value filled in one item may move to another.
    $metadata('files.rows.moved.photo', 'rows/c.png', ['rows' => ['moved']])->assertOk();
    $metadata('files.cover', 'rows/c.png')->assertNotFound();

    $state = ['cover' => 'covers/a.png', 'rows' => ['moved', 'added'], 'rows.moved.photo' => 'rows/c.png', 'rows.added.photo' => 'secret.png'];
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()
        ->assertJsonStructure(['errors' => ['rows.added.photo']])->assertJsonMissingPath('errors.cover')->assertJsonMissingPath('errors.rows.moved.photo');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => [...$state, 'rows' => ['moved'], 'rows.added.photo' => null]])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['cover' => 'covers/a.png', 'rows' => [['photo' => 'rows/c.png']]]);
});

it('trusts constant defaults, including lists and custom upload fields, in items the browser adds, but nothing an action modal fills from its arguments', function (): void {
    $this->disk->put('secret.png', $this->png);
    $this->disk->put('defaults/a.png', $this->png);
    $form = Form::make('files')->schema([
        Repeater::make('rows')->schema([
            FileUpload::make('photos')->upload($this->upload)->multiple()->default(['defaults/a.png']),
            TextInput::make('attachment')->upload($this->upload)->default('defaults/a.png'),
        ]),
    ])->submitUsing(static fn (): null => null);
    $action = Action::make('avatar')->schema([FileUpload::make('avatar')->upload($this->upload)])
        ->fillForm(static fn (array $arguments): array => ['avatar' => $arguments['path']])
        ->action(static fn (array $data): array => $data);
    Panel::make('admin')->pages([Page::make('edit')->content([$form, $action])])->register();

    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['rows' => ['added'], 'rows.added.photos' => ['defaults/a.png']]])->assertOk()->assertJsonMissingPath('errors');
    // A custom upload field trusts its constant default too.
    $this->postJson('/admin/edit', ['component' => 'files.rows.added.attachment', 'reference' => 'defaults/a.png', 'state' => ['rows' => ['added']]], ['X-Filament-Upload' => 'metadata'])->assertOk();
    $this->postJson('/admin/edit', ['component' => 'files.rows.added.attachment', 'reference' => 'secret.png', 'state' => ['rows' => ['added']]], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['rows' => ['added'], 'rows.added.photos' => ['secret.png']]])->assertOk()->assertJsonStructure(['errors' => ['rows.added.photos']]);
    $this->postJson('/admin/edit', [
        'component' => 'avatar', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['path' => 'secret.png'], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['avatar' => 'secret.png'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonStructure(['result' => ['errors' => ['avatar']]]);
});

it('accepts a filled `saveUploadedFileUsing()` ID without reading a disk file of that name', function (): void {
    // A readable image named like the ID: previewing it would show the wrong file.
    $this->disk->put('42', $this->png);
    $submitted = null;
    $form = Form::make('files')->schema([
        FileUpload::make('avatar')->upload($this->upload)->saveUploadedFileUsing(static fn (): string => '43'),
    ])->fillUsing(static fn (): array => ['avatar' => '42'])
        ->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();

    $this->postJson('/admin/edit', ['component' => 'files.avatar', 'reference' => '42'], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['avatar' => '42']])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['avatar' => '42']);
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['avatar' => '41']])->assertOk()->assertJsonStructure(['errors' => ['avatar']]);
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
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $state = ['previous' => 'forged', 'ignored' => 'missing', 'gallery.photos' => ['saved']];
    // The protected field keeps its filled default, which needs no policy.
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonStructure(['errors' => ['gallery.photos']])->assertJsonMissingPath('errors.previous');
    $allowed = true;
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['gallery.photos' => (object) []]])->assertOk()->assertJsonStructure(['errors' => ['gallery.photos']]);
    expect($submitted)->toBeNull();
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['previous' => 'saved', 'gallery' => ['photos' => ['saved']]]);
});

it('enables `editableSvgs()` in the editor without accepting SVG uploads', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('logo')->upload($this->upload)->imageEditor()->editableSvgs(),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.editableSvgs', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.acceptedFileTypes', ['image/jpeg', 'image/png']);

    $file = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
    $this->post('/admin/edit', ['component' => 'files.logo', 'file' => $file], $this->multipart)->assertUnprocessable();
    $file = UploadedFile::fake()->createWithContent('logo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.logo', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['logo' => $reference]])->assertOk()->assertJsonStructure(['submitted']);
});

it('checks image headers and the rounded aspect ratio on submission, not the client name or resize settings', function (): void {
    $this->upload->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'cover' ? 'saved.jpg' : null);
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->withFileNames()
            ->imageEditor()->imageAspectRatio(['1:1', '4:3', '16:9'])->imageEditorAspectRatioOptions(['4:3', '16:9'])->automaticallyResizeImagesToWidth(160),
        FileUpload::make('thumbnail')->upload($this->upload)->imageAspectRatio('1:1')->automaticallyOpenImageEditorForAspectRatio(),
        FileUpload::make('free')->upload($this->upload)->imageEditor()->imageEditorAspectRatioOptions(['1:1']),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $cover = ['name' => 'cover.png', 'reference' => 'cover'];
    $request = [...$this->submit, 'state' => ['cover' => $cover, 'thumbnail' => 'cover', 'free' => 'cover']];
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image.imageEditorAspectRatioOptions', [4 / 3, 16 / 9])
        ->assertJsonPath('props.page.schema.0.schema.1.props.image.automaticallyOpenImageEditorForAspectRatio', true)
        ->assertJsonPath('props.page.schema.0.schema.1.props.image.imageEditor', false);

    foreach ([$this->portrait, "\xff\xd8\xff\xe0\x00\x10JFIF\x00"] as $invalid) {
        $this->disk->put('saved.jpg', $invalid);
        $this->postJson('/admin/edit', $request)->assertOk()
            ->assertJsonPath('errors.cover', 'The cover field has invalid image dimensions.')
            ->assertJsonPath('errors.thumbnail', 'The thumbnail field has invalid image dimensions.')
            ->assertJsonMissingPath('errors.free');
    }

    $this->disk->put('saved.jpg', $this->png);
    $this->postJson('/admin/edit', $request)->assertOk()->assertJsonStructure(['submitted']);

    // A 5 × 3 JPEG, allowing the crop to round the height from 2.8125 pixels.
    $this->disk->put('saved.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/2wBDAQMDAwQDBAgEBAgQCwkLEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBD/wAARCAADAAUDAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAVAQEBAAAAAAAAAAAAAAAAAAAHCf/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/ADoDFU3/2Q=='));
    $this->postJson('/admin/edit', [...$this->submit, 'state' => compact('cover')])->assertOk()->assertJsonStructure(['submitted']);
});

it('only validates any of several `imageAspectRatio()` ratios without browser processing and accepts WebP only when opted in', function (): void {
    $photos = Upload::make('photos')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/png', 'image/webp'])->maxSize(1)
        ->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([
        FileUpload::make('gallery')->upload($photos)->multiple()->imageAspectRatio(['1:1', '4:3']),
        FileUpload::make('cover')->upload($this->upload),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.image', null);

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

it('enforces inclusive `Rule::dimensions()` and `dimensions:` string bounds on the checked bytes of new and existing files with or without processing', function (bool $processing): void {
    $this->upload->resolveExistingUsing(static fn (): string => 'saved.png');
    $form = Form::make('files')->schema([
        FileUpload::make('portrait')->upload($this->upload)->multiple()->imageEditor($processing)
            ->rules(['dimensions:min_width=2,max_width=2,min_height=3,max_height=3']),
        FileUpload::make('narrow')->upload($this->upload)->imageEditor($processing)->rules([Rule::dimensions()->minWidth(3)]),
        FileUpload::make('wide')->upload($this->upload)->imageEditor($processing)->rules([Rule::dimensions()->maxWidth(1)]),
        FileUpload::make('short')->upload($this->upload)->imageEditor($processing)->rules([Rule::dimensions()->minHeight(4)]),
        FileUpload::make('tall')->upload($this->upload)->imageEditor($processing)->rules([Rule::dimensions()->maxHeight(2)]),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $image = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props.image');
    expect($image ?? [])->not->toHaveKeys(['minWidth', 'maxWidth', 'minHeight', 'maxHeight']);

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
    $upload = $this->upload->disk('archive')->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'saved' ? 'saved.png' : null);
    $paths = [];
    $form = Form::make('files')->schema([FileUpload::make('cover')->upload($upload)->required()->storeFiles(false)])
        ->submitUsing(static function (Context $context, array $data) use (&$paths): void {
            $paths[] = $context->upload('files.cover')->move($data['cover']);
        });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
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

it('rejects invalid settings and incompatible types at panel registration', function (): void {
    $documents = Upload::make('mixed')->scopeUsing(static fn (): never => throw new RuntimeException('Scope ran at registration.'))
        ->acceptedFileTypes(['image/png', 'text/plain']);
    $jpeg = Upload::make('jpeg')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/jpeg']);
    $field = FileUpload::make('photo')->upload($this->upload);

    foreach ([
        (clone $field)->minFiles(-1),
        (clone $field)->maxFiles(2),
        (clone $field)->multiple()->maxFiles(0),
        (clone $field)->multiple()->maxFiles(2)->minFiles(3),
        (clone $field)->maxParallelUploads(0),
        (clone $field)->panelLayout('unknown'),
        (clone $field)->panelLayout('avatar'),
        (clone $field)->avatar()->multiple()->maxFiles(2),
        (clone $field)->mimeTypeMap(['image/png']),
        (clone $field)->mimeTypeMap(['' => 'image/png']),
        (clone $field)->mimeTypeMap(['.png' => 'image/png']),
        (clone $field)->mimeTypeMap(['PNG' => 'image/png']),
        (clone $field)->mimeTypeMap(['png' => 'application/pdf']),
        (clone $field)->mimeTypeMap(['jpeg' => 'image/jpeg'])->upload($documents),
        (clone $field)->avatar()->acceptedFileTypes(['image/png', 'text/plain']),
        (clone $field)->upload($documents)->imageEditor(),
        (clone $field)->upload($documents)->automaticallyResizeImagesToWidth(100),
        (clone $field)->imageAspectRatio('INF:1'),
        (clone $field)->imageAspectRatio('0:1'),
        (clone $field)->imageAspectRatio('1'),
        (clone $field)->imageAspectRatio(['1:1', 'square']),
        (clone $field)->editableSvgs(),
        (clone $field)->upload($jpeg)->imageEditor()->editableSvgs(),
        (clone $field)->automaticallyOpenImageEditorForAspectRatio(),
        (clone $field)->automaticallyCropImagesToAspectRatio(),
        (clone $field)->imageAspectRatio(['1:1', '4:3'])->automaticallyCropImagesToAspectRatio(),
        (clone $field)->imageEditor()->imageEditorAspectRatioOptions(['1:1', '0:1']),
        (clone $field)->imageEditor()->imageEditorAspectRatioOptions(['1']),
        (clone $field)->imageEditor()->imageEditorAspectRatioOptions(['square' => '1:1']),
        (clone $field)->automaticallyResizeImagesToWidth(-1),
        (clone $field)->automaticallyResizeImagesToHeight(0),
        (clone $field)->imageEditor()->automaticallyResizeImagesMode('unknown'),
    ] as $invalid) {
        $page = Page::make('edit')->content([Form::make('files')->schema([$invalid])]);
        expect(fn () => Panel::make('admin')->pages([$page])->register())->toThrow(LogicException::class);
    }

    Panel::make('admin')->pages([Page::make('edit')->content([Form::make('files')->schema([
        $field, FileUpload::make('default'), FileUpload::make('restored')->upload($this->upload)->upload(null),
    ])])])->register();
});

it('uses a default `file-upload` policy scoped to the signed-in user and denies guests', function (): void {
    $form = Form::make('files')->schema([FileUpload::make('cover')]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertForbidden();
    $this->disk->assertDirectoryEmpty('/');

    $reference = $this->actingAs(new GenericUser(['id' => 7]))
        ->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->postJson('/admin/edit', ['component' => 'files.cover', 'reference' => $reference], ['X-Filament-Upload' => 'metadata'])->assertOk();
    $this->actingAs(new GenericUser(['id' => 8]))
        ->postJson('/admin/edit', ['component' => 'files.cover', 'reference' => $reference], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
});

it("applies a field `maxSize()` and `acceptedFileTypes()` instead of its policy's", function (): void {
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/png'])->maxSize(1);
    $form = Form::make('files')->schema([
        FileUpload::make('document')->upload($upload)->acceptedFileTypes(['application/pdf'])->maxSize(2),
        FileUpload::make('photo')->upload($upload),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $fields = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect($fields[0]['props'])->toMatchArray(['acceptedFileTypes' => ['application/pdf'], 'maxSize' => 2])
        ->and($fields[1]['props'])->toMatchArray(['acceptedFileTypes' => ['image/png'], 'maxSize' => 1])
        ->and($upload->getMaxSize())->toBe(1);

    $send = fn (string $component, string $contents) => $this->post('/admin/edit', [
        'component' => "files.{$component}", 'file' => UploadedFile::fake()->createWithContent('file', $contents),
    ], $this->multipart);
    $pdf = str_pad("%PDF-1.7\n", 1500);
    $send('document', $pdf)->assertCreated()->assertJsonPath('mimeType', 'application/pdf');
    $send('document', $this->png)->assertUnprocessable();
    $send('document', str_pad("%PDF-1.7\n", 2049))->assertUnprocessable();
    $send('photo', $pdf)->assertUnprocessable();
    $send('photo', $this->png)->assertCreated();
});

it('stores new files with `storeFiles()` on by default and submits their permanent paths', function (): void {
    $submitted = null;
    $form = Form::make('files')->schema([FileUpload::make('cover')->upload($this->upload)])
        ->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => ['cover' => $reference]])->assertOk()->assertJsonStructure(['submitted']);
    expect($submitted['cover'])->toMatch('~^uploads/[a-f0-9]{64}\.png$~')
        ->and($this->disk->get($submitted['cover']))->toBe($this->png);
    $this->disk->assertCount('filament-uploads', 1);
});

it('can retry `moveFiles()` after `submitUsing()` rejects another field', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->moveFiles()->getUploadedFileNameForStorageUsing(static fn (): string => 'cover'),
        TextInput::make('title'),
    ])->submitUsing(static function (array $data): void {
        expect($data['cover'])->toBe('uploads/cover.png');

        if ($data['title'] === 'Taken') {
            throw ValidationException::withMessages(['title' => 'Unavailable.']);
        }
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $submit = fn (string $title) => $this->postJson('/admin/edit', [...$this->submit, 'state' => ['cover' => $reference, 'title' => $title]])->assertOk();
    $submit('Taken')->assertJsonPath('errors.title', 'Unavailable.');
    $this->disk->assertCount('filament-uploads', 1);
    $this->disk->assertMissing('uploads/cover.png');
    $submit('Available')->assertJsonStructure(['submitted']);
    expect($this->disk->get('uploads/cover.png'))->toBe($this->png);
    $this->disk->assertDirectoryEmpty('filament-uploads');
});

it('keeps a moved upload available when a section action rolls back', function (): void {
    $form = Form::make('files')->fillUsing(fn (): array => $this->disk->exists('uploads/cover.png') ? ['cover' => 'uploads/cover.png'] : [])->schema([
        FileUpload::make('cover')->upload($this->upload)->moveFiles()->getUploadedFileNameForStorageUsing(static fn (): string => 'cover'),
        Action::make('stop')->saveFormComponentOnly('cover')->databaseTransaction()->after(static fn (Action $action): never => $action->halt()),
        Action::make('retry')->saveFormComponentOnly('cover')->databaseTransaction(),
    ])->submitUsing(static fn (array $data) => expect($data['cover'])->toBe('uploads/cover.png'));
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post('/admin/edit', ['component' => 'files.cover', 'file' => $file], $this->multipart)->assertCreated()->json('reference');
    $request = ['method' => 'action', 'state' => ['cover' => $reference]];
    $this->postJson('/admin/edit', $request + ['component' => 'files.stop'])->assertOk()->assertJsonPath('outcome', 'halt')->assertJsonMissingPath('savedPaths');
    $this->disk->assertCount('filament-uploads', 1);
    $this->disk->assertMissing('uploads/cover.png');
    $saved = $this->postJson('/admin/edit', $request + ['component' => 'files.retry'])->assertOk()->assertJsonPath('savedPaths', ['cover'])
        ->assertJsonPath('state.cover', 'uploads/cover.png');
    expect($this->disk->get('uploads/cover.png'))->toBe($this->png);
    $this->disk->assertDirectoryEmpty('filament-uploads');
    $this->postJson('/admin/edit', [...$this->submit, 'state' => $saved->json('state')])->assertOk()->assertJsonStructure(['submitted']);
});

it('undoes only the new copies when a later `moveFiles()` destination exists', function (): void {
    $this->disk->put('uploads/taken.png', 'Existing');
    $names = [];
    $form = Form::make('files')->schema([
        FileUpload::make('photos')->upload($this->upload)->multiple()->moveFiles()
            ->getUploadedFileNameForStorageUsing(static function (string $reference) use (&$names): string {
                return $names[$reference];
            }),
    ])->submitUsing(static fn (): null => null);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $upload = fn () => $this->post('/admin/edit', [
        'component' => 'files.photos', 'file' => UploadedFile::fake()->createWithContent('photo.png', $this->png),
    ], $this->multipart)->assertCreated()->json('reference');
    $names = [$upload() => 'first', $upload() => 'taken'];
    $submit = fn () => $this->postJson('/admin/edit', [...$this->submit, 'state' => ['photos' => array_keys($names)]]);

    $submit()->assertServerError();
    $this->disk->assertMissing('uploads/first.png');
    $this->disk->assertCount('filament-uploads', 2);
    $names[array_key_last($names)] = 'second';
    $submit()->assertOk()->assertJsonStructure(['submitted']);
    $this->disk->assertDirectoryEmpty('filament-uploads');
    expect($this->disk->get('uploads/taken.png'))->toBe('Existing');
    $this->disk->assertExists(['uploads/first.png', 'uploads/second.png']);
});

it('checks a `Rule::dimensions()` rule against each file without applying it to the submitted reference', function (): void {
    $form = Form::make('files')->schema([
        FileUpload::make('cover')->upload($this->upload)->required()->storeFiles(false)
            ->rules([Rule::dimensions()->minWidth(2)])->validationMessages(['file' => 'Invalid :attribute.']),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $send = fn (string $contents) => $this->post('/admin/edit', [
        'component' => 'files.cover', 'file' => UploadedFile::fake()->createWithContent('photo.png', $contents),
    ], $this->multipart)->assertCreated()->json('reference');
    $submit = fn (?string $cover) => $this->postJson('/admin/edit', [...$this->submit, 'state' => compact('cover')])->assertOk();

    $submit($send($this->png))->assertJsonPath('errors.cover', 'The cover field has invalid image dimensions.');
    $submit('forged')->assertJsonPath('errors.cover', 'Invalid cover.');
    $submit(null)->assertJsonPath('errors.cover', 'The cover field is required.');
    $submit($send($this->portrait))->assertJsonStructure(['submitted'])->assertJsonMissingPath('errors');
});
