<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\CanWrap;
use Filament\Support\Concerns\HasExtraAlpineAttributes;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Js;

class CodeEditor extends Field implements HasEmbeddedView
{
    use CanWrap;
    use Concerns\HasLoadingPlaceholder;
    use HasExtraAlpineAttributes;

    protected ?string $publishedViewOverrideCheckPath = 'filament-forms::components.code-editor';

    protected Language | string | Closure | null $language = null;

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

    public function language(Language | string | Closure | null $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function getLanguage(): Language | string | null
    {
        return $this->evaluate($this->language);
    }

    public function toEmbeddedHtml(): string
    {
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $isLive = $this->isLive();
        $isLiveOnBlur = $this->isLiveOnBlur();
        $isLiveDebounced = $this->isLiveDebounced();
        $label = $this->getLabel();
        $liveDebounce = $this->getLiveDebounce();
        $language = $this->getLanguage();
        $language = ($language instanceof Language) ? $language->value : $language;
        $statePath = $this->getStatePath();
        $livewireKey = $this->getLivewireKey();

        $wrapperAttributes = $this->getExtraAttributeBag()
            ->class(['fi-fo-code-editor']);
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
            x-load-src="<?= e(FilamentAsset::getAlpineComponentSrc('code-editor', 'filament/forms')) ?>"
            x-data="codeEditorFormComponent({
                        canWrap: <?= Js::from($this->canWrap()) ?>,
                        isDisabled: <?= Js::from($isDisabled) ?>,
                        isLive: <?= Js::from($isLive) ?>,
                        isLiveDebounced: <?= Js::from($isLiveDebounced) ?>,
                        isLiveOnBlur: <?= Js::from($isLiveOnBlur) ?>,
                        label: <?= Js::from($label) ?>,
                        liveDebounce: <?= Js::from($liveDebounce) ?>,
                        language: <?= Js::from($language) ?>,
                        state: $wire.<?= $this->applyStateBindingModifiers("\$entangle('{$statePath}')", isOptimisticallyLive: false) ?>,
                    })"
            wire:ignore
            wire:key="<?= e($livewireKey) ?>.<?= substr(md5(serialize([$isDisabled, $language])), 0, 64) ?>"
            <?= $extraAlpineAttributeBag->class(['fi-async-component-content'])->toHtml() ?>
        >
            <div x-ref="editor" x-cloak></div>
        </div>

        <?php $slotHtml = $this->wrapAsyncComponentHtml(
            ob_get_clean(),
            key: $livewireKey . '.' . md5(serialize([$isDisabled, $language])),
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
