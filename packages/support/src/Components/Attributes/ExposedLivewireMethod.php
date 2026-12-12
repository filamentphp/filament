<?php

declare(strict_types=1);

namespace Filament\Support\Components\Attributes;

use Attribute;

/**
 * @deprecated Use `Exposed` instead.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class ExposedLivewireMethod extends Exposed {}
