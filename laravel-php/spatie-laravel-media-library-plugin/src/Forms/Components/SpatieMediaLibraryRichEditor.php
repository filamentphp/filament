<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;
use Filament\Persistence\SaveRejectedException;
use Filament\SpatieLaravelMediaLibraryPlugin\MediaUrl;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A rich editor that stores its images in the record's Spatie media collection, through a
 * `SpatieMediaLibraryFileAttachmentProvider` on its rich content. New images are stored once the record saves, which
 * then saves the content again with their media UUIDs. Media no longer in the content is deleted once the save commits.
 */
class SpatieMediaLibraryRichEditor extends RichEditor
{
    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->saveUploadedFileAttachmentUsing = static fn (SpatieMediaLibraryRichEditor $component, Context $context, string $reference): string => $component->storeFileAttachment($context, $reference);
        $this->saveRelationshipsUsing(static function (SpatieMediaLibraryRichEditor $component, Context $context, Model $record, mixed $state): void {
            $component->saveMediaFileAttachments($context, $record, $state);
        });
    }

    public function saveMediaFileAttachments(Context $context, Model $record, mixed $state): void
    {
        $record = MediaUrl::record($record);
        $provider = $this->getMediaFileAttachmentProvider($context);
        $stored = parent::saveFileAttachments($context, $state);

        if ($stored !== $state) {
            $record->setAttribute($this->getAttribute(), $stored);

            if (! $record->save()) {
                throw new SaveRejectedException('The model rejected the rich content with its media.');
            }
        }

        $kept = [];

        if (is_array($stored) || is_string($stored)) {
            foreach ($this->fileAttachmentIds($stored) as $id) {
                $kept[] = $id;
            }
        }

        $record->getConnection()->afterCommit(static fn () => $provider->deleteUnusedAttachments($record, $kept));
    }

    /** Pass `null` to prevent new images. Saving them any other way than as media isn't supported. */
    public function saveUploadedFileAttachmentUsing(?Closure $callback): static
    {
        if ($callback !== null) {
            throw new LogicException("A media library rich editor stores new images as media, so it can't use `saveUploadedFileAttachmentUsing()`.");
        }

        return parent::saveUploadedFileAttachmentUsing(null);
    }

    public function storeFileAttachment(Context $context, string $reference): string
    {
        return $this->getMediaFileAttachmentProvider($context)->storeAttachment(MediaUrl::record($context->getSubject()), $reference);
    }

    /** New images wait for the record, so they're stored when it saves instead of when the form submits. */
    protected function saveFileAttachments(Context $context, mixed $value): mixed
    {
        return $value;
    }

    protected function getMediaFileAttachmentProvider(Context $context): SpatieMediaLibraryFileAttachmentProvider
    {
        $upload = $context->upload();

        if (! $upload instanceof SpatieMediaLibraryFileAttachmentProvider) {
            throw new LogicException('A media library rich editor requires a `' . SpatieMediaLibraryFileAttachmentProvider::class . '` upload on its rich content.');
        }

        return $upload;
    }
}
