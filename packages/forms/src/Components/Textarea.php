<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Forms\Components\Concerns\CanDisableGrammarly;
use Filament\Schemas\Components\Concerns\CanStripCharactersFromState;
use Filament\Schemas\Components\Concerns\CanTrimState;
use Filament\Schemas\Components\StateCasts\StripCharactersStateCast;
use Filament\Schemas\Components\StateCasts\TrimStateCast;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\HasExtraAlpineAttributes;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Js;

class Textarea extends Field implements Contracts\CanBeLengthConstrained, HasEmbeddedView
{
    use CanDisableGrammarly;
    use CanStripCharactersFromState;
    use CanTrimState;
    use Concerns\CanBeAutocompleted;
    use Concerns\CanBeLengthConstrained;
    use Concerns\CanBeReadOnly;
    use Concerns\HasExtraInputAttributes;
    use Concerns\HasPlaceholder;
    use HasExtraAlpineAttributes;

    protected ?string $publishedViewOverrideCheckPath = 'filament-forms::components.textarea';

    protected int | Closure | null $cols = null;

    protected int | Closure | null $rows = null;

    protected bool | Closure $shouldAutosize = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->string();
    }

    public function autosize(bool | Closure $condition = true): static
    {
        $this->shouldAutosize = $condition;

        return $this;
    }

    public function cols(int | Closure | null $cols): static
    {
        $this->cols = $cols;

        return $this;
    }

    public function rows(int | Closure | null $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    public function getCols(): ?int
    {
        return $this->evaluate($this->cols);
    }

    public function getRows(): ?int
    {
        return $this->evaluate($this->rows);
    }

    public function shouldAutosize(): bool
    {
        return (bool) $this->evaluate($this->shouldAutosize);
    }

    public function shouldRenderRequiredMarkDescription(): bool
    {
        return parent::shouldRenderRequiredMarkDescription()
            && (! ($this->isRequired() && (! $this->isDisabled()) && (! $this->isReadOnly())));
    }

    public function toEmbeddedHtml(): string
    {
        $isDisabled = $this->isDisabled();
        $rows = $this->getRows();
        $placeholder = $this->getPlaceholder();
        $shouldAutosize = $this->shouldAutosize();
        $statePath = $this->getStatePath();

        $initialHeight = (($rows ?? 2) * 1.5) + 0.75;

        $wrapperAttributes = $this->getExtraAttributeBag()
            ->class([
                'fi-fo-textarea',
                'fi-autosizable' => $shouldAutosize,
            ]);

        $textareaAttributes = $this->getExtraAlpineAttributeBag()
            ->merge($this->getExtraInputAttributeBag()->getAttributes(), escape: false)
            ->merge([
                ...$this->getAccessibilityAttributes(),
                'autocomplete' => $this->getAutocomplete(),
                'autofocus' => $this->isAutofocused(),
                'cols' => $this->getCols(),
                'disabled' => $isDisabled,
                'id' => $this->getId(),
                'maxlength' => $this->getMaxLength(),
                'minlength' => $this->getMinLength(),
                'placeholder' => filled($placeholder) ? e($placeholder) : null,
                'readonly' => $this->isReadOnly(),
                'required' => $this->isRequired() && (! $isDisabled) && (! $this->isReadOnly()),
                'rows' => $rows,
                $this->applyStateBindingModifiers('wire:model') => $statePath,
            ], escape: false);

        ob_start(); ?>

        <div wire:ignore.self style="height: <?= e($initialHeight) ?>rem">
            <textarea
                x-load
                x-load-src="<?= e(FilamentAsset::getAlpineComponentSrc('textarea', 'filament/forms')) ?>"
                x-data="textareaFormComponent({
                            initialHeight: <?= Js::from($initialHeight) ?>,
                            shouldAutosize: <?= Js::from($shouldAutosize) ?>,
                            state: $wire.$entangle('<?= e($statePath) ?>'),
                        })"
                <?php if ($shouldAutosize) { ?>
                    x-intersect.once="resize()"
                    x-on:resize.window="resize()"
                <?php } ?>
                x-model="state"
                <?php if ($this->isGrammarlyDisabled()) { ?>
                    data-gramm="false"
                    data-gramm_editor="false"
                    data-enable-grammarly="false"
                <?php } ?>
                <?= $textareaAttributes->toHtml() ?>
            ></textarea>
        </div>

        <?php $slotHtml = ob_get_clean();

        return $this->wrapEmbeddedHtml(
            $this->wrapInputHtml(
                $slotHtml,
                attributes: $wrapperAttributes,
            ),
            extraWrapperAttributes: ['class' => 'fi-fo-textarea-wrp'],
        );
    }

    public function getDefaultStateCasts(): array
    {
        return [
            ...parent::getDefaultStateCasts(),
            ...($this->hasStripCharacters() ? [app(StripCharactersStateCast::class, ['characters' => $this->getStripCharacters()])] : []),
            app(TrimStateCast::class, ['isTrimmed' => $this->isTrimmed(...)]),
        ];
    }

    public function mutateStateForValidation(mixed $state): mixed
    {
        $state = $this->stripCharactersFromState($state);
        $state = $this->trimState($state);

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

    public function mutatesStateForValidation(): bool
    {
        return parent::mutatesStateForValidation() || $this->hasStripCharacters() || $this->isTrimmed();
    }
}
