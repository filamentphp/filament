<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\RichEditor\TipTapExtensions\ImageExtension;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Localization;
use Filament\Upload;
use Generator;
use Illuminate\Http\Exceptions\HttpResponseException;
use LogicException;

trait HasFileAttachments
{
    protected ?Closure $saveUploadedFileAttachmentUsing = null;

    /** @var bool | Closure(mixed ...): ?bool | null */
    protected bool | Closure | null $hasFileAttachments = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): ?bool | null */
    protected bool | Expression | Closure | null $hasResizableImages = null;

    /** @var string | Expression<string> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $uploadingFileMessage = null;

    public function getUpload(): ?Upload
    {
        return (parent::getUpload() ?? $this->richContent?->getUpload())?->forAttachments($this->hasFileAttachments(...));
    }

    public function saveUploadedFileAttachmentUsing(?Closure $callback): static
    {
        $this->saveUploadedFileAttachmentUsing = $callback;

        return $this;
    }

    public function fileAttachments(bool | Closure | null $condition): static
    {
        $this->hasFileAttachments = $condition;

        return $this;
    }

    public function hasFileAttachments(Context $context, ?bool $default = null): bool
    {
        return $context->getAncestorDrafts() === [] && $this->saveUploadedFileAttachmentUsing !== null && $this->getUpload() !== null
            && ($this->evaluate($this->hasFileAttachments, $context->inside('')) ?? $default ?? $this->hasToolbarButton('attachFiles', $context));
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function resizableImages(bool | Expression | Closure | null $condition = true): static
    {
        $this->hasResizableImages = $condition;

        return $this;
    }

    public function hasResizableImages(Context $context): bool
    {
        return $this->hasResizableImages instanceof Expression
            ? $this->evaluateBoolean($this->hasResizableImages, $context)
            : ($this->evaluate($this->hasResizableImages, $context->inside('')) ?? false);
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function uploadingFileMessage(string | Expression | Closure | null $message): static
    {
        $this->uploadingFileMessage = $message;

        return $this;
    }

    public function getUploadingFileMessage(Context $context): string
    {
        return $this->evaluate($this->uploadingFileMessage, $context->inside('')) ?? Localization::get('filament-forms::components.rich_editor.uploading_file_message');
    }

    /**
     * @param  list<list<string | ToolbarButtonGroup>>  $buttons
     * @return array{fileAttachments?: array<string, mixed>}
     */
    protected function getFileAttachmentProps(Context $context, array $buttons): array
    {
        $upload = $this->getUpload();

        if ($upload === null) {
            return [];
        }

        // A modal draft can't call the page's upload endpoint for metadata.
        $previews = [];

        if ($context->getAncestorDrafts() !== []) {
            $state = $context->get($this->getName());
            $content = $this->getRichContent($context);
            $document = $content->getRenderer(is_array($state) || is_string($state) ? $state : null)->toStorageArray();

            foreach ($this->fileAttachmentIds($document) as $id) {
                if (! array_key_exists($id, $previews)) {
                    $previews[$id] = $content->getFileAttachmentUrl($context, $id);
                }
            }

            $previews = array_filter($previews, ImageExtension::isSafeUrl(...));
        }

        return ['fileAttachments' => [
            'enabled' => $this->hasFileAttachments($context, in_array('attachFiles', $this->getToolbarButtonNames($buttons, $context), true)),
            'resizableImages' => $this->hasResizableImages($context),
            'uploadingFileMessage' => $this->getUploadingFileMessage($context),
            ...($previews === [] ? [] : ['previews' => (object) $previews]),
            'acceptedFileTypes' => $upload->getAcceptedFileTypes(),
            'minSize' => $upload->getMinSize(),
            'maxSize' => $upload->getMaxSize(),
            'direct' => $upload->isDirect(),
            'chunkSize' => $upload->getChunkSize(),
        ]];
    }

    /** @return list<Closure> */
    protected function getFileAttachmentRules(Context $context): array
    {
        return [function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            if (! is_array($value) && (! is_string($value) || ! str_contains($value, '<img'))) {
                return;
            }

            $checked = [];
            $upload = $this->getUpload() === null ? null : $context->upload();

            foreach ($this->fileAttachmentIds($value) as $id) {
                if (isset($checked[$id])) {
                    continue;
                }

                try {
                    if ($upload?->validateFile($id)) {
                        $checked[$id] = true;

                        continue;
                    }
                } catch (HttpResponseException $exception) {
                    if (! in_array($exception->getResponse()->getStatusCode(), [403, 404, 422], true)) {
                        throw $exception;
                    }
                }

                $fail($this->getValidationMessages($context)['tampered'] ?? Localization::get('filament-forms::validation.tampered_file_path'));

                return;
            }
        }];
    }

    protected function saveFileAttachments(Context $context, mixed $value): mixed
    {
        if ($this->saveUploadedFileAttachmentUsing !== null && (is_array($value) || (is_string($value) && str_contains($value, 'tmp:')))) {
            $stored = [];

            foreach ($this->fileAttachmentIds($value) as &$id) {
                if (! str_starts_with($id, 'tmp:')) {
                    continue;
                }

                $replacement = $stored[$id] ??= $context->upload()->storeNewUsing($id, $this->saveUploadedFileAttachmentUsing);

                if (ImageExtension::attributes(['id' => $replacement]) === null) {
                    throw new LogicException('saveUploadedFileAttachmentUsing() must return a valid attachment ID.');
                }

                $id = $replacement;
            }
            unset($id);

            if (is_string($value) && $stored !== []) {
                // Re-rendering the whole post can change whitespace and plugin markup.
                $replacements = [];

                foreach ($stored as $temporary => $permanent) {
                    $replacements[ImageExtension::storagePrefix($temporary)] = ImageExtension::storagePrefix($permanent);
                }

                $value = strtr($value, $replacements);
            }
        }

        return $value;
    }

    /**
     * The IDs of the images in an HTML or JSON document, by reference so callers can replace them.
     *
     * @param  array<mixed> | string  $node
     * @return Generator<int, string>
     */
    protected function &fileAttachmentIds(array | string &$node): Generator
    {
        if (is_string($node)) {
            // Only `ImageExtension` emits these prefixes in canonical storage HTML.
            preg_match_all('/<img data-id="([^"]+)"/', $node, $matches);

            foreach ($matches[1] as $encoded) {
                $id = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML401, 'UTF-8');

                yield $id;
            }

            return;
        }

        if (($node['type'] ?? null) === 'image' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null)) {
            yield $node['attrs']['id'];
        }

        if (! is_array($node['content'] ?? null)) {
            return;
        }

        foreach ($node['content'] as &$child) {
            if (! is_array($child)) {
                continue;
            }

            foreach ($this->fileAttachmentIds($child) as &$id) {
                yield $id;
            }
        }
    }
}
