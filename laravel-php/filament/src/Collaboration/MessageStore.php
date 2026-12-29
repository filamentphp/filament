<?php

namespace Filament\Collaboration;

use Filament\Context;
use Filament\Panel;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** @internal */
class MessageStore
{
    public const string AGENT = 'agent';

    protected string $participant;

    public function __construct(
        protected string $scope,
        protected string $identity,
        protected Context $context,
        protected string $sourceKey,
    ) {
        $this->participant = hash('sha256', $identity);
    }

    protected function discussion(): Builder
    {
        // @phpstan-ignore filament.directQuery (The scope includes the verified panel, tenant and target.)
        return DB::table('filament_discussions')->where('scope', $this->scope);
    }

    public static function directory(Context $context): string
    {
        return hash('sha256', json_encode([Panel::fromRequest($context->request)->getId(), $context->getTenantIdentity()], JSON_THROW_ON_ERROR));
    }

    protected function saveOrigin(): string
    {
        $component = ComponentOrigin::key($this->context);

        if ($component === null) {
            // Reserve `null` for messages that predate origin tracking.
            return '';
        }

        $location = json_encode(ComponentOrigin::capture($this->context, $component, $this->sourceKey), JSON_THROW_ON_ERROR);
        $id = hash('sha256', $this->scope . $location);
        // @phpstan-ignore filament.directQuery (Only the verified panel, tenant and authorized discussion.)
        DB::table('filament_discussion_origins')->insertOrIgnore(['id' => $id, 'directory' => self::directory($this->context), 'scope' => $this->scope, 'location' => $location]);

        return $id;
    }

    protected function messages(): Builder
    {
        // @phpstan-ignore filament.directQuery (All message lookups, including replies, are restricted to this audience.)
        return DB::table('filament_discussion_messages')->where('scope', $this->scope);
    }

    protected function followers(): Builder
    {
        // @phpstan-ignore filament.directQuery (Followers belong to this audience, regardless of current access.)
        return DB::table('filament_discussion_followers')->where('scope', $this->scope);
    }

    protected function reads(): Builder
    {
        // @phpstan-ignore filament.directQuery (Only used with IDs from the scoped message query.)
        return DB::table('filament_discussion_reads')->where('participant', $this->participant);
    }

    public function isResolved(): bool
    {
        return (bool) $this->discussion()->value('resolved');
    }

    public function resolve(bool $resolved): void
    {
        $this->discussion()->upsert(['scope' => $this->scope, 'resolved' => $resolved], ['scope'], ['resolved']);
    }

    public function isFollowing(): bool
    {
        return $this->followers()->where('participant', $this->participant)->exists();
    }

    public function follow(bool $follow): void
    {
        if (! $follow) {
            $this->followers()->where('participant', $this->participant)->delete();

            return;
        }

        $this->saveOrigin();
        $this->followers()->insertOrIgnore(['scope' => $this->scope, 'participant' => $this->participant, 'identity' => $this->identity]);
    }

    /** @return list<string> */
    public function followerIdentities(): array
    {
        return array_values(array_filter($this->followers()->pluck('identity')->all(), is_string(...)));
    }

    public function hasMessage(string $id): bool
    {
        return $this->messages()->where('id', $id)->exists();
    }

    public function body(string $id): ?string
    {
        $body = $this->messages()->where('id', $id)->value('body');

        return is_string($body) ? $body : null;
    }

    /** @param list<string> $mentions */
    public function post(string $body, ?string $replyTo, array $mentions, bool $agent = false): string
    {
        return DB::connection()->transaction(function () use ($body, $replyTo, $mentions, $agent): string {
            $this->discussion()->insertOrIgnore(['scope' => $this->scope]);
            abort_if((bool) $this->discussion()->lockForUpdate()->value('resolved'), 409);

            if ($replyTo !== null) {
                abort_unless($this->hasMessage($replyTo), 404);
            }

            $id = $this->messages()->insertGetId([
                'scope' => $this->scope,
                'origin' => $this->saveOrigin(),
                'author' => $agent ? self::AGENT : $this->identity,
                'body' => $body,
                'reply_to' => $replyTo,
                'mentions' => json_encode($mentions, JSON_THROW_ON_ERROR),
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            if (! $agent) {
                $this->reads()->insert(['message_id' => $id, 'participant' => $this->participant]);
            }

            return (string) $id;
        }, 3);
    }

    /** @param list<string> $ids */
    public function markRead(array $ids): void
    {
        $rows = [];

        foreach ($this->messages()->whereIn('id', $ids)->pluck('id') as $id) {
            $rows[] = ['message_id' => $id, 'participant' => $this->participant];
        }

        if ($rows !== []) {
            $this->reads()->insertOrIgnore($rows);
        }
    }

    /** @return list<object{id: int|string, author: string, body: string, mentions: string, reply_to: int|string|null, created_at: string, seen: int|string|null}> */
    public function page(?string $cursor, ?string $focus, int $limit): array
    {
        $messages = $this->messages()->select('*')->selectSub(
            $this->reads()->select('message_id')->whereColumn('message_id', 'filament_discussion_messages.id'),
            'seen',
        );

        if ($focus !== null && $this->hasMessage($focus)) {
            $messages->where('id', '<=', $focus);
        } elseif ($cursor !== null) {
            $messages->where('id', '<', $cursor);
        }

        /** @var list<object{id: int|string, author: string, body: string, mentions: string, reply_to: int|string|null, created_at: string, seen: int|string|null}> $rows */
        $rows = $messages->orderByDesc('id')->limit($limit)->get()->all();

        return $rows;
    }
}
