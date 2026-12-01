<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\CanConfigureCommonMark;
use Filament\Support\Concerns\HasExtraAlpineAttributes;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Support\Js;
use LogicException;

class MarkdownEditor extends Field implements Contracts\CanBeLengthConstrained, HasEmbeddedView
{
    // Security: Like the rich editor, the markdown editor sends raw content
    // to the backend. When rendering in Blade views, always sanitize with
    // `sanitizeHtml()` and `markdown()` together. Never use `{!! !!}`
    // with unsanitized content.

    use CanConfigureCommonMark;
    use Concerns\CanBeLengthConstrained;
    use Concerns\HasFileAttachments;
    use Concerns\HasLoadingPlaceholder;
    use Concerns\HasMaxHeight;
    use Concerns\HasMinHeight;
    use Concerns\HasPlaceholder;
    use Concerns\InteractsWithToolbarButtons;
    use HasExtraAlpineAttributes;

    protected ?string $publishedViewOverrideCheckPath = 'filament-forms::components.markdown-editor';

    protected function setUp(): void
    {
        parent::setUp();

        $this->string();
    }

    public function mutateStateForValidation(mixed $state): mixed
    {
        // `parent::` only converts enums to their value after this, so convert integer-backed enums here.
        // Custom validation mutations must still receive the original enum.
        if ((! $this->mutateStateForValidationUsing) && ($state instanceof BackedEnum) && is_int($state->value)) {
            $state = $state->value;
        }

        if (is_int($state) || is_float($state)) {
            $state = (string) $state;
        }

        return parent::mutateStateForValidation($state);
    }

    /**
     * @return array<string | array<string>>
     */
    public function getDefaultToolbarButtons(): array
    {
        return [
            ['bold', 'italic', 'strike', 'link'],
            ['heading'],
            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
            [
                'table',
                ...($this->hasFileAttachments(default: true) ? ['attachFiles'] : []),
            ],
            ['undo', 'redo'],
        ];
    }

    public function getFileAttachmentsDiskName(): string
    {
        $name = $this->evaluate($this->fileAttachmentsDiskName);

        if (filled($name)) {
            return $name;
        }

        $defaultName = config('filament.default_filesystem_disk');

        return ($defaultName === 'local') ? 'public' : $defaultName;
    }

    public function fileAttachmentsVisibility(string | Closure | null $visibility): static
    {
        throw new LogicException('The visibility of file attachments for markdown content is always `public`, since generating temporary file upload URLs is not supported in static content.');
    }

    public function getFileAttachmentsVisibility(): string
    {
        return 'public';
    }

    public function hasFileAttachmentsByDefault(): bool
    {
        return $this->hasToolbarButton('attachFiles');
    }

    public function toEmbeddedHtml(): string
    {
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $statePath = $this->getStatePath();
        $minHeight = $this->getMinHeight();
        $maxHeight = $this->getMaxHeight();
        $extraAttributeBag = $this->getExtraAttributeBag();

        if ($isDisabled) {
            $wrapperAttributes = (new FilamentComponentAttributeBag)
                ->merge($extraAttributeBag->only(['aria-describedby'])->getAttributes(), escape: false)
                ->merge([
                    'aria-labelledby' => "{$id}-label",
                    'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'],
                    'id' => $id,
                    'role' => 'group',
                    'tabindex' => filled($maxHeight) ? '0' : null,
                ], escape: false)
                ->style(array_filter([
                    filled($minHeight) ? ('--min-height: ' . e($minHeight)) : null,
                    filled($maxHeight) ? ('--max-height: ' . e($maxHeight)) : null,
                ]))
                ->class(['fi-fo-markdown-editor', 'fi-disabled', 'fi-prose']);

            ob_start(); ?>

            <div <?= $wrapperAttributes->toHtml() ?>>
                <?php if (filled($this->getState())) { ?>
                    <?= str($this->getState())->markdown($this->getCommonMarkOptions(), $this->getCommonMarkExtensions())->sanitizeHtml() ?>
                <?php } else { ?>
                    <span class="fi-fo-markdown-editor-placeholder"><?= e($this->getPlaceholder()) ?></span>
                <?php } ?>
            </div>

            <?php return $this->wrapEmbeddedHtml(ob_get_clean(), labelTag: 'div');
        }

        $label = $this->getLabel();
        $fileAttachmentsMaxSize = $this->getFileAttachmentsMaxSize();
        $fileAttachmentsAcceptedFileTypes = $this->getFileAttachmentsAcceptedFileTypes();

        $wrapperAttributes = $extraAttributeBag
            ->class(['fi-fo-markdown-editor']);
        $extraAlpineAttributeBag = $this->getExtraAlpineAttributeBag();
        $accessibilityAttributes = $extraAlpineAttributeBag
            ->merge($wrapperAttributes->getAttributes(), escape: false)
            ->merge($this->getAccessibilityAttributes(), escape: false)
            ->only(['aria-describedby', 'aria-invalid']);

        ob_start(); ?>

        <div hidden data-field-accessibility <?= $accessibilityAttributes->toHtml() ?>></div>
        <div
            aria-labelledby="<?= e($id) ?>-label"
            id="<?= e($id) ?>"
            role="group"
            x-bind:inert="isLoading"
            x-bind:aria-hidden="isLoading"
            inert
            aria-hidden="true"
            x-load
            x-load-src="<?= e(FilamentAsset::getAlpineComponentSrc('markdown-editor', 'filament/forms')) ?>"
            x-data="markdownEditorFormComponent({
                        canAttachFiles: <?= Js::from($this->hasFileAttachments()) ?>,
                        isLiveDebounced: <?= Js::from($this->isLiveDebounced()) ?>,
                        isLiveOnBlur: <?= Js::from($this->isLiveOnBlur()) ?>,
                        label: <?= Js::from($label) ?>,
                        liveDebounce: <?= Js::from($this->getNormalizedLiveDebounce()) ?>,
                        maxHeight: <?= Js::from($maxHeight) ?>,
                        minHeight: <?= Js::from($minHeight) ?>,
                        placeholder: <?= Js::from($this->getPlaceholder()) ?>,
                        state: $wire.<?= $this->applyStateBindingModifiers("\$entangle('{$statePath}')", isOptimisticallyLive: false) ?>,
                        toolbarButtons: <?= Js::from($this->getToolbarButtons()) ?>,
                        translations: <?= Js::from(__('filament-forms::components.markdown_editor')) ?>,
                        uploadFileAttachmentUsing: async (file, onSuccess, onError) => {
                            const acceptedTypes = <?= Js::from($fileAttachmentsAcceptedFileTypes) ?>

                            if (acceptedTypes && ! acceptedTypes.includes(file.type)) {
                                return onError(<?= Js::from($fileAttachmentsAcceptedFileTypes ? __('filament-forms::components.markdown_editor.file_attachments_accepted_file_types_message', ['values' => implode(', ', $fileAttachmentsAcceptedFileTypes)]) : null) ?>)
                            }

                            const maxSize = <?= Js::from($fileAttachmentsMaxSize) ?>

                            if (maxSize && file.size > +maxSize * 1024) {
                                return onError(<?= Js::from($fileAttachmentsMaxSize ? trans_choice('filament-forms::components.markdown_editor.file_attachments_max_size_message', $fileAttachmentsMaxSize, ['max' => $fileAttachmentsMaxSize]) : null) ?>)
                            }

                            $wire.upload(`componentFileAttachments.<?= e($statePath) ?>`, file, () => {
                                $saveUploadedFileAttachmentAndGetUrl()
                                    .then((url) => {
                                        if (! url) {
                                            return onError()
                                        }

                                        onSuccess(url)
                                    })
                            })
                        },
                    })"
            wire:ignore
            <?= $extraAlpineAttributeBag->class(['fi-async-component-content'])->toHtml() ?>
        >
            <textarea x-ref="editor" x-cloak></textarea>
        </div>

        <?php $slotHtml = $this->wrapAsyncComponentHtml(
            ob_get_clean(),
            key: $this->getLivewireKey(),
        );

        return $this->wrapEmbeddedHtml(
            $this->wrapInputHtml(
                $slotHtml,
                attributes: $wrapperAttributes,
            ),
            labelTag: 'div',
        );
    }
}
