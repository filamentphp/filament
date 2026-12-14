<?php

namespace App\Filament;

use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\FileUploadImage;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Upload;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** @phpstan-type NamedFile array{reference: string, name: string} */
class FileUploads extends Page
{
    public Upload $photos;

    public Upload $documents;

    public function __construct(?string $slug = null)
    {
        parent::__construct($slug);

        $scope = static fn (Request $request): string => $request->session()->getId();
        $link = static function (string $disk, string $path, string $mimeType, string $disposition = 'inline'): string {
            $storage = Storage::disk($disk);

            return $storage instanceof AwsS3V3Adapter
                ? $storage->temporaryUrl($path, now()->addMinutes(5), ['ResponseContentType' => $mimeType, 'ResponseContentDisposition' => $disposition])
                : URL::temporarySignedRoute('storage.local', now()->addMinutes(5), ['path' => $path], absolute: false);
        };
        $direct = Config::boolean('filesystems.demo_s3');
        $this->photos = Upload::make('photos', 2 * 1024 * 1024, $scope, ['image/jpeg', 'image/png', 'image/webp'])
            ->previewUrlUsing($link);
        $this->documents = Upload::make('documents', 8 * 1024 * 1024, $scope, ['application/pdf'], chunkBytes: $direct ? 5 * 1024 * 1024 : null)
            ->temporaryStorage($direct ? 's3' : 'local')
            ->direct($direct)
            ->previewUrlUsing($link)
            ->downloadUrlUsing(static fn (string $disk, string $path, string $mimeType): string => $link($disk, $path, $mimeType, 'attachment'));

        foreach ([$this->photos, $this->documents] as $upload) {
            $pathsKey = $this->pathsKey($upload);
            $upload->storage(directory: $upload->getName())
                ->resolveExistingUsing(static function (Request $request, string $reference) use ($pathsKey): ?string {
                    $paths = $request->session()->get($pathsKey);

                    return is_array($paths) && is_string($paths[$reference] ?? null) ? $paths[$reference] : null;
                });
        }
    }

    public function getTitle(): string
    {
        return 'File uploads';
    }

    protected function pathsKey(Upload $upload): string
    {
        return $upload === $this->photos ? 'photo-paths' : 'document-paths';
    }

    public function getSchema(): Schema
    {
        return Schema::make()->components([
            Section::make('Profile photos')
                ->description('Crop your avatar and arrange your gallery. Photos are saved for this browser session.')
                ->schema([
                    Form::make('profile')
                        ->submitActionLabel('Save photos')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('profile', []))
                        ->schema([
                            FileUpload::make('avatar')
                                ->upload($this->photos)
                                ->withFileNames()
                                ->layout('avatar')
                                ->openable()
                                ->image(FileUploadImage::make(editor: true, circle: true, aspectRatio: 1, resizeWidth: 256)),
                            FileUpload::make('gallery')
                                ->upload($this->photos)
                                ->withFileNames()
                                ->multiple()
                                ->maxFiles(4)
                                ->reorderable()
                                ->openable()
                                ->image(FileUploadImage::make(editor: true, importSvg: true, aspectRatio: 1, aspectRatioOptions: [4 / 3, 16 / 9], resizeWidth: 480)),
                        ])
                        ->submitUsing($this->saveFiles(...)),
                ]),
            Section::make('Attachments')
                ->description('Keep up to three PDFs with your profile.')
                ->schema([
                    Form::make('documents')
                        ->submitActionLabel('Save documents')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('documents', []))
                        ->schema([
                            FileUpload::make('documents')
                                ->upload($this->documents)
                                ->multiple()
                                ->maxFiles(3)
                                ->withFileNames()
                                ->reorderable()
                                ->previewable(false)
                                ->openable()
                                ->downloadable(),
                        ])
                        ->submitUsing($this->saveFiles(...)),
                ]),
        ]);
    }

    /** @param array{avatar?: ?NamedFile, gallery?: list<NamedFile>, documents?: list<NamedFile>} $data */
    protected function saveFiles(Context $context, Form $component, array $data): void
    {
        $form = $component->getKey();
        [$upload, $field] = $form === 'profile' ? [$this->photos, 'gallery'] : [$this->documents, 'documents'];
        $paths = [];
        $store = static function (string $name, string $source) use ($context, $form, &$paths): string {
            $path = $context->upload("{$form}.{$name}")->store($source);
            $reference = basename($path);
            $paths[$reference] = $path;

            return $reference;
        };

        if (isset($data['avatar'])) {
            $data['avatar']['reference'] = $store('avatar', $data['avatar']['reference']);
        }

        foreach ($data[$field] ?? [] as $index => $file) {
            $data[$field][$index]['reference'] = $store($field, $file['reference']);
        }

        $context->request->session()->put([$form => $data, $this->pathsKey($upload) => $paths]);
    }
}
