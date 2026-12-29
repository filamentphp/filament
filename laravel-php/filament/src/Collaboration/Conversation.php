<?php

namespace Filament\Collaboration;

use Closure;
use Filament\Localization;
use Filament\Notifications\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use LogicException;

/** @internal */
class Conversation
{
    protected MessageStore $store;

    public function __construct(
        protected Audience $audience,
        protected string $sourceKey,
        protected string $identity,
        protected bool $readOnly,
        protected bool $replyable,
        protected bool $resolvable,
        protected ?Closure $mentionableUsersUsing,
    ) {
        $this->store = new MessageStore($audience->key, $identity, $audience->context, $sourceKey);
    }

    public function scope(): string
    {
        return hash_hmac('sha256', $this->audience->key . $this->identity, Crypt::getKey());
    }

    /** @return array<string, bool|string> */
    public function props(): array
    {
        return [
            'scope' => $this->scope(),
            'readOnly' => $this->readOnly,
            'replyable' => $this->replyable,
            'resolvable' => $this->resolvable,
            'mentionable' => ! $this->readOnly && $this->mentionableUsersUsing !== null,
            'following' => $this->store->isFollowing(),
            'resolved' => $this->store->isResolved(),
        ];
    }

    /** @return list<array{id: string, occurredAt: string, data: array<string, mixed>}> */
    public function entries(?string $cursor, ?string $focus, int $limit): array
    {
        $cursor = $this->validId($cursor) ? $cursor : null;
        $focus = $this->validId($focus) ? $focus : null;

        $entries = [];
        $names = [];

        foreach ($this->store->page($cursor, $focus, $limit) as $message) {
            $mentions = [];
            /** @var list<string> $identities */
            $identities = json_decode($message->mentions, true, flags: JSON_THROW_ON_ERROR);

            foreach ([$message->author, ...$identities] as $identity) {
                if (! array_key_exists($identity, $names)) {
                    $participant = $this->audience->participant($identity);
                    $names[$identity] = $participant ? Audience::displayName($participant) : null;
                }
            }

            foreach ($identities as $identity) {
                if ($names[$identity] !== null) {
                    $mentions[] = $names[$identity];
                }
            }

            $entries[] = [
                'id' => (string) $message->id,
                'occurredAt' => Carbon::parse($message->created_at, 'UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'data' => [
                    'author' => $names[$message->author],
                    'body' => $message->body,
                    'replyTo' => $message->reply_to === null ? null : (string) $message->reply_to,
                    'mentions' => $mentions,
                    'read' => $message->seen !== null,
                ],
            ];
        }

        return $entries;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return list<array{key: string, name: string}>
     */
    public function search(array $arguments): array
    {
        abort_if($this->readOnly || $this->store->isResolved(), 403);
        $search = $arguments['search'] ?? null;

        if (! is_string($search) || mb_strlen($search) > 100) {
            abort(422);
        }

        $options = [];

        foreach ($this->candidates($search) as $key => $participant) {
            $options[] = ['key' => $key, 'name' => Audience::displayName($participant)];
        }

        return $options;
    }

    /** @return array<string, Authenticatable> */
    protected function candidates(string $search): array
    {
        if (! $this->mentionableUsersUsing) {
            abort(403);
        }

        $users = ($this->mentionableUsersUsing)($search);

        if (! is_iterable($users)) {
            throw new LogicException('`mentionableUsersUsing()` must return an iterable of users.');
        }

        $candidates = [];

        foreach ($users as $user) {
            if (! $user instanceof Authenticatable) {
                throw new LogicException('Mention candidates must implement `Authenticatable`.');
            }

            $identity = Audience::identity($user);
            $participant = $this->audience->participant($identity);

            if ($participant && $identity !== $this->identity) {
                $key = hash_hmac('sha256', $this->scope() . $identity, Crypt::getKey());
                $candidates[$key] = $participant;
            }

            if (count($candidates) === 20) {
                break;
            }
        }

        return $candidates;
    }

    /** @param array<array-key, mixed> $arguments */
    public function post(array $arguments): string
    {
        abort_if($this->readOnly, 403);
        Validator::make($arguments, [
            'body' => ['required', 'string', 'max:5000'],
            'mentions' => ['sometimes', 'array', 'list', 'max:10'],
            'mentions.*' => ['array:key,search'],
            'mentions.*.key' => ['required', 'string', 'distinct', 'size:64'],
            'mentions.*.search' => ['present', 'string', 'max:100'],
        ])->validate();
        $replyTo = $arguments['replyTo'] ?? null;

        if ($replyTo !== null) {
            abort_unless($this->replyable, 403);

            if (! $this->validId($replyTo)) {
                abort(404);
            }
        }

        $mentions = [];
        /** @var list<array{search: string, key: string}> $selected */
        $selected = $arguments['mentions'] ?? [];

        foreach ($selected as $mention) {
            $participant = $this->candidates($mention['search'])[$mention['key']] ?? abort(422);
            $mentions[] = Audience::identity($participant);
        }

        /** @var string $body */
        $body = $arguments['body'];

        $id = $this->store->post(trim($body), $replyTo, $mentions);
        DB::afterCommit(fn () => $this->notifyParticipants($id, $mentions));

        return $id;
    }

    /** @param list<string> $mentions */
    protected function notifyParticipants(string $id, array $mentions): void
    {
        $context = $this->audience->context;

        $componentKey = DatabaseNotifications::referenceComponentKey($context);

        if ($componentKey === null) {
            return;
        }

        $followers = rescue(fn (): array => $this->store->followerIdentities(), []);

        foreach (array_unique([...$mentions, ...$followers]) as $identity) {
            if ($identity === $this->identity) {
                continue;
            }

            rescue(function () use ($context, $componentKey, $identity, $id): void {
                $recipient = $this->audience->participant($identity);

                if ($recipient instanceof Model) {
                    DatabaseNotifications::storeReference($context, $recipient, $componentKey, $this->sourceKey, ['scope' => $this->audience->key, 'id' => $id]);
                }
            });
        }
    }

    /** @param array<string, mixed> $reference */
    public function notification(array $reference): ?Notification
    {
        $id = $reference['id'] ?? null;
        $context = $this->audience->context;
        $componentKey = DatabaseNotifications::referenceComponentKey($context);

        if ($componentKey === null || ($reference['scope'] ?? null) !== $this->audience->key || ! is_string($id) || ! $this->validId($id) || ! $this->store->hasMessage($id)) {
            return null;
        }

        $url = $this->url($componentKey) . '&entry=' . $id;

        return Notification::make()
            ->title(Localization::get('filament-panels::collaboration.notifications.message.title'))
            ->body(new HtmlString('<a href="' . e($url) . '">' . e(Localization::get('filament-panels::collaboration.notifications.message.actions.view.label')) . '</a>'));
    }

    public function url(string $componentKey): string
    {
        return $this->audience->context->request->url() . '#' . http_build_query(['timeline' => $componentKey, 'source' => $this->sourceKey]);
    }

    public function belongsTo(string $scope): bool
    {
        return $this->audience->key === $scope;
    }

    /** @param array<array-key, mixed> $arguments */
    public function follow(array $arguments): void
    {
        if (! is_bool($arguments['following'] ?? null)) {
            abort(422);
        }

        $this->store->follow($arguments['following']);
    }

    /** @param array<array-key, mixed> $arguments */
    public function resolve(array $arguments): void
    {
        abort_unless($this->resolvable, 403);

        if (! is_bool($arguments['resolved'] ?? null)) {
            abort(422);
        }

        $this->store->resolve($arguments['resolved']);
    }

    /** @param array<array-key, mixed> $arguments */
    public function markRead(array $arguments): void
    {
        $ids = $arguments['ids'] ?? null;

        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 100) {
            abort(422);
        }

        $valid = [];

        foreach ($ids as $id) {
            if (! $this->validId($id)) {
                abort(422);
            }

            $valid[] = $id;
        }

        $this->store->markRead($valid);
    }

    /** @phpstan-assert-if-true =string $id */
    protected function validId(mixed $id): bool
    {
        return is_string($id) && (string) (int) $id === $id && (int) $id > 0;
    }
}
