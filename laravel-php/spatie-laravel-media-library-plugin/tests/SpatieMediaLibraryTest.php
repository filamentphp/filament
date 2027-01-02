<?php

use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\SpatieMediaLibraryRichEditor;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\SpatieMediaLibraryImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\SpatieLaravelMediaLibraryPlugin\Tests\Product;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Testing\TestPage;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\AssertionFailedError;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\ResponsiveImages\Jobs\GenerateResponsiveImagesJob;

use function Filament\Testing\page;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->local = Storage::fake('local');
    $this->public = Storage::fake('public');
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $this->multipart = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'];

    Panel::make('app')->resources([
        Resource::make(Product::class)
            ->relationships(['media'])
            ->form(Schema::make()->components([
                TextInput::make('name')->required(),
                SpatieMediaLibraryFileUpload::make('images')->collection('product-images')->multiple()->maxFiles(5)->reorderable()->conversion('thumb'),
            ]))
            ->infolist(Schema::make()->components([
                TextEntry::make('name'),
                SpatieMediaLibraryImageEntry::make('images')->collection('product-images'),
            ]))
            ->table(Table::make()->columns([
                TextColumn::make('name'),
                SpatieMediaLibraryImageColumn::make('thumbnail')->collection('product-images')->conversion('thumb')->limit(1),
            ]))
            ->actions([CreateAction::make(), EditAction::make()])
            ->pages([
                'index' => ListRecords::route('/'),
                'create' => CreateRecord::route('/create'),
                'view' => ViewRecord::route('/{record}'),
                'edit' => EditRecord::route('/{record}/edit'),
            ]),
    ])->register();
});

function uploadImage(mixed $test, string $url, string $component, string $name = 'photo.png'): string
{
    return $test->post($url, ['component' => $component, 'file' => UploadedFile::fake()->createWithContent($name, $test->png)], $test->multipart)
        ->assertCreated()
        ->json('reference');
}

/**
 * Fills file references, which the page helper can't fill yet, into the page's only form.
 *
 * @param  array<string, mixed>  $state
 */
function fillFiles(TestPage $page, array $state): TestPage
{
    (function () use ($state): void {
        $form = array_key_first($this->forms);

        foreach ($state as $name => $value) {
            $this->changes[$form][$name] = $this->forms[$form]['props']['state'][$name] ?? null;
            $this->forms[$form]['props']['state'][$name] = $value;
        }
    })->call($page);

    return $page;
}

function addImage(Product $product, string $name, string $collection = 'product-images'): Media
{
    return $product->addMediaFromString(test()->png)->usingName($name)->usingFileName("{$name}.png")->toMediaCollection($collection);
}

/** @return list<string> */
function productImages(Product $product): array
{
    return $product->fresh()->getMedia('product-images')->map(static fn (Media $media): string => $media->name)->all();
}

it('creates a product with its uploads as ordered media in the collection', function (): void {
    $first = uploadImage($this, '/app/products/create', 'create.images', 'front.png');
    $second = uploadImage($this, '/app/products/create', 'create.images', 'back.png');

    fillFiles(page($this, '/app/products/create')->fillForm(['name' => 'Lamp']), ['images' => [$second, $first]])
        ->submitForm()
        ->assertHasNoFormErrors();

    $product = Product::sole();
    $media = $product->getMedia('product-images');

    expect($media)->toHaveCount(2)
        ->and($media->pluck('disk')->unique()->all())->toBe(['public'])
        ->and($media->pluck('order_column')->all())->toBe([1, 2])
        ->and($this->public->exists($media[0]->getPathRelativeToRoot()))->toBeTrue()
        ->and($media[0]->file_name)->toMatch('~^[a-f0-9]{64}\.png$~')
        ->and($media[0]->hasGeneratedConversion('thumb'))->toBeTrue();
});

it('edits media: keeps, reorders and adds files, and deletes removed media only once the record saves', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $back = addImage($product, 'back');
    $side = addImage($product, 'side');
    $manual = addImage($product, 'manual', 'manuals');

    $edit = page($this, "/app/products/{$product->id}/edit")
        ->assertOk()
        ->assertSchemaStateSet(['images' => [$front->uuid, $back->uuid, $side->uuid]]);

    $added = uploadImage($this, "/app/products/{$product->id}/edit", 'edit.images', 'top.png');

    fillFiles($edit, ['images' => [$side->uuid, $added, $front->uuid]]);

    // Removing a file in the form doesn't delete it before the record saves.
    expect(Media::find($back->id))->not->toBeNull();

    $edit->submitForm()->assertHasNoFormErrors();

    expect(productImages($product))->toMatchArray([0 => 'side', 2 => 'front'])
        ->and(productImages($product)[1])->toMatch('~^[a-f0-9]{64}$~')
        ->and(Media::find($back->id))->toBeNull()
        ->and($this->public->exists($back->getPathRelativeToRoot()))->toBeFalse()
        ->and(Media::find($manual->id))->not->toBeNull();
});

it('rejects media of another record or collection and keeps the media when the save fails', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $manual = addImage($product, 'manual', 'manuals');
    $other = Product::query()->forceCreate(['name' => 'Desk']);
    $foreign = addImage($other, 'desk');

    foreach ([$manual->uuid, $foreign->uuid] as $uuid) {
        fillFiles(page($this, "/app/products/{$product->id}/edit"), ['images' => [$front->uuid, $uuid]])
            ->submitForm()
            ->assertHasFormErrors(['images']);
    }

    expect(productImages($product))->toBe(['front'])
        ->and($other->fresh()->getMedia('product-images'))->toHaveCount(1);
});

it('keeps existing media and removes the files of new media when the save rolls back', function (string $collection, bool $multiple): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front', $collection);
    $fails = true;

    Panel::make('catalog')->pages([Page::make('product')->content([
        Form::make('product')
            ->subject(static fn (): Product => $product)
            ->persistence(ModelPersistence::make()
                ->authorizeUsing(static fn (): bool => true)
                ->afterUpdate(static function () use (&$fails): void {
                    if ($fails) {
                        throw new RuntimeException('The save failed.');
                    }
                }))
            ->schema([SpatieMediaLibraryFileUpload::make('images')->collection($collection)->multiple($multiple)]),
    ])])->register();

    $submit = function () use ($multiple): TestPage {
        $added = uploadImage($this, '/catalog/product', 'product.images');

        return fillFiles(page($this, '/catalog/product'), ['images' => $multiple ? [$added] : $added])->submitForm();
    };

    expect($submit)->toThrow(AssertionFailedError::class, 'RuntimeException: The save failed.')
        ->and($product->fresh()->getMedia($collection)->pluck('name')->all())->toBe(['front'])
        ->and($this->public->exists($front->getPathRelativeToRoot()))->toBeTrue()
        ->and($this->public->allFiles())->each->toStartWith("{$front->id}/");

    // Once the save commits, the new file replaces the old one.
    $fails = false;
    $submit()->assertHasNoFormErrors();

    expect($product->fresh()->getMedia($collection)->pluck('id')->all())->toHaveCount(1)->not->toContain($front->id)
        ->and($this->public->exists($front->getPathRelativeToRoot()))->toBeFalse();
})->with(['a collection' => ['product-images', true], 'a single-file collection' => ['avatar', false]]);

it('reads existing media under any file name or disk and submits its display name back', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $media = $product->addMediaFromString($this->png)->usingName('Front/back')->usingFileName('front (1).png')->toMediaCollection('product-images', 'local');

    Panel::make('names')->resources([
        Resource::make(Product::class)
            ->form(Schema::make()->components([TextInput::make('name'), SpatieMediaLibraryFileUpload::make('images')->collection('product-images')->multiple()->withFileNames()]))
            ->actions([EditAction::make()])
            ->pages(['edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    $this->postJson("/names/products/{$product->id}/edit", ['component' => 'edit.images', 'reference' => $media->uuid, 'state' => (object) []], ['X-Filament-Upload' => 'metadata'])
        ->assertOk()
        ->assertJsonPath('mimeType', 'image/png');

    page($this, "/names/products/{$product->id}/edit")
        ->assertSchemaStateSet(['images' => [['reference' => $media->uuid, 'name' => 'Front back']]])
        ->fillForm(['name' => 'Desk lamp'])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(Media::find($media->id))->not->toBeNull();
});

it('stores the media options on new media and removes moved temporary files once the save commits', function (): void {
    Bus::fake([GenerateResponsiveImagesJob::class]);
    $product = Product::query()->forceCreate(['name' => 'Lamp']);

    Panel::make('options')->pages([Page::make('product')->content([
        Form::make('product')
            ->subject(static fn (): Product => $product)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([
                SpatieMediaLibraryFileUpload::make('images')
                    ->collection('product-images')
                    ->multiple()
                    ->mediaName(static fn (string $mimeType): string => "Photo ({$mimeType})")
                    ->customProperties(static fn (int $size): array => ['size' => $size])
                    ->customHeaders(['CacheControl' => 'max-age=60'])
                    ->manipulations(['thumb' => ['blur' => [20]]])
                    ->responsiveImages()
                    ->conversionsDisk('local')
                    ->moveFiles(),
            ]),
    ])])->register();

    $added = uploadImage($this, '/options/product', 'product.images');
    fillFiles(page($this, '/options/product'), ['images' => [$added]])->submitForm()->assertHasNoFormErrors();

    $media = $product->fresh()->getMedia('product-images')->sole();
    expect($media->name)->toBe('Photo (image/png)')
        ->and($media->getCustomProperty('size'))->toBe(strlen($this->png))
        ->and($media->getCustomHeaders())->toBe(['ContentType' => 'image/png', 'CacheControl' => 'max-age=60'])
        ->and($media->manipulations)->toBe(['thumb' => ['blur' => [20]]])
        ->and($media->conversions_disk)->toBe('local')
        ->and($this->local->exists($media->getPathRelativeToRoot('thumb')))->toBeTrue()
        ->and(collect($this->local->allFiles())->filter(static fn (string $path): bool => str_starts_with($path, 'filament-uploads/'))->all())->toBe([]);
    Bus::assertDispatched(GenerateResponsiveImagesJob::class);
});

it('shows the ordered media as images in the table and on the view page', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $back = addImage($product, 'back');
    addImage($product, 'manual', 'manuals');
    Media::setNewOrder([$back->id, $front->id]);

    $list = page($this, '/app/products')->assertOk()->response;
    expect($list->json('props.page.schema.0.props.records.0.cells.1.props.items'))->toBe([['src' => "/storage/{$back->id}/conversions/back-thumb.jpg", 'alt' => '']]);

    $view = page($this, "/app/products/{$product->id}")->assertOk()->response;
    expect(array_column($view->json('props.page.schema.1.props.items'), 'src'))->toBe(["/storage/{$back->id}/back.png", "/storage/{$front->id}/front.png"]);
});

it('shows existing media in the form with preview and thumbnail URLs, but not other media', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $manual = addImage($product, 'manual', 'manuals');
    $foreign = addImage(Product::query()->forceCreate(['name' => 'Desk']), 'desk');
    $metadata = fn (string $reference) => $this->postJson("/app/products/{$product->id}/edit", ['component' => 'edit.images', 'reference' => $reference, 'state' => (object) []], ['X-Filament-Upload' => 'metadata']);

    $metadata($front->uuid)->assertOk()
        ->assertJsonPath('mimeType', 'image/png')
        ->assertJsonPath('previewUrl', "/storage/{$front->id}/front.png")
        ->assertJsonPath('thumbnailUrl', "/storage/{$front->id}/conversions/front-thumb.jpg");
    $metadata($manual->uuid)->assertNotFound();
    $metadata($foreign->uuid)->assertNotFound();

    // A create page has no media to show or submit.
    $this->postJson('/app/products/create', ['component' => 'create.images', 'reference' => $front->uuid, 'state' => (object) []], ['X-Filament-Upload' => 'metadata'])->assertNotFound();
    fillFiles(page($this, '/app/products/create')->fillForm(['name' => 'Copy']), ['images' => [$front->uuid]])
        ->submitForm()
        ->assertHasFormErrors(['images']);
});

it("signs private media, or hides it when the disk can't sign URLs", function (bool $serve): void {
    // Laravel's fake disks sign temporary URLs, and a local disk without `'serve' => true` can't.
    config(['filesystems.disks.private' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/unsigned')]]);

    if ($serve) {
        Storage::fake('private');
    }

    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = $product->addMediaFromString($this->png)->usingFileName('front.png')->toMediaCollection('manuals', 'private');

    Panel::make('private')->resources([
        Resource::make(Product::class)
            ->relationships(['media'])
            ->form(Schema::make()->components([SpatieMediaLibraryFileUpload::make('manual')->collection('manuals')->disk('private')]))
            ->infolist(Schema::make()->components([SpatieMediaLibraryImageEntry::make('manual')->collection('manuals')]))
            ->table(Table::make()->columns([SpatieMediaLibraryImageColumn::make('manual')->collection('manuals')]))
            ->actions([EditAction::make()])
            ->pages(['index' => ListRecords::route('/'), 'view' => ViewRecord::route('/{record}'), 'edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    page($this, "/private/products/{$product->id}/edit")->assertOk()->assertSchemaStateSet(['manual' => $front->uuid]);
    $preview = $this->postJson("/private/products/{$product->id}/edit", ['component' => 'edit.manual', 'reference' => $front->uuid, 'state' => (object) []], ['X-Filament-Upload' => 'metadata'])->assertOk()->json('previewUrl');
    $cell = page($this, '/private/products')->response->json('props.page.schema.0.props.records.0.cells.0.props.items.0.src');
    $entry = page($this, "/private/products/{$product->id}")->response->json('props.page.schema.0.props.items.0.src');

    if ($serve) {
        expect([$preview, $cell, $entry])->each->toContain("{$front->id}/front.png")->toContain('expiration=');
    } else {
        // The collection's fallback image shows instead of a permanent URL.
        expect($preview)->toBeNull()
            ->and([$cell, $entry])->each->toBe('/manual.png');
    }
})->with(['signed' => true, 'unsigned' => false]);

it('replaces the single file of a field without `multiple()`, naming the media after the file', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $manual = addImage($product, 'manual', 'manuals');

    Panel::make('single')->resources([
        Resource::make(Product::class)
            ->form(Schema::make()->components([SpatieMediaLibraryFileUpload::make('manual')->collection('manuals')->withFileNames()]))
            ->actions([EditAction::make()])
            ->pages(['edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    $page = page($this, "/single/products/{$product->id}/edit")->assertSchemaStateSet(['manual' => ['reference' => $manual->uuid, 'name' => 'manual']]);
    $added = uploadImage($this, "/single/products/{$product->id}/edit", 'edit.manual');
    fillFiles($page, ['manual' => ['reference' => $added, 'name' => 'Assembly guide.png']])->submitForm()->assertHasNoFormErrors();

    expect($product->fresh()->getMedia('manuals')->pluck('name')->all())->toBe(['Assembly guide']);
});

it('keeps media removed from the state with `deletable(false)`, counting it towards `maxFiles()`', function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    addImage($product, 'back');

    Panel::make('kept')->resources([
        Resource::make(Product::class)
            ->form(Schema::make()->components([SpatieMediaLibraryFileUpload::make('images')->collection('product-images')->multiple()->maxFiles(2)->deletable(false)]))
            ->actions([EditAction::make()])
            ->pages(['edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    $added = uploadImage($this, "/kept/products/{$product->id}/edit", 'edit.images');
    fillFiles(page($this, "/kept/products/{$product->id}/edit"), ['images' => [$front->uuid, $added]])->submitForm()->assertHasFormErrors(['images']);
    fillFiles(page($this, "/kept/products/{$product->id}/edit"), ['images' => [$front->uuid]])->submitForm()->assertHasNoFormErrors();

    expect(productImages($product))->toBe(['front', 'back']);
});

it("filters media, reads every collection and shows the collection's fallback URL", function (): void {
    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $hidden = addImage($product, 'hidden');
    $hidden->setCustomProperty('hidden', true)->save();
    $manual = addImage($product, 'manual', 'manuals');
    $empty = Product::query()->forceCreate(['name' => 'Desk']);

    Panel::make('filtered')->resources([
        Resource::make(Product::class)
            ->relationships(['media'])
            ->form(Schema::make()->components([
                SpatieMediaLibraryFileUpload::make('images')->collection('product-images')->multiple()
                    ->filterMediaUsing(static fn (Collection $media): Collection => $media->reject(static fn (Media $item): bool => $item->getCustomProperty('hidden') === true)),
            ]))
            ->table(Table::make()->columns([
                SpatieMediaLibraryImageColumn::make('all')->allCollections(),
                SpatieMediaLibraryImageColumn::make('manual')->collection('manuals'),
                SpatieMediaLibraryImageColumn::make('own')->collection('product-images')
                    ->filterMediaUsing(static fn (Collection $media, Record $record): Collection => $media->where('model_id', $record->key)),
            ]))
            ->actions([EditAction::make()])
            ->pages(['index' => ListRecords::route('/'), 'edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    fillFiles(page($this, "/filtered/products/{$product->id}/edit")->assertSchemaStateSet(['images' => [$front->uuid]]), ['images' => []])
        ->submitForm()
        ->assertHasNoFormErrors();

    // The hidden image is outside the field, so clearing the field keeps it.
    expect(productImages($product))->toBe(['hidden']);

    $records = collect(page($this, '/filtered/products')->response->json('props.page.schema.0.props.records'))->keyBy('key');
    expect(array_column($records[$product->id]['cells'][0]['props']['items'], 'src'))->toBe(["/storage/{$hidden->id}/hidden.png", "/storage/{$manual->id}/manual.png"])
        ->and($records[$empty->id]['cells'][1]['props']['items'])->toBe([['src' => '/manual.png', 'alt' => '']])
        ->and(array_column($records[$product->id]['cells'][2]['props']['items'], 'src'))->toBe(["/storage/{$hidden->id}/hidden.png"]);
});

it('stores rich editor images as media once the record exists, renders them and deletes removed ones after the save', function (bool $json): void {
    $field = $json ? 'details' : 'description';
    $content = RichContent::make()->json($json)->upload(SpatieMediaLibraryFileAttachmentProvider::make()->collection('description-images'));

    Panel::make('rich')->resources([
        Resource::make(Product::class)
            ->form(Schema::make()->components([
                TextInput::make('name')->required(),
                SpatieMediaLibraryRichEditor::make($field)->richContent($content),
            ]))
            ->infolist(Schema::make()->components([TextEntry::make($field)->richContent($content)]))
            ->actions([CreateAction::make(), EditAction::make()])
            ->pages(['create' => CreateRecord::route('/create'), 'view' => ViewRecord::route('/{record}'), 'edit' => EditRecord::route('/{record}/edit')]),
    ])->register();

    $document = static fn (string ...$ids): array => ['document' => json_encode(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Oak desk lamp']]],
        ...array_map(static fn (string $id): array => ['type' => 'image', 'attrs' => ['id' => $id, 'alt' => 'Lamp']], $ids),
    ]], JSON_THROW_ON_ERROR)];

    $reference = uploadImage($this, '/rich/products/create', "create.{$field}");
    $create = page($this, '/rich/products/create')->fillForm(['name' => 'Lamp']);
    fillFiles($create, [$field => $document($reference)])->submitForm()->assertHasNoFormErrors();

    $product = Product::sole();
    $media = $product->getMedia('description-images')->sole();
    expect(json_encode($product->{$field}))->toContain($media->uuid)->not->toContain('tmp:')
        ->and($this->local->exists($media->getPathRelativeToRoot()))->toBeTrue();

    $view = page($this, "/rich/products/{$product->id}")->assertOk()->response->json('props.page.schema.0.props.items.0.text.html');
    expect($view)->toContain("{$media->id}/{$media->file_name}")->toContain('expiration=');

    $added = uploadImage($this, "/rich/products/{$product->id}/edit", "edit.{$field}");
    fillFiles(page($this, "/rich/products/{$product->id}/edit"), [$field => $document($added)])->submitForm()->assertHasNoFormErrors();

    $replacement = $product->fresh()->getMedia('description-images')->sole();
    expect($replacement->uuid)->not->toBe($media->uuid)
        ->and(json_encode($product->fresh()->{$field}))->toContain($replacement->uuid)
        ->and(Media::find($media->id))->toBeNull();

    // Another product's image in the same collection can't be submitted.
    $foreign = Product::query()->forceCreate(['name' => 'Desk'])->addMediaFromString($this->png)->usingFileName('desk.png')->toMediaCollection('description-images', 'local');
    fillFiles(page($this, "/rich/products/{$product->id}/edit"), [$field => $document($foreign->uuid)])->submitForm()->assertHasFormErrors([$field]);
})->with(['HTML' => false, 'JSON' => true]);

it('shows rich content images on a public disk through permanent URLs', function (): void {
    $content = RichContent::make()->json()->upload(SpatieMediaLibraryFileAttachmentProvider::make()->collection('product-images'));

    Panel::make('public')->resources([
        Resource::make(Product::class)
            ->infolist(Schema::make()->components([TextEntry::make('details')->richContent($content)]))
            ->pages(['view' => ViewRecord::route('/{record}')]),
    ])->register();

    $product = Product::query()->forceCreate(['name' => 'Lamp']);
    $front = addImage($product, 'front');
    $product->forceFill(['details' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['id' => $front->uuid, 'alt' => 'Lamp']]]]])->save();

    expect(page($this, "/public/products/{$product->id}")->assertOk()->response->json('props.page.schema.0.props.items.0.text.html'))
        ->toContain("/storage/{$front->id}/front.png")
        ->not->toContain('expiration=');
});
