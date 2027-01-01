<?php

declare(strict_types=1);

namespace Filament\Actions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @internal */
class ApprovalConflict extends ConflictHttpException {}
