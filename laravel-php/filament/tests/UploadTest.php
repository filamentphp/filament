<?php

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Http\UploadRequest;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Method;
use Filament\Upload;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

function uploadTestPage(Upload $documents, ?Upload $images = null, string $slug = 'edit'): Page
{
    return Page::make($slug)->content([Form::make('files')->schema([
        FileUpload::make('document')->upload($documents),
        FileUpload::make('sibling')->upload($documents),
        ...($images === null ? [] : [FileUpload::make('image')->upload($images)]),
    ])]);
}

function boundTestUpload(): Upload
{
    $request = request();
    $page = app('filament.panels.admin')->getPage('edit');

    return $page->call(app(Context::class, compact('request')), new UploadRequest($request, $request->header('X-Filament-Upload')));
}

beforeEach(function (): void {
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $this->multipart = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'];
    $this->metadata = ['X-Filament-Upload' => 'metadata'];
    $this->target = ['component' => 'files.document'];
    $this->url = '/admin/edit';
    $this->upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/png'])->maxSize(1)->directory('uploads');
    Storage::fake('local');
});

it('receives a private upload using the actual bytes and resolves it through cached panel routes', function (): void {
    $this->app['env'] = 'local';
    $upload = Upload::make('documents')->scopeUsing(static fn (Request $request): ?string => $request->query('record') === '42' ? 'member:42' : null)
        ->acceptedFileTypes(['image/png'])->maxSize(586);
    Panel::make('admin')->path('staff')->pages([uploadTestPage($upload)])->register();
    Panel::make('account')->middleware(['auth'])->pages([uploadTestPage($upload)])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $url = route('filament.admin.pages.edit.methods', ['record' => 42], absolute: false);
    expect($url)->toBe('/staff/edit?record=42');
    $headers = [...$this->multipart, 'Sec-Fetch-Site' => 'same-origin'];
    $this->post('/account/edit', $this->target, $headers)->assertUnauthorized();
    $this->post($url, $this->target, $this->multipart)->assertStatus(419);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.methodsUrl', $url);
    $this->post('/staff/uploads/documents', $this->target, $headers)->assertNotFound();

    $contents = str_pad($this->png, 600000, "\0");
    $file = UploadedFile::fake()->createWithContent('../personal.php', $contents)->mimeType('text/plain')->size(900);
    $this->post('/staff/edit', $this->target + compact('file'), $headers)->assertForbidden();
    Storage::disk('local')->assertDirectoryEmpty('/');

    $response = $this->post($url, $this->target + ['file' => $file], $headers)->assertCreated();
    $reference = $response->json('reference');
    expect($reference)->toStartWith('tmp:');
    $response->assertExactJson(['reference' => $reference, 'size' => 600000, 'mimeType' => 'image/png']);
    $this->postJson($url, $this->target + compact('reference'), [...$this->metadata, 'Sec-Fetch-Site' => 'same-origin'])->assertOk()->assertExactJson($response->json());
    $this->postJson('/staff/edit', $this->target + compact('reference'), [...$this->metadata, 'Sec-Fetch-Site' => 'same-origin'])->assertForbidden();

    $disk = Storage::disk('local');
    $paths = $disk->allFiles();
    expect($paths)->toHaveCount(1)
        ->and($paths[0])->toMatch('~^filament-uploads/[a-f0-9]{64}$~')
        ->and($disk->getVisibility($paths[0]))->toBe('private')
        ->and($disk->get($paths[0]))->toBe($contents);
});

it('applies native CSRF protection to uploads and metadata lookups', function (): void {
    $this->app['env'] = 'local';
    Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
    $response = $this->get('/admin')->assertRedirect('/admin/edit');
    $session = config('session.cookie');
    $token = $response->getCookie('XSRF-TOKEN', decrypt: false)->getValue();
    $this->withCredentials()->withUnencryptedCookies([
        $session => $response->getCookie($session, decrypt: false)->getValue(),
        'XSRF-TOKEN' => $token,
    ]);

    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $rejected = [[], ['X-XSRF-TOKEN' => 'invalid'], ['Sec-Fetch-Site' => 'cross-site']];

    foreach ($rejected as $headers) {
        $this->post($this->url, $this->target + compact('file'), [...$this->multipart, ...$headers])->assertStatus(419);
    }
    Storage::disk('local')->assertDirectoryEmpty('/');

    foreach ([['X-XSRF-TOKEN' => $token], ['Sec-Fetch-Site' => 'same-origin']] as $headers) {
        $upload = $this->post($this->url, $this->target + compact('file'), [...$this->multipart, ...$headers])->assertCreated();
        $reference = $upload->json('reference');
        $this->postJson($this->url, $this->target + compact('reference'), [...$this->metadata, ...$headers])->assertOk()->assertExactJson($upload->json());
    }

    foreach ($rejected as $headers) {
        $this->postJson($this->url, $this->target + compact('reference'), [...$this->metadata, ...$headers])->assertStatus(419);
    }
});

it('allows large form state without increasing file, framing or method limits', function (): void {
    $state = ['notes' => str_repeat('a', 100 * 1024)];
    $policy = Upload::make('documents')->scopeUsing(static fn (Get $get): ?string => $get('notes') === $state['notes'] ? 'member' : null)->maxSize(1);
    Panel::make('admin')->pages([Page::make('edit')->content([Form::make('files')->schema([
        TextInput::make('notes'),
        FileUpload::make('document')->upload($policy),
    ])])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $fields = $this->target + ['file' => $file, 'state' => json_encode($state)];
    $limit = 1024 + 64 * 1024 + strlen($fields['state']);
    $reference = $this->post($this->url, $fields, $this->multipart + ['Content-Length' => $limit])->assertCreated()->json('reference');
    $this->postJson($this->url, $this->target + compact('reference', 'state'), $this->metadata)->assertOk()->assertJsonPath('reference', $reference);
    $this->post($this->url, $fields, $this->multipart + ['Content-Length' => $limit + 1])->assertStatus(413);
    $this->post($this->url, ['state' => json_encode(['notes' => str_repeat('a', 500 * 1024)]), 'extra' => str_repeat('b', 13 * 1024)] + $fields, $this->multipart)->assertStatus(413);
    $this->post($this->url, $fields + ['extra' => str_repeat('b', 64 * 1024)], $this->multipart)->assertStatus(413);
    $this->postJson($this->url, $this->target + compact('state') + ['reference' => str_repeat('b', 64 * 1024)], $this->metadata)->assertStatus(413);

    foreach ([['notes' => str_repeat('a', 512 * 1024)], ['notes' => array_fill(0, 1000, 'a')]] as $oversized) {
        $this->post($this->url, ['state' => json_encode($oversized)] + $fields, $this->multipart)->assertStatus(413);
        $this->postJson($this->url, $this->target + ['state' => $oversized, 'reference' => $reference], $this->metadata)->assertStatus(413);
        $this->postJson($this->url, ['component' => 'files', 'method' => 'submit', 'state' => $oversized])->assertStatus(413);
    }
    Storage::disk('local')->assertCount('filament-uploads', 1);
});

it('requires the upload header, matching transport, component key and object state in the body', function (): void {
    Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $url = $this->url . '?component=files.document';
    $this->post($url, $this->target + compact('file'), ['Content-Type' => 'multipart/form-data'])->assertStatus(415);
    $this->postJson($url, $this->target + ['reference' => 'saved'])->assertUnprocessable();
    $this->postJson($url, $this->target, ['X-Filament-Upload' => 'upload'])->assertStatus(415);
    $this->post($url, $this->target + compact('file'), $this->metadata + $this->multipart)->assertStatus(415);
    $this->post($url, $this->target + compact('file'), $this->multipart + ['X-Inertia' => 'true'])->assertStatus(400);
    $this->post($url, compact('file'), $this->multipart)->assertUnprocessable();
    $this->postJson($url, ['reference' => 'saved'], $this->metadata)->assertUnprocessable();

    foreach (['', [], str_repeat('x', 1025)] as $component) {
        $this->post($url, compact('file', 'component'), $this->multipart)->assertUnprocessable();
        $this->postJson($url, compact('component') + ['reference' => 'saved'], $this->metadata)->assertUnprocessable();
    }

    $nested = [];

    for ($level = 0; $level < 65; $level++) {
        $nested = ['nested' => $nested];
    }

    foreach ([null, [], 'not an object', $nested] as $state) {
        $this->post($url, $this->target + ['file' => $file, 'state' => json_encode($state)], $this->multipart)->assertUnprocessable();
        $this->postJson($url, $this->target + compact('state') + ['reference' => 'saved'], $this->metadata)->assertUnprocessable();
    }
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('uses protected state and component context without invoking methods, hooks or submission', function (): void {
    $unexpected = static fn (): never => throw new RuntimeException('Upload invoked a write.');
    $policy = Upload::make('documents')->maxSize(1)->scopeUsing(static function (Get $get, TextInput $component, array $subject): ?string {
        expect($component->getName())->toBe('body')
            ->and($subject)->toBe(['owner' => 42])
            ->and($get('permission'))->toBe('allowed')
            ->and($get('unknown'))->toBeNull();

        return $get('mode') === 'denied' ? null : 'member';
    })->resolveExistingUsing(static fn (): string => 'saved.png');
    $editor = TextInput::make('body')->key('editor')->upload($policy)
        ->hidden(static fn (Get $get): bool => $get('mode') === 'hidden')
        ->disabled(static fn (Get $get): bool => $get('mode') === 'disabled')
        ->methods(['save' => Method::write($unexpected)])->afterStateUpdated($unexpected);
    $form = Form::make('files')->subject(['owner' => 42])
        ->fillUsing(static fn (): array => ['permission' => 'allowed'])
        ->schema([
            TextInput::make('permission')->disabled(),
            TextInput::make('mode')->afterStateUpdated($unexpected),
            Section::make('Editor')->key('article')
                ->hidden(static fn (Get $get): bool => $get('mode') === 'parent-hidden')
                ->disabled(static fn (Get $get): bool => $get('mode') === 'parent-disabled')
                ->schema(static fn (Get $get): array => $get('mode') === 'absent' ? [] : [$editor]),
        ])->submitUsing($unexpected);
    $outer = Section::make('Content')->schema([$form])
        ->hidden(static fn (Request $request): bool => $request->has('hidden'))
        ->disabled(static fn (Request $request): bool => $request->has('disabled'));
    Panel::make('admin')->pages([Page::make('edit')->content([$outer])])->register();
    Storage::disk('local')->put('saved.png', $this->png);
    $target = ['component' => 'files.article.editor', 'method' => 'save', 'updated' => ['mode', 'body']];
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);

    foreach (['hidden' => 404, 'parent-hidden' => 404, 'absent' => 404, 'disabled' => 403, 'parent-disabled' => 403, 'denied' => 403, 'editable' => 201] as $mode => $status) {
        $state = ['mode' => $mode, 'permission' => 'forged', 'unknown' => true];
        $this->post($this->url, $target + ['file' => $file, 'state' => json_encode($state)], $this->multipart)->assertStatus($status);
        $this->postJson($this->url, $target + ['reference' => 'saved', 'state' => $state], $this->metadata)
            ->assertStatus($mode === 'denied' || $status === 404 ? $status : 200);
    }

    $this->post($this->url . '?hidden=1', $target + compact('file'), $this->multipart)->assertNotFound();
    $this->post($this->url . '?disabled=1', $target + compact('file'), $this->multipart)->assertForbidden();
    $this->postJson($this->url . '?disabled=1', $target + ['reference' => 'saved', 'state' => ['mode' => 'denied']], $this->metadata)->assertOk();
    Storage::disk('local')->assertCount('filament-uploads', 1);
});

it('binds a custom page editor only while it declares an upload', function (): void {
    $editor = new class extends Component
    {
        public function getType(): string
        {
            return 'editor';
        }
    };
    $editor->key('editor')->upload($this->upload)->methods([
        'read' => Method::make(static fn (Context $context, array $arguments): string => base64_encode($context->upload()->contents($arguments['reference']))),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([$editor])])->register();
    $component = 'editor';
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post($this->url, compact('component', 'file'), $this->multipart)->assertCreated()->json('reference');
    $this->postJson($this->url, ['component' => $component, 'method' => 'read', 'arguments' => compact('reference')])->assertOk()->assertJsonPath('result', base64_encode($this->png));
    $editor->upload(null);
    $this->postJson($this->url, compact('component', 'reference'), $this->metadata)->assertNotFound();
});

it('binds a dynamic upload to its resolved form even when a sibling has the same absolute field key', function (): void {
    $policy = $this->upload;
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('files')->schema([
            Section::make('Photos')->schema(static fn (): array => [
                FileUpload::make('photo')->key('archive.photo')->upload($policy),
            ]),
        ]),
        Form::make('files.archive')->schema([FileUpload::make('photo')->upload($policy)]),
    ])])->register();

    $component = 'files.archive.photo';
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post($this->url, ['form' => 'files', ...compact('component', 'file')], $this->multipart)->assertCreated()->json('reference');
    $body = compact('component', 'reference');
    $this->postJson($this->url, ['form' => 'files', ...$body], $this->metadata)->assertOk();
    $this->postJson($this->url, ['form' => 'files.archive', ...$body], $this->metadata)->assertNotFound();
    $this->postJson($this->url, $body, $this->metadata)->assertNotFound();
});

it('binds references to repeater component keys for validation, handoff and storage', function (): void {
    $policy = Upload::make('documents')->scopeUsing(static fn (Get $get): ?string => $get('kind') === 'photo' ? 'member' : null)->maxSize(1)->directory('uploads');
    $saved = null;
    $form = Form::make('files')->schema([
        Repeater::make('rows')->schema([
            TextInput::make('kind'),
            FileUpload::make('file')->key('photo')->upload($policy)->storeFiles(false),
        ]),
    ])->submitUsing(static function (Context $context, array $data) use (&$saved): void {
        $reference = $data['rows'][0]['file'];
        $other = $context->upload('files.rows.second.photo');
        expect(static fn (): array => $other->temporaryFile($reference))->toThrow(HttpResponseException::class);
        expect(static fn (): string => $other->store($reference))->toThrow(HttpResponseException::class);
        $saved = $context->upload('files.rows.first.photo')->store($reference);
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $component = 'files.rows.first.photo';
    $state = ['rows' => ['first', 'second'], 'rows.first.kind' => 'photo', 'rows.second.kind' => 'photo'];
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $this->post($this->url, compact('component', 'file'), $this->multipart)->assertNotFound();
    $reference = $this->post($this->url, compact('component', 'file') + ['state' => json_encode($state)], $this->multipart)->assertCreated()->json('reference');
    $this->postJson($this->url, compact('component', 'reference', 'state'), $this->metadata)->assertOk();
    $this->postJson($this->url, ['component' => 'files.rows.second.photo'] + compact('reference', 'state'), $this->metadata)->assertNotFound();
    $submit = ['component' => 'files', 'method' => 'submit'];
    $this->postJson($this->url, $submit + ['state' => $state + ['rows.second.file' => $reference]])->assertOk()->assertJsonStructure(['errors' => ['rows.second.file']]);
    expect($saved)->toBeNull();
    $this->postJson($this->url, $submit + ['state' => $state + ['rows.first.file' => $reference]])->assertOk()->assertJsonStructure(['submitted']);
    expect(Storage::disk('local')->get($saved))->toBe($this->png);
    Storage::disk('local')->assertCount('uploads', 1);
});

it('stores a nested repeater upload in the field transform with the nearest item key and current index', function (): void {
    $selectors = [];
    $policy = Upload::make('documents')->maxSize(1)->scopeUsing(static function (Context $context) use (&$selectors): string {
        $selectors[] = [$context->getItemKey(), $context->getItemIndex()];

        return 'member';
    })->directory(static function (Context $context): string {
        expect($context->getItemKey())->toBe('taxi')->and($context->getItemIndex())->toBe(0);

        return 'receipts';
    });
    $submitted = null;
    $form = Form::make('files')->schema([
        Repeater::make('expenses')->schema([
            Repeater::make('lines')->schema([
                FileUpload::make('receipt')->upload($policy)->storeFiles(false)
                    ->submitUsing(static fn (Context $context, ?string $state): ?string => $state === null ? null : $context->upload()->store($state)),
            ]),
        ]),
        TextInput::make('title')->required(),
    ])->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $component = 'files.expenses.travel.lines.taxi.receipt';
    $state = ['expenses' => ['travel'], 'expenses.travel.lines' => ['hotel', 'taxi']];
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post($this->url, compact('component', 'file') + ['state' => json_encode($state)], $this->multipart)->assertCreated()->json('reference');
    expect($selectors)->toBe([['taxi', 1]]);

    $state['expenses.travel.lines'] = ['taxi', 'hotel'];
    $state['expenses.travel.lines.taxi.receipt'] = $reference;
    $submit = ['component' => 'files', 'method' => 'submit'];
    $this->postJson($this->url, $submit + compact('state'))->assertOk()->assertJsonStructure(['errors' => ['title']]);
    Storage::disk('local')->assertCount('receipts', 0);
    expect($submitted)->toBeNull()->and($selectors)->toBe([['taxi', 1], ['taxi', 0]]);

    $this->postJson($this->url, $submit + ['state' => $state + ['title' => 'Travel']])->assertOk()->assertJsonStructure(['submitted']);
    $path = $submitted['expenses'][0]['lines'][0]['receipt'];
    expect($path)->toStartWith('receipts/')
        ->and(Storage::disk('local')->get($path))->toBe($this->png)
        ->and($submitted['expenses'][0]['lines'][1]['receipt'])->toBeNull();
    Storage::disk('local')->assertCount('receipts', 1);
});

it('accepts JPEG and PNG by default without enabling chunk operations', function (): void {
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member');
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    expect($upload->getAcceptedFileTypes())->toBe(['image/jpeg', 'image/png'])
        ->and($upload->getMaxSize())->toBe(12 * 1024)
        ->and($upload->getMinSize())->toBeNull()
        ->and($upload->getChunkSize())->toBeNull();

    foreach ([$this->png, "\xff\xd8\xff\xe0\x00\x10JFIF\x00"] as $contents) {
        $file = UploadedFile::fake()->createWithContent('file', $contents);
        $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated();
    }

    foreach (['start', 'sign-part', 'complete', 'abort'] as $operation) {
        $this->postJson($this->url, $this->target, ['X-Filament-Upload' => $operation])->assertNotFound();
    }

    $file = UploadedFile::fake()->createWithContent('file', "%PDF-1.7\n");
    $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertUnprocessable();
});

describe('direct uploads', function (): void {
    beforeEach(function (): void {
        config(['filesystems.disks.receipts' => ['driver' => 's3', 'bucket' => 'expense-files', 'visibility' => 'private']]);
        $this->disk = Storage::fake('receipts');
        $this->sign = ['X-Filament-Upload' => 'sign'];
        $this->finish = ['X-Filament-Upload' => 'finish'];
        $this->size = strlen($this->png);
    });

    it('requires explicit opt-in even for private S3 disks and supports `direct(false)`', function (): void {
        Panel::make('admin')->pages([uploadTestPage(
            $this->upload->temporaryDisk('receipts'),
            Upload::make('images')->scopeUsing(static fn (): string => 'member')->maxSize(1)->direct()->direct(false),
        )])->register();

        foreach (['files.document', 'files.image'] as $component) {
            $this->postJson($this->url, ['component' => $component, 'size' => 1], $this->sign)->assertNotFound();
            $this->postJson($this->url, ['component' => $component, 'ticket' => 'unknown'], $this->finish)->assertNotFound();
        }
    });

    it('signs a five-minute PUT and writes only approved bytes to a new private key', function (): void {
        config([
            'filesystems.disks.receipts.driver' => 'S3',
            'filesystems.disks.receipts.options.ACL' => 'bucket-owner-full-control',
        ]);
        $this->freezeTime();
        $this->app['env'] = 'local';
        $disk = $this->disk;
        $size = $this->size;
        $disk->buildTemporaryUploadUrlsUsing(function (string $path, DateTimeInterface $expiration, array $options) use ($size): array {
            expect($expiration->getTimestamp())->toBe(now()->addMinutes(5)->getTimestamp())
                ->and($options['ContentLength'])->toBe($size);

            return [
                'url' => "https://bucket.example/{$path}",
                'headers' => ['HOST' => ['bucket.example'], 'content-length' => [(string) $size], 'Content-Type' => ['application/octet-stream']],
            ];
        });
        $upload = $this->upload->direct()->temporaryDisk('receipts')->disk('receipts')
            ->getDownloadableFileUrlUsing(static fn (string $file): string => '/download/' . $file);
        Panel::make('admin')->pages([uploadTestPage($upload)])->register();
        $headers = ['Sec-Fetch-Site' => 'same-origin'];
        $this->postJson($this->url, $this->target + compact('size'), $this->sign)->assertStatus(419);
        $signed = $this->postJson($this->url, $this->target + compact('size'), [...$this->sign, ...$headers])->assertOk();
        $ticket = $signed->json('ticket');
        $path = ltrim(parse_url($signed->json('url'), PHP_URL_PATH), '/');
        expect($path)->toMatch('~^filament-uploads/staging/[a-f0-9]{64}$~');
        $signed->assertExactJson(['ticket' => $ticket, 'url' => "https://bucket.example/{$path}", 'headers' => ['Content-Type' => 'application/octet-stream']]);
        $disk->put($path, $this->png);

        // A resolved path can't reach temporary storage, however the disk would normalize it.
        foreach (['/' . $path, './' . $path, str_replace('/', '\\', $path)] as $resolved) {
            $upload->resolveExistingUsing(static fn (): string => $resolved);
            $this->postJson($this->url, $this->target + ['reference' => 'saved'], [...$this->metadata, ...$headers])->assertNotFound();
        }

        $upload->resolveExistingUsing(static fn (): string => $path);

        foreach ([$ticket, $path, 'saved', 'tmp:' . basename($path)] as $reference) {
            $this->postJson($this->url, $this->target + compact('reference'), [...$this->metadata, ...$headers])->assertNotFound();
        }

        $upload->acceptUsing(static function (string $contents, string $mimeType) use ($disk, $path): bool {
            $disk->put($path, 'replaced');

            return $mimeType === 'image/png' && $contents !== 'replaced';
        });
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertStatus(419);
        $response = $this->postJson($this->url, $this->target + compact('ticket'), [...$this->finish, ...$headers])->assertCreated();
        $reference = $response->json('reference');
        $temporary = boundTestUpload()->temporaryFile($reference);
        expect($reference)->toStartWith('tmp:')
            ->and($temporary['path'])->toMatch('~^filament-uploads/[a-f0-9]{64}$~')
            ->and($disk->getVisibility($temporary['path']))->toBe('private')
            ->and($disk->get($temporary['path']))->toBe($this->png);
        $response->assertExactJson(['reference' => $reference, 'size' => $size, 'mimeType' => 'image/png', 'downloadUrl' => '/download/' . $temporary['path']]);
        $this->postJson($this->url, $this->target + compact('reference'), [...$this->metadata, ...$headers])->assertOk()->assertExactJson($response->json());
    });

    it('binds tickets to the panel, upload, expiry, declared size and freshly authorized scope', function (): void {
        $this->freezeTime();
        $scope = static fn (Request $request): ?string => $request->query('record');
        $upload = Upload::make('documents')->scopeUsing($scope)->maxSize(1)->temporaryDisk('receipts')->direct();
        $images = Upload::make('images')->scopeUsing($scope)->maxSize(1)->temporaryDisk('receipts')->direct();
        Panel::make('admin')->pages([uploadTestPage($upload, $images), uploadTestPage($upload, slug: 'create')])->register();
        Panel::make('other')->pages([uploadTestPage($upload)])->register();

        $url = $this->url . '?record=42';
        $this->postJson($this->url, $this->target + ['size' => $this->size], $this->sign)->assertForbidden();
        $signed = $this->postJson($url, $this->target + ['size' => $this->size], $this->sign)->assertOk();
        expect(json_decode($signed->getContent())->headers)->toBeInstanceOf(stdClass::class);
        $ticket = $signed->json('ticket');
        $this->postJson($url, $this->target + compact('ticket'), $this->finish)->assertNotFound();
        $path = ltrim(parse_url($signed->json('url'), PHP_URL_PATH), '/');
        $this->disk->put($path, $this->png);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertForbidden();

        foreach (['files.image', 'files.sibling'] as $component) {
            $this->postJson($url, compact('component', 'ticket'), $this->finish)->assertNotFound();
        }

        foreach (['/admin/create?record=42', '/other/edit?record=42', $this->url . '?record=43'] as $other) {
            $this->postJson($other, $this->target + compact('ticket'), $this->finish)->assertNotFound();
        }

        $resized = str_replace(".{$this->size}.", '.1.', $ticket);
        $this->postJson($url, $this->target + ['ticket' => $resized], $this->finish)->assertNotFound();
        $this->travel(5)->minutes();
        $this->postJson($url, $this->target + compact('ticket'), $this->finish)->assertNotFound();
        $extended = preg_replace('/^stage:\d+/', 'stage:' . now()->addHour()->getTimestamp(), $ticket);
        $this->postJson($url, $this->target + ['ticket' => $extended], $this->finish)->assertNotFound();
        expect($this->disk->allFiles())->toBe([$path]);
    });

    it('streams staged files with the original S3 disk settings when Laravel defaults to buffered reads', function (): void {
        $handler = new MockHandler;
        Storage::forgetDisk('receipts');
        config(['filesystems.disks.receipts' => [
            'driver' => 's3', 'bucket' => 'expense-files', 'root' => 'private', 'region' => 'us-east-1',
            'key' => 'test', 'secret' => 'test', 'handler' => $handler,
            'options' => ['@http' => ['timeout' => 20]],
        ]]);
        $this->upload->temporaryDisk('receipts')->direct();
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $signed = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->sign)->assertOk();
        $path = ltrim(parse_url($signed->json('url'), PHP_URL_PATH), '/');
        $ticket = $signed->json('ticket');
        $handler->append(
            new Result(['Body' => Utils::streamFor(substr($this->png, 0, -1)), 'ContentLength' => $this->size]),
            new Result(['Body' => Utils::streamFor(substr($this->png, 0, -1)), 'ContentLength' => $this->size - 1]),
            new Result(['Body' => Utils::streamFor(str_pad($this->png, 1025)), 'ContentLength' => 1025]),
        );
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertServerError()->assertJsonMissingPath('reference');
        $command = $handler->getLastCommand();
        expect($command->getName())->toBe('GetObject')->and($command['Bucket'])->toBe('expense-files')
            ->and($command['Key'])->toBe($path)->toStartWith('private/filament-uploads/staging/')
            ->and($command['@http'])->toMatchArray(['stream' => true, 'timeout' => 20]);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertUnprocessable();
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertStatus(413);
    });

    it('rejects malformed requests and checks actual size, MIME and `acceptUsing()` before promotion', function (): void {
        $this->upload->temporaryDisk('receipts')->direct();
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();

        foreach ([null, 0, -1, 1.5, '1', true, []] as $size) {
            $this->postJson($this->url, $this->target + compact('size'), $this->sign)->assertUnprocessable();
        }

        foreach ([null, '', ' ', 1, []] as $ticket) {
            $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertUnprocessable();
        }
        $this->postJson($this->url, $this->target + ['reference' => 'existing'], ['X-Filament-Upload' => 'unknown'])->assertNotFound();
        $this->postJson($this->url, $this->target + ['ticket' => 'not-a-ticket'], $this->finish)->assertNotFound();
        $this->postJson($this->url, $this->target + ['size' => 1025], $this->sign)->assertStatus(413);
        $signed = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->sign)->assertOk();
        $ticket = $signed->json('ticket');
        $path = ltrim(parse_url($signed->json('url'), PHP_URL_PATH), '/');
        $this->disk->put($path, str_pad($this->png, 1025));
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertStatus(413);

        foreach (['', $this->png . 'extra', str_repeat('a', $this->size)] as $contents) {
            $this->disk->put($path, $contents);
            $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertUnprocessable();
        }

        $this->disk->put($path, $this->png);
        $this->upload->acceptUsing(static fn (): bool => false);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertUnprocessable();
        expect($this->disk->allFiles())->toBe([$path]);
    });

    it('counts signing separately and charges finishes and multipart to the same per-minute limit', function (): void {
        $this->freezeTime();
        $this->upload->temporaryDisk('receipts')->direct()->rateLimit(1)->metadataRateLimit(2);
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $signed = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->sign)->assertOk();
        $this->postJson($this->url . '?record=42', $this->target + ['size' => 1], $this->sign)->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->disk->put(ltrim(parse_url($signed->json('url'), PHP_URL_PATH), '/'), $this->png);
        $ticket = $signed->json('ticket');
        $reference = $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertCreated()->json('reference');
        $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
        $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertTooManyRequests();
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk();
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk();
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertTooManyRequests();

        $this->travel(60)->seconds();
        $this->post($this->url, $this->target + compact('file'), [...$this->multipart, ...$this->sign])->assertStatus(415);
        $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated();
        $this->postJson($this->url, $this->target + compact('ticket'), $this->finish)->assertTooManyRequests();
        $this->postJson($this->url, $this->target + ['size' => 1], $this->sign)->assertOk();
    });
});

describe('S3 multipart uploads', function (): void {
    beforeEach(function (): void {
        $this->freezeTime();
        $this->handler = new MockHandler;
        config(['filesystems.disks.receipts' => [
            'driver' => 's3', 'bucket' => 'receipts', 'root' => 'private/team',
            'region' => 'us-east-1', 'endpoint' => 'https://storage.example', 'use_path_style_endpoint' => true,
            'key' => 'test', 'secret' => 'test', 'handler' => $this->handler,
            'options' => ['ACL' => 'bucket-owner-full-control'],
        ]]);
        $this->chunk = 5 * 1024 ** 2;
        $this->size = $this->chunk + 5;
        $this->parts = [
            ['PartNumber' => 1, 'Size' => (string) $this->chunk, 'ETag' => '"first"'],
            ['PartNumber' => 2, 'Size' => '5', 'ETag' => '"last"'],
        ];
        $scope = static fn (Request $request): ?string => $request->query('record');
        $this->upload = Upload::make('documents')->scopeUsing($scope)->acceptedFileTypes(['application/pdf'])
            ->maxSize(2 * $this->chunk / 1024)->minSize(1)->chunkSize($this->chunk / 1024)
            ->temporaryDisk('receipts')->expiresAfter(30)->direct();
        $this->url .= '?record=42';
        $this->start = ['X-Filament-Upload' => 'start'];
        $this->signPart = ['X-Filament-Upload' => 'sign-part'];
        $this->complete = ['X-Filament-Upload' => 'complete'];
        $this->abort = ['X-Filament-Upload' => 'abort'];
    });

    it('signs parts for one private key, completes with S3 ETags and publishes only the inspected object', function (): void {
        $pdf = str_pad("%PDF-1.7\n", $this->chunk) . '%%EOF';
        $this->upload->acceptUsing(static fn (string $contents, string $mimeType): bool => $contents === $pdf && $mimeType === 'application/pdf');
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $this->handler->append(new Result(['UploadId' => 's3/id+123']));
        $response = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk();
        $ticket = $response->json('ticket');
        $response->assertExactJson(compact('ticket'));
        $command = $this->handler->getLastCommand();
        $key = $command['Key'];
        expect($command->getName())->toBe('CreateMultipartUpload')
            ->and($command['Bucket'])->toBe('receipts')
            ->and($command['ACL'])->toBe('bucket-owner-full-control')
            ->and($key)->toMatch('~^private/team/filament-uploads/[a-f0-9]{64}$~')
            ->and($ticket)->not->toContain('s3/id+123', $key);

        foreach ([1, 2] as $partNumber) {
            $signed = $this->postJson($this->url, $this->target + compact('ticket', 'partNumber'), $this->signPart)->assertOk();
            $url = $signed->json('url');
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            expect($url)->toStartWith("https://storage.example/receipts/{$key}?")
                ->and($query['partNumber'])->toBe((string) $partNumber)
                ->and($query['uploadId'])->toBe('s3/id+123')
                ->and($query['X-Amz-Expires'])->toBe('300')
                ->and($query['X-Amz-Signature'])->not->toBeEmpty()
                ->and(json_decode($signed->getContent())->headers)->toBeInstanceOf(stdClass::class)
                ->and(array_change_key_case($signed->json('headers')))->not->toHaveKeys(['host', 'content-length']);
        }

        $this->travel(10)->minutes();
        $this->handler->append(
            new Result(['Parts' => $this->parts, 'IsTruncated' => false]),
            static function (CommandInterface $command) use ($key): Result {
                expect($command->getName())->toBe('CompleteMultipartUpload')
                    ->and($command['Key'])->toBe($key)
                    ->and($command['UploadId'])->toBe('s3/id+123')
                    ->and($command['MultipartUpload']['Parts'])->toBe([
                        ['PartNumber' => 1, 'ETag' => '"first"'],
                        ['PartNumber' => 2, 'ETag' => '"last"'],
                    ]);

                return new Result;
            },
            new Result(['Body' => Utils::streamFor($pdf), 'LastModified' => now()]),
        );
        $response = $this->postJson($this->url, $this->target + ['ticket' => $ticket, 'parts' => [['ETag' => 'ignored']]], $this->complete)->assertCreated();
        $reference = $response->json('reference');
        $response->assertExactJson(['reference' => $reference, 'size' => $this->size, 'mimeType' => 'application/pdf']);
        $read = $this->handler->getLastCommand();
        expect($read->getName())->toBe('GetObject')->and($read['Key'])->toBe($key)
            ->and($read['@http']['stream'])->toBeTrue()->and($reference)->toStartWith('tmp:');
        $this->handler->append(new Result(['Body' => Utils::streamFor($pdf)]));
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertExactJson($response->json());
        $this->travel(30)->seconds();
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertNotFound();
    });

    it('recovers a lost completion response without extending the reference lifetime', function (): void {
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $pdf = str_pad("%PDF-1.7\n", $this->chunk) . '%%EOF';
        $modified = now();
        $object = static fn (): Result => new Result(['Body' => Utils::streamFor($pdf), 'LastModified' => $modified]);
        $missing = static fn (CommandInterface $command): AwsException => new AwsException('Missing upload', $command, ['code' => 'NoSuchUpload']);
        $this->handler->append(new Result(['UploadId' => 'unique']), new Result(['Parts' => $this->parts]), new Result, $object);
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        $file = $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertCreated()->json();
        $this->travel(15)->seconds();

        $this->handler->append($missing, $object, new Result(['Parts' => $this->parts]), $missing, $object);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertCreated()->assertExactJson($file);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertCreated()->assertExactJson($file);

        $this->handler->append($missing, new Result(['Body' => Utils::streamFor(substr($pdf, 1)), 'LastModified' => $modified]), $missing, $object);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertUnprocessable();
        $this->upload->acceptUsing(static fn (string $contents): bool => $contents !== $pdf);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertUnprocessable();
        $this->upload->acceptUsing(null);
        $this->travel(15)->seconds();
        $this->handler->append($missing, $object);
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertNotFound();
    });

    it('distinguishes an aborted upload from a storage error on completion', function (): void {
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $this->handler->append(new Result(['UploadId' => 'unique']), new Result);
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        $this->postJson($this->url, $this->target + compact('ticket'), $this->abort)->assertNoContent();

        foreach (['NoSuchKey' => 404, 'AccessDenied' => 500, 'InternalError' => 500] as $code => $status) {
            $this->handler->append(
                static fn (CommandInterface $command): AwsException => new AwsException('Missing upload', $command, ['code' => 'NoSuchUpload']),
                static fn (CommandInterface $command): AwsException => new AwsException('Read failed', $command, ['code' => $code]),
            );
            $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertStatus($status)->assertJsonMissingPath('reference');
            expect($this->handler->getLastCommand()->getName())->toBe('GetObject');
        }
    });

    it('never publishes or stores a valid PDF prefix from an interrupted S3 read', function (): void {
        $upload = $this->upload;
        Panel::make('admin')->pages([uploadTestPage($upload)])->register();
        $pdf = str_pad("%PDF-1.7\n", $this->chunk) . '%%EOF';
        $truncated = static fn (): Result => new Result([
            'Body' => Utils::streamFor(substr($pdf, 0, 1024)), 'ContentLength' => (string) strlen($pdf), 'LastModified' => now(),
        ]);
        $this->handler->append(
            new Result(['UploadId' => 'unique']),
            new Result(['Parts' => $this->parts]),
            new Result,
            $truncated,
            static fn (CommandInterface $command): AwsException => new AwsException('Missing upload', $command, ['code' => 'NoSuchUpload']),
            new Result(['Body' => Utils::streamFor($pdf), 'ContentLength' => strlen($pdf), 'LastModified' => now()]),
            $truncated,
            $truncated,
        );
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertServerError()->assertJsonMissingPath('reference');
        $reference = $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertCreated()->json('reference');
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertServerError()->assertJsonMissingPath('reference');
        $bound = boundTestUpload();
        expect(static fn () => $bound->store($reference))->toThrow(static function (HttpResponseException $exception): void {
            expect($exception->getResponse()->getStatusCode())->toBe(500);
        });
        Storage::disk('local')->assertCount('uploads', 0);
    });

    it('does not issue a multipart reference that expires during inspection', function (): void {
        $this->upload->acceptUsing(function (): bool {
            $this->travel(30)->seconds();

            return true;
        });
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $pdf = str_pad("%PDF-1.7\n", $this->chunk) . '%%EOF';
        $this->handler->append(
            new Result(['UploadId' => 'unique']),
            new Result(['Parts' => $this->parts]),
            new Result,
            new Result(['Body' => Utils::streamFor($pdf), 'ContentLength' => strlen($pdf), 'LastModified' => now()]),
        );
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertNotFound()->assertJsonMissingPath('reference');
    });

    it('streams a multipart file through completion, metadata, submission, handoff and persistence', function (): void {
        $size = 24 * 1024 ** 2;
        $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['application/pdf'])
            ->maxSize($size / 1024)->chunkSize($size / 2 / 1024)
            ->temporaryDisk('receipts')->direct()
            ->acceptUsing(static fn (string $mimeType): bool => $mimeType === 'application/pdf');
        $paths = [];
        $form = Form::make('files')->schema([FileUpload::make('document')->upload($upload)->storeFiles(false)])
            ->submitUsing(static function (Context $context, array $data) use (&$paths, $size): void {
                $bound = $context->upload('files.document');
                $reference = $data['document'];
                expect($bound->temporaryFile($reference)['size'])->toBe($size);
                $paths[] = $bound->store($reference);
                $paths[] = $bound->move($reference);
            });
        Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
        $source = tmpfile();
        fwrite($source, "%PDF-1.7\n");
        fseek($source, $size - 5);
        fwrite($source, '%%EOF');
        rewind($source);
        $path = stream_get_meta_data($source)['uri'];
        $streams = [];
        $object = static function (CommandInterface $command) use ($path, &$streams): Result {
            expect($command->getName())->toBe('GetObject')->and($command['@http']['stream'])->toBeTrue();
            $streams[] = $stream = fopen($path, 'rb');

            return new Result(['Body' => Utils::streamFor($stream), 'LastModified' => now()]);
        };
        $this->handler->append(new Result(['UploadId' => 'unique']), new Result(['Parts' => [
            ['PartNumber' => 1, 'Size' => $size / 2, 'ETag' => '"first"'],
            ['PartNumber' => 2, 'Size' => $size / 2, 'ETag' => '"second"'],
        ]]), new Result, $object, $object, $object, $object, $object, $object, new Result);
        $ticket = $this->postJson($this->url, $this->target + compact('size'), $this->start)->assertOk()->json('ticket');

        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $reference = $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertCreated()->json('reference');
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertJsonPath('size', $size);
        $this->postJson('/admin/edit', ['component' => 'files', 'method' => 'submit', 'state' => ['document' => $reference]])->assertOk();
        expect(memory_get_peak_usage() - $baseline)->toBeLessThan($size)
            ->and($paths)->toHaveCount(2)->and($this->handler->getLastCommand()->getName())->toBe('DeleteObject');

        foreach ($streams as $stream) {
            expect(is_resource($stream))->toBeFalse();
        }

        foreach ($paths as $destination) {
            expect(hash_file('sha256', Storage::disk('local')->path($destination)))->toBe(hash_file('sha256', $path));
        }
        fclose($source);
    });

    it('rejects incomplete, reordered, extra, incorrectly sized or untagged parts before completion', function (): void {
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $this->handler->append(new Result(['UploadId' => 'unique']));
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        [$first, $last] = $this->parts;

        foreach ([
            ['Parts' => $this->parts, 'IsTruncated' => true],
            ['Parts' => [$first]],
            ['Parts' => [$first, $last, $last]],
            ['Parts' => [$last, $first]],
            ['Parts' => [$first, ['PartNumber' => 3] + $last]],
            ['Parts' => [['Size' => $this->chunk - 1] + $first, ['Size' => 6] + $last]],
            ['Parts' => [$first, ['Size' => 6] + $last]],
            ['Parts' => [$first, ['Size' => '5bad'] + $last]],
            ['Parts' => [$first, ['ETag' => ' '] + $last]],
        ] as $listing) {
            $this->handler->append(new Result($listing));
            $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertUnprocessable();
            expect($this->handler->getLastCommand()->getName())->toBe('ListParts');
        }
    });

    it('checks the actual completed bytes and `acceptUsing()` before returning links', function (): void {
        $this->upload->previewUrlUsing(static fn (): never => throw new RuntimeException('Rejected object was published.'));
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $pdf = str_pad("%PDF-1.7\n", $this->chunk) . '%%EOF';

        foreach ([substr($pdf, 0, -1), $pdf . 'x', str_pad($this->png, $this->size), $pdf] as $contents) {
            if ($contents === $pdf) {
                $this->upload->acceptUsing(static fn (): bool => false);
            }
            $this->handler->append(new Result(['UploadId' => 'unique']), new Result(['Parts' => $this->parts]), new Result, new Result(['Body' => Utils::streamFor($contents), 'LastModified' => now()]));
            $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
            $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertUnprocessable()->assertJsonMissingPath('reference');
        }
    });

    it('reauthorizes the scoped ticket on every operation for one hour', function (): void {
        $otherUpload = Upload::make('images')->scopeUsing(static fn (): string => '42')->maxSize(2 * $this->chunk / 1024)->chunkSize($this->chunk / 1024)
            ->temporaryDisk('receipts')->direct();
        Panel::make('admin')->pages([uploadTestPage($this->upload, $otherUpload), uploadTestPage($this->upload, slug: 'create')])->register();
        Panel::make('other')->pages([uploadTestPage($this->upload)])->register();
        $this->handler->append(new Result(['UploadId' => 'unique']));
        $size = $this->size;
        $this->postJson('/admin/edit', $this->target + compact('size'), $this->start)->assertForbidden();
        $ticket = $this->postJson($this->url, $this->target + compact('size'), $this->start)->assertOk()->json('ticket');
        $body = ['ticket' => $ticket, 'partNumber' => 1];
        $this->postJson($this->url, $this->target + ['reference' => $ticket], $this->metadata)->assertNotFound();
        $this->postJson($this->url, $this->target + $body, ['X-Filament-Upload' => 'finish'])->assertNotFound();

        foreach ([$this->signPart, $this->complete, $this->abort] as $operation) {
            $this->postJson('/admin/edit', $this->target + $body, $operation)->assertForbidden();
            $this->postJson($this->url, $this->target + ['ticket' => substr($ticket, 0, -20)] + $body, $operation)->assertNotFound();

            foreach (['files.image', 'files.sibling'] as $component) {
                $this->postJson($this->url, compact('component') + $body, $operation)->assertNotFound();
            }

            foreach (['/admin/create?record=42', '/other/edit?record=42', '/admin/edit?record=43'] as $other) {
                $this->postJson($other, $this->target + $body, $operation)->assertNotFound();
            }
        }

        config(['filesystems.disks.another-disk' => config('filesystems.disks.receipts')]);
        $this->upload->temporaryDisk('another-disk');
        $this->postJson($this->url, $this->target + $body, $this->signPart)->assertNotFound();
        $this->upload->temporaryDisk('receipts');
        $this->travel(59)->minutes();
        $signed = $this->postJson($this->url, $this->target + $body, $this->signPart)->assertOk();
        parse_str(parse_url($signed->json('url'), PHP_URL_QUERY), $query);
        expect($query['X-Amz-Expires'])->toBe('60');
        $this->travel(1)->minute();

        foreach ([$this->signPart, $this->complete, $this->abort] as $operation) {
            $this->postJson($this->url, $this->target + $body, $operation)->assertNotFound();
        }
    });

    it('rejects invalid sizes, part numbers and unsupported operations', function (): void {
        Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
        $this->post($this->url, $this->target, [...$this->multipart, 'X-Filament-Upload' => 'part'])->assertNotFound();
        $this->postJson($this->url, $this->target, ['X-Filament-Upload' => 'assemble'])->assertNotFound();
        $this->postJson($this->url, $this->target + ['size' => 99], ['X-Filament-Upload' => 'sign'])->assertUnprocessable();
        $this->postJson($this->url, $this->target + ['size' => $this->chunk], ['X-Filament-Upload' => 'sign'])->assertOk();
        $this->postJson($this->url, $this->target + ['size' => $this->chunk], $this->start)->assertUnprocessable();
        $this->postJson($this->url, $this->target + ['size' => 2 * $this->chunk + 1], $this->start)->assertStatus(413);
        $this->handler->append(new Result(['UploadId' => 'unique']));
        $ticket = $this->postJson($this->url, $this->target + ['size' => 2 * $this->chunk], $this->start)->assertOk()->json('ticket');

        foreach ([null, 0, -1, '2', 1.5, 3, PHP_INT_MAX] as $partNumber) {
            $this->postJson($this->url, $this->target + compact('ticket', 'partNumber'), $this->signPart)->assertUnprocessable();
        }
    });

    it('charges starts and parts to signing and aborts and completions to intake', function (): void {
        Panel::make('admin')->pages([uploadTestPage($this->upload->rateLimit(2))])->register();
        $this->handler->append(new Result(['UploadId' => 'unique']), new Result(['Parts' => []]), new Result);
        $ticket = $this->postJson($this->url, $this->target + ['size' => $this->size], $this->start)->assertOk()->json('ticket');
        $key = $this->handler->getLastCommand()['Key'];
        $this->postJson($this->url, $this->target + ['ticket' => $ticket, 'partNumber' => 1], $this->signPart)->assertOk();
        $this->postJson($this->url, $this->target + ['size' => 100], ['X-Filament-Upload' => 'sign'])->assertTooManyRequests();
        $this->postJson($this->url, $this->target + compact('ticket'), $this->complete)->assertUnprocessable();
        $this->postJson($this->url, $this->target + compact('ticket'), $this->abort)->assertNoContent();
        $command = $this->handler->getLastCommand();
        expect($command->getName())->toBe('AbortMultipartUpload')->and($command['Key'])->toBe($key)->and($command['UploadId'])->toBe('unique');
        $this->post($this->url, $this->target, $this->multipart)->assertTooManyRequests();
    });

    it('requires a direct private S3 disk and bounds the part size and count', function (): void {
        $policy = static fn (int $maxSize, ?int $chunkSize = null): Upload => Upload::make('documents')->scopeUsing(static fn (): string => 'member')
            ->maxSize($maxSize)->chunkSize($chunkSize);
        // Part size limits in kilobytes: 5 MiB and 5 GiB.
        $minimum = 5 * 1024;
        $maximum = 5 * 1024 ** 2;

        $policy($maximum)->temporaryDisk('receipts')->direct()->validate();
        $upload = $policy($maximum + 1, $maximum)->temporaryDisk('receipts')->direct();
        Panel::make('admin')->pages([uploadTestPage($upload)])->register();
        $this->postJson($this->url, $this->target + ['size' => $maximum * 1024], ['X-Filament-Upload' => 'sign'])->assertOk();
        $this->postJson($this->url, $this->target + ['size' => $maximum * 1024 + 1], ['X-Filament-Upload' => 'sign'])->assertStatus(413);

        foreach ([$minimum, $maximum] as $chunkSize) {
            $policy($chunkSize * 1000, $chunkSize)->temporaryDisk('receipts')->direct()->validate();
        }

        foreach ([
            $policy($maximum + 1)->temporaryDisk('receipts')->direct(),
            $policy(2 * $minimum, $minimum)->temporaryDisk('receipts'),
            $policy($minimum + 1, $minimum)->direct(),
            $policy($minimum, $minimum)->temporaryDisk('receipts')->direct(),
            $policy($minimum, $minimum - 1)->temporaryDisk('receipts')->direct(),
            $policy($maximum + 2, $maximum + 1)->temporaryDisk('receipts')->direct(),
            $policy(1000 * $minimum + 1, $minimum)->temporaryDisk('receipts')->direct(),
        ] as $upload) {
            expect(static fn () => $upload->validate())->toThrow(LogicException::class);
        }
    });
});

it('limits requests independently per client, panel and upload name, including failed attempts', function (): void {
    expect($this->upload->getRateLimit())->toBe(60)->and($this->upload->getMetadataRateLimit())->toBe(60);
    $this->upload->rateLimit(1);
    Panel::make('admin')->pages([uploadTestPage($this->upload, Upload::make('images')->scopeUsing(static fn (): string => 'member')->maxSize(1)->rateLimit(1))])->register();
    Panel::make('other')->pages([uploadTestPage($this->upload)])->register();
    $this->post($this->url, $this->target, $this->multipart)->assertUnprocessable();
    $this->post($this->url, $this->target, $this->multipart)->assertTooManyRequests();
    $this->post($this->url, ['component' => 'files.sibling'], $this->multipart)->assertTooManyRequests();
    $this->post($this->url, ['component' => 'files.image'], $this->multipart)->assertUnprocessable();
    $this->post('/other/edit', $this->target, $this->multipart)->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->post($this->url, $this->target, $this->multipart)->assertUnprocessable();
    $this->actingAs(new GenericUser(['id' => 1]))->post($this->url, $this->target, $this->multipart)->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->post($this->url, $this->target, $this->multipart)->assertTooManyRequests();
    $this->actingAs(new GenericUser(['id' => 2]))->post($this->url, $this->target, $this->multipart)->assertUnprocessable();
});

it('omits preview, open, thumbnail and download keys when URL callbacks return no URL', function (?string $url): void {
    $upload = $this->upload
        ->previewUrlUsing(static fn (): ?string => $url)
        ->getOpenableFileUrlUsing(static fn (): ?string => $url)
        ->thumbnailUrlUsing(static fn (): ?string => $url)
        ->getDownloadableFileUrlUsing(static fn (): ?string => $url);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $response = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated();
    $reference = $response->json('reference');
    $metadata = ['reference' => $reference, 'size' => strlen($this->png), 'mimeType' => 'image/png'];
    $response->assertExactJson($metadata);
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertExactJson($metadata);
})->with([null, '', ' ']);

it('returns a thumbnail independently of the full preview and allows `thumbnailUrlUsing()` to be replaced and cleared', function (): void {
    $upload = $this->upload
        ->thumbnailUrlUsing(static fn (): never => throw new RuntimeException('Replaced callback ran.'))
        ->thumbnailUrlUsing(static fn (string $reference): string => '/thumbnail/' . $reference);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $response = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated();
    $reference = $response->json('reference');
    $response->assertJsonPath('thumbnailUrl', '/thumbnail/' . $reference)->assertJsonMissingPath('previewUrl');

    $upload->previewUrlUsing(static fn (): string => '/full')->thumbnailUrlUsing(null);
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertJsonPath('previewUrl', '/full')->assertJsonMissingPath('thumbnailUrl');
});

it('returns an independent `openUrl` from `getOpenableFileUrlUsing()` for checked files and allows replacing and clearing it', function (): void {
    $upload = $this->upload
        ->getOpenableFileUrlUsing(static fn (): never => throw new RuntimeException('Replaced callback ran.'))
        ->getOpenableFileUrlUsing(static fn (FileUpload $component, string $disk, string $file, string $reference, int $size, string $mimeType): string => "/{$component->getName()}/{$disk}/{$file}?reference={$reference}&size={$size}&type={$mimeType}");
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $response = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated();
    $reference = $response->json('reference');
    $path = Storage::disk('local')->allFiles()[0];
    $url = "/document/local/{$path}?reference={$reference}&size=" . strlen($this->png) . '&type=image/png';
    $response->assertJsonPath('openUrl', $url)->assertJsonMissingPath('previewUrl');
    $upload->previewUrlUsing(static fn (): string => '/preview');
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertJsonPath('openUrl', $url)->assertJsonPath('previewUrl', '/preview');
    $upload->getOpenableFileUrlUsing(null);
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertJsonMissingPath('openUrl');
});

it('keeps temporary references bound to the original scope, panel, name and expiry', function (): void {
    $this->freezeTime();
    $member = 'one';
    $scope = static function () use (&$member): string {
        return $member;
    };
    $upload = Upload::make('documents')->scopeUsing($scope)->maxSize(1)->expiresAfter(30);
    Panel::make('admin')->pages([uploadTestPage($upload, Upload::make('images')->scopeUsing($scope)->maxSize(1)), uploadTestPage($upload, slug: 'create')])->register();
    Panel::make('other')->pages([uploadTestPage($upload)])->register();

    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $this->postJson($this->url, ['component' => 'files.image', 'reference' => $reference], $this->metadata)->assertNotFound();
    $this->postJson($this->url, ['component' => 'files.sibling', 'reference' => $reference], $this->metadata)->assertNotFound();
    $this->postJson('/admin/create', $this->target + compact('reference'), $this->metadata)->assertNotFound();
    $this->postJson('/other/edit', $this->target + compact('reference'), $this->metadata)->assertNotFound();
    $member = 'two';
    $this->postJson($this->url, $this->target + ['reference' => $reference, 'scope' => 'one'], $this->metadata)->assertNotFound();
    $bound = boundTestUpload();
    expect(static fn () => $bound->temporaryFile($reference))->toThrow(HttpResponseException::class);
    expect(static fn () => $bound->store($reference))->toThrow(HttpResponseException::class);
    $member = ' ';
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertForbidden();
    $member = 'one';
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk();
    $this->travel(30)->seconds();
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertNotFound();
    $extended = preg_replace('/^tmp:\d+/', 'tmp:' . now()->addHour()->getTimestamp(), $reference);
    $this->postJson($this->url, $this->target + ['reference' => $extended], $this->metadata)->assertNotFound();
    Storage::disk('local')->assertCount('filament-uploads', 1);
});

it('rejects missing, empty, misleading and oversized files before storage', function (): void {
    Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
    $this->post($this->url, $this->target, $this->multipart)->assertUnprocessable();
    $this->post($this->url, $this->target + ['file' => [UploadedFile::fake()->create('test')]], $this->multipart)->assertUnprocessable();
    $this->post($this->url, $this->target + [
        'file' => UploadedFile::fake()->createWithContent('photo.png', $this->png),
        'other' => UploadedFile::fake()->createWithContent('extra.png', $this->png),
    ], $this->multipart)->assertUnprocessable();
    $this->post($this->url, $this->target + ['file' => new UploadedFile('', 'test.png', error: UPLOAD_ERR_INI_SIZE, test: true)], $this->multipart)->assertStatus(413);
    $this->post($this->url, $this->target, [...$this->multipart, 'Content-Length' => 65 * 1024 + 1])->assertStatus(413);

    foreach (['', 'Not an image', str_pad($this->png, 1025)] as $contents) {
        $file = UploadedFile::fake()->createWithContent('claimed.png', $contents)->mimeType('image/png')->size(1);
        $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertUnprocessable();
    }
    $this->postJson($this->url . '?reference=ignored', $this->target, $this->metadata)->assertUnprocessable();
    $this->postJson($this->url, $this->target + ['reference' => str_repeat('a', 64 * 1024)], $this->metadata)->assertStatus(413);
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('can retry after the temporary disk refuses a write without issuing a link', function (): void {
    $previews = 0;
    $upload = $this->upload->previewUrlUsing(static function () use (&$previews): string {
        $previews++;

        return '/preview';
    });
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $disk = Storage::disk('local');
    $failure = Mockery::mock(Filesystem::class);
    $failure->expects('exists')->andReturnFalse();
    $failure->expects('put')->with(Mockery::type('string'), Mockery::on(fn ($stream): bool => stream_get_contents($stream) === $this->png), ['visibility' => 'private', 'mimetype' => 'image/png'])->andReturnFalse();
    Storage::set('local', $failure);
    $file = UploadedFile::fake()->createWithContent('photo.txt', $this->png);
    $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertServerError()->assertExactJson(['message' => 'Could not store the file.']);
    expect($previews)->toBe(0);
    Storage::set('local', $disk);
    $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->assertJsonPath('previewUrl', '/preview');
    $disk->assertCount('filament-uploads', 1);
});

it('checks `acceptUsing()` before writing or linking temporary and existing files', function (): void {
    $allowed = true;
    $png = $this->png;
    $upload = $this->upload
        ->acceptUsing(static function (Context $context, string $contents, string $mimeType) use (&$allowed, $png): bool {
            expect($context->get('draft'))->toBeNull();

            return $allowed && $mimeType === 'image/png' && $contents === $png;
        })
        ->resolveExistingUsing(static fn (): string => 'receipt.png');
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $disk = Storage::disk('local');
    $file = UploadedFile::fake()->createWithContent('receipt.png', $png . 'extra');
    $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertUnprocessable();
    $disk->assertDirectoryEmpty('/');
    $file = UploadedFile::fake()->createWithContent('receipt.png', $png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $disk->put('receipt.png', $png);
    $bound = boundTestUpload();
    expect($bound->store('saved'))->toBe('receipt.png');
    $allowed = false;

    foreach ([$reference, 'saved'] as $value) {
        $this->postJson($this->url, $this->target + ['reference' => $value], $this->metadata)->assertNotFound();
        expect(static fn () => $bound->store($value))->toThrow(HttpResponseException::class);
    }
    expect(static fn () => $bound->temporaryFile($reference))->toThrow(HttpResponseException::class);
    $disk->assertDirectoryEmpty('uploads');
});

it('copies only the bytes inspected by `store()` even if the temporary file changes', function (): void {
    Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $bound = boundTestUpload();
    $temporary = $bound->temporaryFile($reference);
    $disk = Storage::disk($temporary['disk']);
    $png = $this->png;
    $this->upload->acceptUsing(static function (string $contents) use ($disk, $temporary, $png): bool {
        $disk->put($temporary['path'], 'changed');

        return $contents === $png;
    });

    $path = boundTestUpload()->store($reference);
    expect($disk->get($temporary['path']))->toBe('changed')
        ->and($disk->get($path))->toBe($png);
});

it('uses detected extensions and the default disk, root directory and private visibility when storage settings are cleared', function (string $contents, string $mimeType, string $extension): void {
    $replaced = static fn (): never => throw new RuntimeException('A replaced callback ran.');
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes([$mimeType])->maxSize(1)
        ->disk($replaced)->directory($replaced)->visibility($replaced)->getUploadedFileNameForStorageUsing($replaced)
        ->disk(null)->directory(null)->visibility(null)->getUploadedFileNameForStorageUsing(null);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $file = UploadedFile::fake()->createWithContent('original.php', $contents)->mimeType('image/png');
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->assertJsonPath('mimeType', $mimeType)->json('reference');
    $path = boundTestUpload()->store($reference);
    expect($path)->toMatch('~^[a-f0-9]{64}' . preg_quote($extension, '~') . '$~')
        ->and(Storage::disk('local')->getVisibility($path))->toBe('private');
})->with([
    ["\xff\xd8\xff\xe0\x00\x10JFIF\x00", 'image/jpeg', '.jpg'],
    ["GIF89a\x01\x00\x01\x00", 'image/gif', '.gif'],
    ["RIFF\x10\x00\x00\x00WEBPVP8 ", 'image/webp', '.webp'],
    ["%PDF-1.7\n", 'application/pdf', '.pdf'],
    ['receipt', 'text/plain', '.txt'],
    ['{"receipt":42}', 'application/json', '.json'],
    ['BM' . pack('VvvVVVVvv', 58, 0, 0, 54, 40, 1, 1, 1, 24) . str_repeat("\0", 28), 'image/bmp', '.bmp'],
    ["\0\0\0\x18ftypavif\0\0\0\0avifmif1", 'image/avif', '.avif'],
    ["\0\0\1\0\1\0\x10\x10\0\0\1\0\x20\0" . pack('VV', 16, 22) . str_repeat("\0", 16), 'image/vnd.microsoft.icon', '.ico'],
    ['<html><title>Receipt</title></html>', 'text/html', ''],
]);

it('uses `getUploadedFileNameForStorageUsing()` only for checked new copies and refuses to overwrite a destination', function (): void {
    $calls = [];
    $upload = $this->upload
        ->getUploadedFileNameForStorageUsing(static fn (): never => throw new RuntimeException('Replaced callback ran.'))
        ->getUploadedFileNameForStorageUsing(static function (Context $context, string $reference, string $mimeType, int $size) use (&$calls): string {
            $calls[] = [$context->request->query('album'), $reference, $mimeType, $size];

            return 'photo-July_4-2026';
        })
        ->directory('albums')
        ->resolveExistingUsing(static fn (string $reference): ?string => $reference === 'prior' ? 'old.png' : null);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $disk = Storage::disk('local');
    $disk->put('old.png', $this->png);
    $file = UploadedFile::fake()->createWithContent('receipt.php', $this->png);
    $reference = $this->post($this->url . '?album=42', $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $bound = boundTestUpload();
    $bound->resolve($reference);
    expect($bound->store('prior'))->toBe('old.png');
    expect(static fn () => $bound->store('tmp:invalid'))->toThrow(HttpResponseException::class);
    expect($calls)->toBeEmpty();
    $path = $bound->store($reference);
    expect($path)->toBe('albums/photo-July_4-2026.png')
        ->and($disk->get($path))->toBe($this->png)
        ->and($calls)->toBe([['42', $reference, 'image/png', strlen($this->png)]]);
    $disk->put($path, 'already saved');
    expect(static fn () => $bound->move($reference))->toThrow(HttpResponseException::class);
    expect($disk->get($path))->toBe('already saved')->and($bound->contents($reference))->toBe($this->png);
    $upload->getUploadedFileNameForStorageUsing(null);
    expect(boundTestUpload()->store($reference))->toMatch('~^albums/[a-f0-9]{64}\.png$~');
});

it('accepts only simple ASCII filename stems from `getUploadedFileNameForStorageUsing()`', function (): void {
    $name = null;
    $this->upload->getUploadedFileNameForStorageUsing(static function () use (&$name) {
        return $name;
    });
    Panel::make('admin')->pages([uploadTestPage($this->upload)])->register();
    $file = UploadedFile::fake()->createWithContent('receipt.png', $this->png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $bound = boundTestUpload();

    foreach ([null, 42, '', '-start', '_start', 'photo.png', '../file', 'a/b', 'a\\b', 'é', "a\n", str_repeat('x', 129)] as $name) {
        expect(static fn () => $bound->store($reference))->toThrow(LogicException::class);
    }
    Storage::disk('local')->assertDirectoryEmpty('uploads');
    $name = '1';
    expect($bound->store($reference))->toBe('uploads/1.png');
    $name = str_repeat('a', 128);
    expect($bound->move($reference))->toBe("uploads/{$name}.png");
});

it('evaluates storage settings only when needed, defaults to public visibility on the `public` disk and checks the resolved destination', function (): void {
    $archive = Storage::fake('public');
    $directory = 'records/42';
    $upload = $this->upload
        ->disk(static fn (Request $request): string => $request->query('team') === '42' ? 'public' : 'local')
        ->directory(static function (Context $context) use (&$directory): string {
            expect($context->get('draft'))->toBeNull();

            return $directory;
        })
        ->resolveExistingUsing(static fn (): string => 'existing.png');
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $file = UploadedFile::fake()->createWithContent('photo.php', $this->png);
    $reference = $this->post($this->url . '?team=42', $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $bound = boundTestUpload();
    $path = $bound->store($reference);
    expect($path)->toMatch('~^records/42/[a-f0-9]{64}\.png$~')
        ->and($archive->get($path))->toBe($this->png)
        ->and($archive->getVisibility($path))->toBe('public');
    $directory = 'filament-uploads/records';
    expect(static fn () => $bound->store($reference))->toThrow(LogicException::class);
    $archive->put('existing.png', $this->png);
    $this->postJson($this->url . '?team=42', $this->target + ['reference' => 'saved'], $this->metadata)->assertOk();
    $this->postJson($this->url, $this->target + ['reference' => 'saved'], $this->metadata)->assertNotFound();
    $archive->assertCount('records/42', 1);
});

it('requires non-copying read-through disks before inspecting temporary or existing files', function (): void {
    $migration = ['driver' => 'read-through', 'primary' => 'local', 'fallback' => 'archive'];
    config([
        'filesystems.disks.archive.driver' => 'local',
        'filesystems.disks.migration' => $migration,
        'filesystems.disks.scoped' => ['driver' => 'scoped', 'disk' => 'migration', 'prefix' => 'team'],
        'filesystems.disks.nested' => ['driver' => 'read-through', 'primary' => 'local', 'fallback' => $migration, 'copy' => false],
        'filesystems.disks.safe' => [...$migration, 'copy' => false],
    ]);
    $archive = Storage::fake('archive');
    $archive->put('picture.png', $this->png);
    $resolve = static fn (): string => 'picture.png';

    foreach (['migration', 'scoped', 'nested'] as $disk) {
        expect(fn () => (clone $this->upload)->temporaryDisk($disk)->validate())->toThrow(LogicException::class, 'copy');
        expect(fn () => (clone $this->upload)->disk($disk)->resolveExistingUsing($resolve)->validate())->toThrow(LogicException::class, 'copy');
    }

    $disk = 'migration';
    $upload = $this->upload->disk(static function () use (&$disk): string {
        return $disk;
    })->resolveExistingUsing($resolve)->acceptUsing(static fn (): bool => false);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    $this->postJson($this->url, $this->target + ['reference' => 'saved'], $this->metadata)->assertServerError();
    $disk = 'safe';
    $this->postJson($this->url, $this->target + ['reference' => 'saved'], $this->metadata)->assertNotFound();
    $upload->acceptUsing(null);
    $this->postJson($this->url, $this->target + ['reference' => 'saved'], $this->metadata)->assertOk();
    Storage::disk('local')->assertMissing('picture.png');
});

it('hands off a temporary file and retries a failed permanent copy on a subsequent submit', function (): void {
    config(['filesystems.disks.staging.driver' => 'local', 'filesystems.disks.archive.driver' => 'local']);
    $temporary = Storage::fake('staging');
    $permanent = Storage::fake('archive');
    $upload = $this->upload->temporaryDisk('staging')->disk('archive')->directory('pictures/team')->visibility('public');
    $paths = [];
    $this->target = ['component' => 'form.picture'];
    $form = Form::make('form')->schema([TextInput::make('picture')->upload($upload)->required()])
        ->submitUsing(static function (Context $context, array $data) use (&$paths): void {
            $paths[] = $context->upload('form.picture')->store($data['picture']);
        });
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('photo.png', $this->png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $bound = boundTestUpload();
    $handoff = $bound->temporaryFile($reference);
    expect($handoff['disk'])->toBe('staging')
        ->and($temporary->get($handoff['path']))->toBe($this->png);

    $failure = Mockery::mock(Filesystem::class);
    $failure->expects('exists')->andReturnFalse();
    $failure->expects('put')->with(Mockery::type('string'), Mockery::on(fn ($stream): bool => stream_get_contents($stream) === $this->png), ['visibility' => 'public', 'mimetype' => 'image/png'])->andReturnFalse();
    Storage::set('archive', $failure);
    $submit = ['component' => 'form', 'method' => 'submit', 'state' => ['picture' => $reference]];
    $this->postJson('/admin/edit', $submit)->assertServerError()->assertExactJson(['message' => 'Could not store the file.']);
    Storage::set('archive', $permanent);
    $this->postJson('/admin/edit', $submit)->assertOk();
    $this->postJson('/admin/edit', $submit)->assertOk();
    expect($paths[0])->toMatch('~^pictures/team/[a-f0-9]{64}\.png$~')->not->toBe($paths[1])
        ->and($permanent->get($paths[0]))->toBe($this->png)
        ->and($permanent->getVisibility($paths[0]))->toBe('public');
    $temporary->assertExists($handoff['path']);
    $temporary->put($handoff['path'], 'replaced');
    $this->postJson('/admin/edit', $submit)->assertNotFound();
    $permanent->assertCount('pictures/team', 2);
});

it('rechecks field access and file availability after a successful lookup before submission', function (): void {
    $editable = true;
    $scope = static function () use (&$editable): ?string {
        return $editable ? 'member:expense:42' : null;
    };
    $upload = Upload::make('documents')->scopeUsing($scope)->maxSize(1);
    $this->target = ['component' => 'form.picture'];
    $form = Form::make('form')->schema([TextInput::make('picture')->upload($upload)->required()])
        ->submitUsing(static fn (Context $context, array $data): string => $context->upload('form.picture')->store($data['picture']));
    Panel::make('admin')->pages([Page::make('edit')->content([$form])])->register();
    $file = UploadedFile::fake()->createWithContent('picture.png', $this->png);
    $reference = $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertCreated()->json('reference');
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk();
    $submit = ['component' => 'form', 'method' => 'submit', 'state' => ['picture' => $reference, 'editable' => true]];
    $editable = false;
    $this->postJson('/admin/edit', $submit)->assertForbidden();
    $this->post($this->url, $this->target + compact('file'), $this->multipart)->assertForbidden();
    $editable = true;
    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk();
    Storage::disk('local')->deleteDirectory('filament-uploads');
    $this->postJson('/admin/edit', $submit)->assertNotFound();
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('authorizes existing references before URLs and submission and never uses them for temporary handoff', function (): void {
    $allowed = true;
    $previews = 0;
    $upload = $this->upload
        ->resolveExistingUsing(static function (string $reference, string $scope) use (&$allowed): ?string {
            if (! $allowed || $scope !== 'member') {
                return null;
            }

            return match ($reference) {
                'asset-42' => 'records/logo.txt',
                'invalid' => '../records/logo.txt',
                'reserved' => 'filament-uploads/private',
                default => null,
            };
        })
        ->previewUrlUsing(static function (Context $context, string $reference, string $file) use (&$previews): string {
            $previews++;
            expect($file)->toBe('records/logo.txt')
                ->and($context->get('draft'))->toBeNull();

            return '/preview/' . $reference;
        })
        ->thumbnailUrlUsing(static fn (string $disk, string $file, int $size, string $mimeType): string => "/thumbnail/{$disk}/{$file}?size={$size}&type={$mimeType}")
        ->getDownloadableFileUrlUsing(static fn (string $reference): string => '/download/' . $reference);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    Storage::disk('local')->put('records/logo.txt', $this->png);
    Storage::disk('local')->put('filament-uploads/private', $this->png);

    $this->postJson($this->url, $this->target + ['reference' => 'asset-42'], $this->metadata)->assertOk()->assertExactJson([
        'reference' => 'asset-42', 'size' => strlen($this->png), 'mimeType' => 'image/png',
        'thumbnailUrl' => '/thumbnail/local/records/logo.txt?size=' . strlen($this->png) . '&type=image/png',
        'previewUrl' => '/preview/asset-42', 'downloadUrl' => '/download/asset-42',
    ]);
    $bound = boundTestUpload();
    expect($bound->resolve('asset-42')['previewUrl'])->toBe('/preview/asset-42');
    expect($bound->store('asset-42'))->toBe('records/logo.txt');
    expect(static fn () => $bound->temporaryFile('asset-42'))->toThrow(HttpResponseException::class);

    foreach (['records/logo.txt', 'invalid', 'reserved', 'tmp:asset-42'] as $reference) {
        $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertNotFound();
    }
    $allowed = false;
    $this->postJson($this->url, $this->target + ['reference' => 'asset-42'], $this->metadata)->assertNotFound();
    expect(static fn () => $bound->store('asset-42'))->toThrow(HttpResponseException::class);
    expect($previews)->toBe(2);
});

it('preserves significant whitespace in JSON references despite native input trimming', function (): void {
    $reference = '  receipt 42 ';
    $upload = $this->upload->resolveExistingUsing(static fn (string $reference): ?string => $reference === '  receipt 42 ' ? 'receipt' : null);
    Panel::make('admin')->pages([uploadTestPage($upload)])->register();
    Storage::disk('local')->put('receipt', $this->png);

    $this->postJson($this->url, $this->target + compact('reference'), $this->metadata)->assertOk()->assertJsonPath('reference', $reference);
    $this->postJson($this->url, $this->target + ['reference' => trim($reference)], $this->metadata)->assertNotFound();
    $this->postJson($this->url, $this->target + ['reference' => '   '], $this->metadata)->assertUnprocessable();
});

it('leaves other panels free to use the former upload path in either order', function (bool $uploadFirst): void {
    $uploads = Panel::make('admin')->pages([uploadTestPage($this->upload)]);
    $pages = Panel::make('staff')->path('admin/uploads')->pages([Page::make('documents')]);

    ($uploadFirst ? $uploads : $pages)->register();
    ($uploadFirst ? $pages : $uploads)->register();
    expect(Route::getRoutes()->get('POST')['admin/uploads/documents']->getName())->toBe('filament.staff.pages.documents.methods');
})->with(['upload first' => true, 'page first' => false]);

it('rejects invalid upload configurations before registration without reserving routes', function (): void {
    $upload = static fn (string $name = 'docs'): Upload => Upload::make($name)->scopeUsing(static fn (): never => throw new RuntimeException('Not during registration.'));
    config([
        'filesystems.disks.publicS3' => ['driver' => 's3', 'bucket' => 'assets', 'visibility' => 'public'],
        'filesystems.disks.publicAcl' => ['driver' => 'S3', 'bucket' => 'assets', 'options' => ['ACL' => 'public-read']],
        'filesystems.disks.emptyS3' => ['driver' => 's3', 'bucket' => ''],
    ]);

    foreach ([
        $upload('../name'),
        $upload()->maxSize(0),
        $upload()->maxSize(intdiv(PHP_INT_MAX, 1024)),
        $upload()->acceptedFileTypes([]),
        $upload()->acceptedFileTypes(['image/*']),
        $upload()->maxSize(1)->minSize(0),
        $upload()->maxSize(1)->minSize(2),
        $upload()->maxSize(32)->chunkSize(0),
        $upload()->maxSize(32)->chunkSize(32),
        $upload()->maxSize(65)->chunkSize(2),
        $upload()->temporaryDisk('public'),
        $upload()->expiresAfter(0),
        $upload()->direct(),
        $upload()->direct()->temporaryDisk('publicS3'),
        $upload()->temporaryDisk('publicAcl'),
        $upload()->direct()->temporaryDisk('emptyS3'),
        $upload()->rateLimit(0),
        $upload()->metadataRateLimit(-1),
        $upload()->disk('missing'),
        $upload()->visibility('unknown'),
        $upload()->directory('../other'),
        $upload()->directory('filament-uploads/records'),
    ] as $invalid) {
        expect(static fn () => Panel::make('admin')->pages([uploadTestPage($invalid)])->register())->toThrow(LogicException::class);
    }

    $this->postJson($this->url)->assertNotFound();
    Panel::make('admin')->pages([uploadTestPage($this->upload), Page::make('uploads/documents')])->register();
    $this->postJson('/admin/uploads/documents', $this->target, $this->metadata)->assertNotFound();
    expect(Route::has('filament.admin.uploads.documents'))->toBeFalse();

    Route::post('/staff/uploads/documents', static fn (): string => 'original');
    Panel::make('staff')->pages([uploadTestPage($this->upload)])->register();
    $this->postJson('/staff/uploads/documents')->assertOk()->assertContent('original');
});
