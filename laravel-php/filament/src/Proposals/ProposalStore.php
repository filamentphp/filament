<?php

namespace Filament\Proposals;

use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @internal
 *
 * @phpstan-type Proposal array{id: string, action: string, proposer: string, original: array<string, mixed>, changes: array<string, mixed>, status: string, decidedBy: string | null, createdAt: string}
 */
class ProposalStore
{
    public function __construct(
        public string $scope,
        protected ?string $connection = null,
    ) {}

    public static function forRecord(Context $context, Resource $resource, Model $record): ?self
    {
        $identity = Audience::recordIdentity($record);
        $panel = Panel::fromRequest($context->request);

        if ($identity === null || ($panel->hasTenancy() && $context->getTenantIdentity() === null)) {
            return null;
        }

        // Each resource authorizes its own proposals, even for the same record. They're stored beside the record, so applying commits them together.
        return new self(hash('sha256', json_encode([$panel->getId(), $context->getTenantIdentity(), $resource->getSlug(), $identity], JSON_THROW_ON_ERROR)), $record->getConnectionName());
    }

    protected function proposals(): Builder
    {
        // @phpstan-ignore filament.directQuery (The scope includes the verified panel, tenant and record.)
        return DB::connection($this->connection)->table('filament_proposals')->where('scope', $this->scope);
    }

    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $changes
     */
    public function create(string $action, string $proposer, array $original, array $changes): string
    {
        return (string) $this->proposals()->insertGetId([
            'scope' => $this->scope,
            'action' => $action,
            'proposer' => $proposer,
            'original' => json_encode($original, JSON_THROW_ON_ERROR),
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'status' => 'open',
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    /** @return Proposal | null */
    public function find(mixed $id): ?array
    {
        $row = is_string($id) && ctype_digit($id) ? $this->proposals()->where('id', $id)->first() : null;

        return $row === null ? null : $this->proposal($row);
    }

    /** @return list<Proposal> */
    public function page(?string $cursor, ?string $focus, int $limit): array
    {
        $query = $this->proposals()->orderByDesc('id');

        // A focused proposal loads with everything newer, so it appears in place.
        if ($focus !== null && ctype_digit($focus) && $this->proposals()->where('id', $focus)->exists()) {
            $query->where('id', '>=', $focus);
        } else {
            $query->limit($limit);

            if ($cursor !== null && ctype_digit($cursor)) {
                $query->where('id', '<', $cursor);
            }
        }

        return array_values(array_map($this->proposal(...), $query->get()->all()));
    }

    /** @return Proposal */
    protected function proposal(object $row): array
    {
        /** @var object{id: int | string, action: string, proposer: string, original: string, changes: string, status: string, decided_by: string | null, created_at: string} $row */
        /** @var array<string, mixed> $original */
        $original = json_decode($row->original, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $changes */
        $changes = json_decode($row->changes, true, flags: JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'action' => $row->action,
            'proposer' => $row->proposer,
            'original' => $original,
            'changes' => $changes,
            'status' => $row->status,
            'decidedBy' => $row->decided_by,
            'createdAt' => $row->created_at,
        ];
    }

    /** Close an open proposal once, so concurrent reviewers can't both decide it. */
    public function decide(string $id, string $status, string $reviewer): bool
    {
        return $this->proposals()->where('id', $id)->where('status', 'open')->update([
            'status' => $status,
            'decided_by' => $reviewer,
            'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]) === 1;
    }
}
