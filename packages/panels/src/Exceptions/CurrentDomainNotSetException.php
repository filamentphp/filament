<?php

declare(strict_types=1);

namespace Filament\Exceptions;

use LogicException;

/**
 * @internal Never call or extend this class. It is not part of the public API and may change in minor and patch releases.
 */
class CurrentDomainNotSetException extends LogicException {}
