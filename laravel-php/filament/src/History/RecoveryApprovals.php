<?php

namespace Filament\History;

use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Actions\ApprovalRounds;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * @internal
 *
 * @phpstan-import-type Round from ApprovalRounds
 */
class RecoveryApprovals extends Approvals
{
    /**
     * @param  array<int, string>  $retained
     * @param  array<string, mixed> | null  $current
     */
    public function __construct(
        Resource $resource,
        private readonly Action $action,
        private readonly array $retained,
        private readonly ?array $current,
    ) {
        parent::__construct($resource);
    }

    protected function actions(Resource $resource): array
    {
        return [$this->action];
    }

    protected function isVisible(Approval $approval, stdClass $row, Model $record): bool
    {
        $snapshot = $this->snapshot($row);

        return isset($snapshot['recoveryOf']) && ! array_diff(array_keys($snapshot['input']), $this->retained)
            && parent::isVisible($approval, $row, $record);
    }

    protected function entry(Context $context, Action $action, stdClass $row, Model $record): ?array
    {
        $entry = parent::entry($context, $action, $row, $record);

        if ($entry !== null) {
            $entry['data']['recoveryOf'] = $this->snapshot($row)['recoveryOf'] ?? abort(404);

            if ($this->current === null && isset($entry['data']['canApply'])) {
                $entry['data']['canApply'] = false;
            }
        }

        return $entry;
    }

    protected function canRun(Approval $approval, Model $record, array $snapshot): bool
    {
        return $this->current !== null && $approval->canRequest($record, $snapshot['target'], array_replace($this->current, $snapshot['input']));
    }

    /** @return Round&stdClass */
    public function round(Model $record, string $id, bool $lock): stdClass
    {
        $approval = $this->action->getApproval() ?? abort(404);
        $rounds = $approval->rounds();
        $row = $rounds->get($id, $lock);
        abort_unless($rounds->matchesTarget($row, $record) && $this->isVisible($approval, $row, $record), 404);
        abort_if($row->superseded_at !== null || $row->outcome !== null, 409);

        return $row;
    }

    /** @param array<array-key, mixed> $arguments */
    public function decideRecovery(Context $context, Model $record, array $arguments): null
    {
        $id = $arguments['id'] ?? null;

        if (! is_string($id)) {
            abort(422);
        }
        $this->round($record, $id, true);

        return $this->decide($context, $arguments);
    }
}
