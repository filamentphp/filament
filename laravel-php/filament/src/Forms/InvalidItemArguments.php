<?php

declare(strict_types=1);

namespace Filament\Forms;

use Illuminate\Validation\ValidationException;

/** @internal Malformed item commands are request errors, not errors on editable inputs. */
class InvalidItemArguments extends ValidationException {}
