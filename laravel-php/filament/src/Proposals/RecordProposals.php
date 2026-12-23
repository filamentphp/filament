<?php

namespace Filament\Proposals;

use BackedEnum;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\History\Change;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Persistence\EditConflict;
use Filament\Resources;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Contracts\ProvidesSurfaces;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @phpstan-import-type Proposal from ProposalStore */
class RecordProposals implements ProvidesSurfaces, TimelineSource
{
    /** @param Resources\Resource | class-string<Resources\Resource> $resource */
    public function __construct(
        protected Resource | string $resource,
    ) {}

    public function getKey(): string
    {
        return 'proposals';
    }

    public function getType(): string
    {
        return 'proposals';
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $target = $this->target($context);

        if ($target === null) {
            return null;
        }

        [$resource, $record, $store] = $target;
        $rows = $store->page($cursor, $focus, 26);
        $nextCursor = null;

        if ($focus === null && count($rows) > 25) {
            array_pop($rows);
            $nextCursor = $rows[array_key_last($rows)]['id'];
        }

        $entries = [];

        foreach ($rows as $row) {
            $proposals = $this->proposalsFor($resource, $row);

            if ($proposals === null || ! $proposals->getAuthorizationResponse($context, Operation::View, $record)->allowed()) {
                continue;
            }

            $entries[] = [
                'id' => $row['id'],
                'occurredAt' => $this->timestamp($row['createdAt']),
                'data' => $this->entry($context, $proposals, $record, $row),
            ];
        }

        return new TimelinePage($entries, $nextCursor, ['scope' => $store->scope]);
    }

    /** @return array<string, Method> */
    public function getMethods(): array
    {
        return [
            'dismiss' => Method::write(function (Context $context, array $arguments): void {
                [$record, $store, $row, $proposals] = $this->forRequest($context, $arguments);
                $proposals->getAuthorizationResponse($context, Operation::Dismiss, $record)->authorize();

                if (! $store->decide($row['id'], 'dismissed', $this->identity())) {
                    abort(409, 'Someone already reviewed this suggestion.');
                }

                Notification::make()->title('Suggestion dismissed')->success()->send();
            }),
        ];
    }

    /** @internal */
    public function getSurfaces(): array
    {
        return [
            'applyProposal' => Modal::make()
                ->heading('Review suggestion')
                ->submitActionLabel('Apply')
                ->lazy()
                ->applyUsing('proposal', static fn (): null => null)
                ->schema(fn (Context $context, array $arguments): array => [$this->applyForm($context, $arguments)]),
        ];
    }

    /** @param array<array-key, mixed> $arguments */
    protected function applyForm(Context $context, array $arguments): Form
    {
        [$record, $store, $row, $proposals, $action] = $this->forRequest($context, $arguments);
        $proposals->getAuthorizationResponse($context, Operation::Apply, $record)->authorize();
        $fields = $action->getProposalFields();

        abort_unless($proposals->canReadAll($context), 403);

        $changes = $row['changes'];
        $resource = $this->resolveResource($context);
        $key = self::key($record);
        $current = self::values($record, array_keys($fields));

        return Form::make('proposal')
            ->subject(static fn (): Model => $resource->resolveActionRecord($key))
            ->subjectKey('proposals.' . $store->scope . '.' . $row['id'])
            ->fillUsing(static fn (Model $subject): array => self::values($subject, array_keys($fields)))
            ->protectAgainstConflicts()
            // Compare suggested fields with what the proposer saw. Other fields start from their latest values.
            ->openFrom(array_replace($current, array_intersect_key($row['original'], $changes)), array_replace($current, $changes))
            ->schema(array_map(static fn (Field $field): Field => clone $field, array_values($fields)))
            ->submitAction(false)
            ->submitUsing(function (Context $context, Model $subject, array $data) use ($resource, $store, $row, $proposals, $action, $fields): void {
                $resource->scopedQuery()->getConnection()->transaction(function () use ($context, $subject, $data, $resource, $store, $row, $proposals, $action, $fields): void {
                    $locked = $resource->resolveActionRecord(self::key($subject), $resource->scopedQuery(), lock: true);

                    // Filament compared the draft with `$subject`. Anything saved since then needs another review.
                    if (self::values($locked, array_keys($fields)) !== self::values($subject, array_keys($fields))) {
                        throw new EditConflict;
                    }

                    $proposals->getAuthorizationResponse($context, Operation::Apply, $locked)->authorize();

                    if (! $store->decide($row['id'], 'applied', $this->identity())) {
                        throw ValidationException::withMessages(['proposal' => 'Someone already reviewed this suggestion.']);
                    }

                    $proposer = $this->user($row['proposer']);

                    // Record history credits the proposer for the request and the reviewer for the write.
                    Change::make('proposal')
                        ->requestedBy($proposer[0] ?? null, $proposer[1] ?? null)
                        ->performedBy(Context::currentUser())
                        ->run(static fn (): mixed => $action->run(self::key($locked), $data));
                });

                Notification::make()->title('Suggestion applied')->success()->send();
            });
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{Model, ProposalStore, Proposal, Proposals, Action}
     */
    protected function forRequest(Context $context, array $arguments): array
    {
        $target = $this->target($context);

        if ($target === null || ($arguments['scope'] ?? null) !== $target[2]->scope) {
            abort(404);
        }

        [$resource, $record, $store] = $target;
        $row = $store->find($arguments['proposal'] ?? null);
        $action = $row === null ? null : $this->actionFor($resource, $row);
        $proposals = $action?->getProposals();

        if ($row === null || $action === null || $proposals === null || ! $proposals->getAuthorizationResponse($context, Operation::View, $record)->allowed()) {
            abort(404);
        }

        abort_if($row['status'] !== 'open', 409, 'Someone already reviewed this suggestion.');

        return [$record, $store, $row, $proposals, $action];
    }

    /** @return array{Resources\Resource, Model, ProposalStore} | null */
    protected function target(Context $context): ?array
    {
        $resource = $this->resolveResource($context);
        $subject = $context->getSubject();
        $model = $resource->getModel();

        if (! $subject instanceof $model || ! $subject->exists || ! $resource->canViewAny()) {
            return null;
        }

        try {
            $record = $resource->resolveActionRecord(self::key($subject));
        } catch (ModelNotFoundException) {
            return null;
        }

        $store = $resource->canView($record) ? ProposalStore::forRecord($context, $resource, $record) : null;

        return $store === null ? null : [$resource, $record, $store];
    }

    protected function resolveResource(Context $context): Resource
    {
        return $this->resource instanceof Resource ? $this->resource : Panel::fromRequest($context->request)->getResource($this->resource);
    }

    /** @param Proposal $row */
    protected function actionFor(Resource $resource, array $row): ?Action
    {
        return in_array($row['action'], $resource->getRegisteredActionNames(), true) ? $resource->getAction($row['action']) : null;
    }

    /** @param Proposal $row */
    protected function proposalsFor(Resource $resource, array $row): ?Proposals
    {
        return $this->actionFor($resource, $row)?->getProposals();
    }

    /**
     * @param  Proposal  $row
     * @return array<string, mixed>
     */
    protected function entry(Context $context, Proposals $proposals, Model $record, array $row): array
    {
        $original = $row['original'];
        $changes = $row['changes'];
        $current = self::values($record, array_keys($changes));
        $fields = [];
        $hidden = 0;

        foreach ($changes as $name => $value) {
            if (! isset($proposals->getAttributes()[$name]) || ! $proposals->canRead($context, $name)) {
                $hidden++;

                continue;
            }

            $fields[] = [
                'name' => $name,
                'label' => $proposals->getLabel($context, $name),
                'original' => $original[$name] ?? null,
                'suggested' => $value,
                'current' => $current[$name],
            ];
        }

        $open = $row['status'] === 'open';

        return [
            'proposer' => $this->name($row['proposer']),
            'status' => $row['status'],
            'fields' => $fields,
            'hiddenFields' => $hidden,
            ...($open ? [] : ['decidedBy' => $this->name($row['decidedBy'])]),
            'canApply' => $open && $hidden === 0 && $proposals->canReadAll($context) && $proposals->getAuthorizationResponse($context, Operation::Apply, $record)->allowed(),
            'canDismiss' => $open && $proposals->getAuthorizationResponse($context, Operation::Dismiss, $record)->allowed(),
        ];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function values(Model $record, array $names): array
    {
        $values = [];

        foreach ($names as $name) {
            $value = $record->getAttribute($name);
            $values[$name] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
                default => $value,
            };
        }

        return $values;
    }

    private static function key(Model $record): int | string
    {
        $key = $record->getKey();

        return is_int($key) || is_string($key) ? $key : throw new LogicException('Proposals need a string or integer record key.');
    }

    protected function identity(): string
    {
        $user = Context::currentUser();

        return $user instanceof Authenticatable ? Audience::identity($user) : abort(401);
    }

    protected function name(?string $identity): ?string
    {
        $user = $this->user($identity);

        return $user === null ? null : Audience::displayName($user[0]);
    }

    /** @return array{Authenticatable, string} | null The user and their guard. */
    protected function user(?string $identity): ?array
    {
        $parts = $identity === null ? null : json_decode($identity, true);

        if (! is_array($parts) || ! is_string($parts[0] ?? null) || ! is_string($parts[2] ?? null)) {
            return null;
        }

        $provider = config('auth.guards.' . $parts[0] . '.provider');
        $user = is_string($provider) ? Auth::createUserProvider($provider)?->retrieveById($parts[2]) : null;

        return $user instanceof Authenticatable && Audience::identity($user) === $identity ? [$user, $parts[0]] : null;
    }

    protected function timestamp(string $value): string
    {
        return now()->parse($value, 'UTC')->format('Y-m-d\TH:i:s.u\Z');
    }
}
