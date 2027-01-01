<?php

declare(strict_types=1);

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeAutocompleted;
use Filament\Forms\Components\Concerns\CanBeLengthConstrained;
use Filament\Forms\Components\Concerns\CanBeReadOnly;
use Filament\Forms\Components\Concerns\HasPlaceholder;

class Textarea extends Field
{
    use CanBeAutocompleted;
    use CanBeLengthConstrained;
    use CanBeReadOnly;
    use HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = '';

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $rows = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $cols = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldAutosize = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isGrammarlyDisabled = false;

    public function getType(): string
    {
        return 'textarea';
    }

    public function showsConflictValues(Context $context): bool
    {
        return true;
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    /** @param int | Expression<int> | Closure | null $rows */
    public function rows(int | Expression | Closure | null $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    public function getRows(Context $context): ?int
    {
        return static::positiveLength($context->prop('rows', $this->rows, $this));
    }

    /** @param int | Expression<int> | Closure | null $cols */
    public function cols(int | Expression | Closure | null $cols): static
    {
        $this->cols = $cols;

        return $this;
    }

    public function getCols(Context $context): ?int
    {
        return static::positiveLength($context->prop('cols', $this->cols, $this));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function autosize(bool | Expression | Closure $condition = true): static
    {
        $this->shouldAutosize = $condition;

        return $this;
    }

    public function shouldAutosize(Context $context): bool
    {
        return $this->evaluateBoolean($this->shouldAutosize, $context, 'autosize');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function disableGrammarly(bool | Expression | Closure $condition = true): static
    {
        $this->isGrammarlyDisabled = $condition;

        return $this;
    }

    public function isGrammarlyDisabled(Context $context): bool
    {
        return $this->evaluateBoolean($this->isGrammarlyDisabled, $context, 'grammarlyDisabled');
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    protected function getTypeRules(Context $context): array
    {
        return ['string'];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        return $this->getTextJsonSchema($isRequired);
    }

    public function getRules(Context $context): array
    {
        return [...parent::getRules($context), ...$this->getLengthValidationRules($context)];
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            ...($this->hasStateCleanup() ? ['hasStateCleanup' => true] : []),
            'placeholder' => $this->getPlaceholder($context),
            'maxLength' => $this->getMaxLength($context),
            'minLength' => $this->getMinLength($context),
            'autocomplete' => $this->getAutocomplete($context),
            'readOnly' => $this->isReadOnly($context),
            'rows' => $this->getRows($context),
            'cols' => $this->getCols($context),
            'autosize' => $this->shouldAutosize($context),
            'grammarlyDisabled' => $this->isGrammarlyDisabled($context),
        ];
    }
}
