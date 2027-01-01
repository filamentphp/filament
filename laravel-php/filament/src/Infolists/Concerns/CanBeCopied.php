<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;

trait CanBeCopied
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    protected string | Closure | null $copyableState = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @param bool | Expression<bool> | Closure $condition */
    public function copyable(bool | Expression | Closure $condition = true): static
    {
        $this->isCopyable = $condition;

        return $this;
    }

    public function copyableState(string | Closure | null $state): static
    {
        $this->copyableState = $state;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $message */
    public function copyMessage(string | Expression | Closure | null $message): static
    {
        $this->copyMessage = $message;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{copyable: bool, copyMessage: ?string}
     */
    protected function getCopyProps(Context $context, array $parameters): array
    {
        $isCopyable = $this->evaluateBoolean($this->isCopyable, $context, 'copyable', $parameters);
        $copyMessage = null;

        // The copy message is only needed while copying can be on, and a blank one shows the default.
        if ($isCopyable || ($this->isCopyable instanceof Expression)) {
            $default = Localization::get('filament::components/copyable.messages.copied');
            $copyMessage = $this->evaluateText(
                ($this->copyMessage instanceof Expression) ? $this->copyMessage->orIfBlank($default) : $this->copyMessage,
                $context,
                'copyMessage',
                $parameters,
            );
            $copyMessage = filled($copyMessage) ? $copyMessage : $default;
        }

        return ['copyable' => $isCopyable, 'copyMessage' => $copyMessage];
    }
}
