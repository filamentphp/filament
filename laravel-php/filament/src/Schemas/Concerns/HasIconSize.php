<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\IconSize;
use LogicException;

trait HasIconSize
{
    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $size = null;

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function size(IconSize | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    protected function getSize(Context $context, array $parameters = []): ?string
    {
        $normalize = static function (mixed $size): ?string {
            if (($size === null) || ($size === '')) {
                return null;
            }

            $size = $size instanceof IconSize ? $size->value : $size;

            if (! is_string($size) || IconSize::tryFrom($size) === null) {
                throw new LogicException(sprintf('Unsupported icon size [%s].', var_export($size, true)));
            }

            return $size;
        };
        $size = $this->size instanceof Expression ? $this->size->mapResults($normalize) : $this->size;

        return $normalize($context->prop('size', $size, $this, $parameters));
    }
}
