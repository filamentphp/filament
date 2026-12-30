<?php

namespace Filament\Actions;

use Filament\Actions\Concerns\EncodesActionData;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Localization;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * @internal
 *
 * @phpstan-type Round object{id: string, origin: ?string, target: ?string, requester: string, agent: ?string, snapshot: string, decision: ?string, explanation: ?string, reviewer: ?string, decided_at: ?string, requested_at: string, outcome: ?string, superseded_at: ?string}
 * @phpstan-type Snapshot array{target: ?string, targets: list<array{string, ?string}> | null, generations?: array<int|string, string>, input: array<array-key, mixed>, readIdentifier: ?string, original?: array<string, mixed>, reviewed?: array<string, mixed>, recoveryOf?: string, fingerprint?: string}
 */
class ApprovalRounds
{
    use EncodesActionData;

    /** @param list<string> $sharedPanels */
    public function __construct(
        private readonly string $name,
        private readonly ?Resource $resource = null,
        private readonly array $sharedPanels = [],
    ) {}

    private function scope(): string
    {
        $tenant = request()->attributes->get('filament.tenant');
        $panel = request()->route('filamentPanel');
        $shared = is_string($panel) && in_array($panel, $this->sharedPanels, true);

        if ($shared && Panel::fromRequest(request())->hasTenancy()) {
            abort_unless($tenant instanceof Model, 404);
        }

        $scope = [
            $shared ? [$this->sharedPanels, Auth::getDefaultDriver()] : $panel,
            $tenant instanceof Model ? self::target($tenant) : null,
            $this->resource?->getModel(),
            $this->resource?->getSlug(),
            $this->name,
        ];

        return hash('sha256', $this->encode($scope));
    }

    private function rounds(): Builder
    {
        // @phpstan-ignore filament.directQuery (Every round is scoped by panel, verified tenant and review definition.)
        return DB::table('filament_approval_rounds')->useWritePdo()->where('scope', $this->scope());
    }

    private function participant(): string
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $id = $user->getAuthIdentifier();

        if ((! is_int($id) && ! is_string($id)) || blank($id)) {
            throw new AuthenticationException;
        }

        return $this->encode([Auth::getDefaultDriver(), $user instanceof Model ? $user->getMorphClass() : $user::class, (string) $id]);
    }

    /** @return Round&stdClass */
    public function get(string $id, bool $lock = false): stdClass
    {
        abort_unless(Str::isUuid($id), 422);
        $query = $this->rounds()->where('id', $id);

        if ($lock) {
            $query->lockForUpdate();
        }

        /** @var (Round&stdClass) | null $row */
        $row = $query->first();

        return $row ?? abort(404);
    }

    /**
     * The newest rounds for one record, before the given position.
     *
     * @param  array{string, string} | null  $before
     * @return list<Round&stdClass>
     */
    public function forTarget(string $target, int $limit, ?array $before = null): array
    {
        $query = $this->rounds()->where('target', $target)->orderByDesc('requested_at')->orderByDesc('id')->limit($limit);

        if ($before !== null) {
            $query->where(static fn (Builder $query) => $query->where('requested_at', '<', $before[0])
                ->orWhere(static fn (Builder $query) => $query->where('requested_at', $before[0])->where('id', '<', $before[1])));
        }

        /** @var list<Round&stdClass> */
        return $query->get()->all();
    }

    /**
     * Undecided rounds that no later round replaced, newest first.
     *
     * @return list<Round&stdClass>
     */
    public function pending(): array
    {
        /** @var list<Round&stdClass> */
        return $this->rounds()->whereNull('decision')->whereNull('superseded_at')->orderByDesc('requested_at')->orderByDesc('id')->get()->all();
    }

    /** @param Round&stdClass $row */
    public function isRequester(stdClass $row): bool
    {
        return Context::currentUser() !== null && $row->requester === $this->participant();
    }

    /**
     * Whether an agent made the request on the requester's behalf.
     *
     * @param  Round&stdClass  $row
     */
    public static function isAgentRequest(stdClass $row): bool
    {
        return $row->agent !== null;
    }

    /** @param Round&stdClass $row */
    public function isOrigin(stdClass $row): bool
    {
        return $row->origin === request()->route('filamentPanel');
    }

    /** @internal */
    public static function participantId(string $participant): string
    {
        return self::identity($participant)[2];
    }

    /**
     * @internal
     *
     * @return array{string, string, string}
     */
    public static function identity(string $participant): array
    {
        $identity = json_decode($participant, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($identity) || ! is_string($identity[0] ?? null) || ! is_string($identity[1] ?? null) || ! is_string($identity[2] ?? null)) {
            throw new InvalidArgumentException('Invalid approval participant.');
        }

        return [$identity[0], $identity[1], $identity[2]];
    }

    /** The display name of a stored requester or reviewer, when they still exist. */
    public function participantName(?string $participant): ?string
    {
        $user = $this->participantUser($participant);
        $name = $user instanceof HasName ? $user->getFilamentName() : $user?->getAttribute('name');

        return is_scalar($name) ? (string) $name : null;
    }

    public function participantUser(?string $participant): (Model & Authenticatable) | null
    {
        if ($participant === null) {
            return null;
        }

        $identity = self::identity($participant);
        $provider = config("auth.guards.{$identity[0]}.provider");
        $user = is_string($provider) ? rescue(static fn (): mixed => Auth::createUserProvider($provider)?->retrieveById($identity[2]), report: false) : null;

        if (! $user instanceof Model || $user->getMorphClass() !== $identity[1]) {
            return null;
        }

        return $user;
    }

    /**
     * @param  string | (Round&stdClass)  $round
     * @return Snapshot
     */
    public function snapshot(string | stdClass $round): array
    {
        $row = is_string($round) ? $this->get($round) : $round;

        /** @var Snapshot */
        return json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function generation(int | string | null $generation): ?string
    {
        return $generation === null ? null : hash('sha256', serialize($generation));
    }

    /** @param Snapshot | null $snapshot */
    public static function target(Model $record, ?Resource $resource = null, ?array $snapshot = null): string
    {
        // A selection comes from one resource query, so all its keys share the same database and table.
        $selection = $snapshot['targets'] ?? null;
        $identity = $selection === null
            ? Audience::recordIdentity($record) ?? throw new LogicException('Approvals require a persisted record.')
            : [...Audience::modelIdentity($record), array_column($selection, 0)];
        $generation = $selection === null ? self::generation($resource?->getGeneration($record)) : ($snapshot['generations'] ?? null);

        if ($generation !== null) {
            $identity[] = $generation;
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /** @param Round&stdClass $row */
    public function matchesTarget(stdClass $row, Model $record): bool
    {
        return $row->target === self::target($record, $this->resource);
    }

    /** The requester's newest request for the record that hasn't been replaced or used. */
    public function openFor(string $target): ?string
    {
        $id = $this->rounds()->where('target', $target)->where('requester', $this->participant())
            ->where('origin', request()->route('filamentPanel'))
            ->whereNull('superseded_at')->whereNull('outcome')->orderByDesc('requested_at')->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }

    /** @param Snapshot $snapshot */
    public function request(array $snapshot, ?string $target, ?string $previous = null): string
    {
        $requester = $this->participant();
        $data = $this->encode($snapshot);
        $id = (string) Str::uuid();
        // A delegated task marks the requests it makes on the requester's behalf.
        $agent = request()->attributes->get('filament.agent');

        DB::transaction(function () use ($id, $requester, $agent, $data, $previous, $target): void {
            $requestedAt = now()->format('Y-m-d H:i:s.u');

            if ($previous !== null) {
                // A revision can only replace a request for the same target or selection.
                $changed = $this->rounds()->where('id', $previous)->where('requester', $requester)->where('target', $target)
                    ->where('origin', request()->route('filamentPanel'))
                    ->whereNull('superseded_at')->whereNull('outcome')->update(['superseded_at' => $requestedAt]);
                abort_unless($changed === 1, 409, Localization::get('filament-actions::approval.errors.cannot_revise'));
            }

            $this->rounds()->insert([
                'id' => $id,
                'scope' => $this->scope(),
                'origin' => request()->route('filamentPanel'),
                'previous_id' => $previous,
                'target' => $target,
                'requester' => $requester,
                'agent' => is_string($agent) ? $agent : null,
                'snapshot' => $data,
                'requested_at' => $requestedAt,
            ]);
        });

        return $id;
    }

    /** @param Snapshot | null $reviewed */
    public function decide(string $id, string $decision, ?string $explanation, ?array $reviewed = null): void
    {
        if (! in_array($decision, ['approved', 'rejected', 'changesRequested'], true)) {
            throw new InvalidArgumentException('Invalid approval decision.');
        }

        $changed = $this->rounds()->where('id', $id)->whereNull('superseded_at')->whereNull('decision')->update([
            'reviewer' => $this->participant(),
            'decision' => $decision,
            'explanation' => $explanation,
            'decided_at' => now()->format('Y-m-d H:i:s.u'),
            ...($reviewed === null ? [] : ['snapshot' => $this->encode($reviewed), 'outcome' => 'unknown']),
        ]);

        abort_unless($changed === 1, 409, Localization::get('filament-actions::approval.errors.not_awaiting_review'));
    }

    /** @param Snapshot | null $snapshot */
    public function check(string $id, ?array $snapshot = null, bool $lock = false, ?Model $record = null): void
    {
        $row = $this->get($id, $lock);
        abort_unless($this->isOrigin($row) && $row->requester === $this->participant(), 403);
        throw_if($row->superseded_at !== null, ApprovalConflict::class, Localization::get('filament-actions::approval.errors.superseded'));
        throw_unless($row->decision === 'approved', ApprovalConflict::class, match ($row->decision) {
            'rejected' => Localization::get('filament-actions::approval.errors.rejected'),
            'changesRequested' => Localization::get('filament-actions::approval.errors.changes_requested'),
            default => Localization::get('filament-actions::approval.errors.pending'),
        });
        throw_if($snapshot !== null && $row->snapshot !== $this->encode($snapshot), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.changed'));

        if ($record !== null) {
            abort_unless($row->target === self::target($record, $this->resource, $snapshot), 404);
        }
    }

    public function reserve(string $id): void
    {
        $changed = $this->rounds()->where('id', $id)->where('requester', $this->participant())
            ->where('origin', request()->route('filamentPanel'))
            ->whereNull('superseded_at')->where('decision', 'approved')->whereNull('outcome')->update(['outcome' => 'unknown']);
        throw_unless($changed === 1, ApprovalConflict::class, Localization::get('filament-actions::approval.errors.unavailable'));
    }

    public function finish(string $id, ?string $outcome): void
    {
        $this->rounds()->where('id', $id)->where('outcome', 'unknown')->update(['outcome' => $outcome]);
    }
}
