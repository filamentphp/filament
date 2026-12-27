<?php

namespace Filament\History;

use Filament\Actions\ApprovalRounds;
use Filament\Actor;

/** @internal */
class RecoveryChange extends Change
{
    public int $reports = 0;

    public ?string $entryId = null;

    public function requestedByParticipant(string $participant): void
    {
        [$guard, $type, $id] = ApprovalRounds::identity($participant);
        $this->requester = new Actor('user', $id, $guard, $type);
    }
}
