<?php

namespace Filament\Collaboration;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Notifications\ResolvesDatabaseNotifications;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;

class Discussion implements ResolvesDatabaseNotifications, TimelineSource
{
    protected ?Closure $authorizeUsing = null;

    protected ?Closure $mentionableUsersUsing = null;

    protected bool | Closure $shouldAllowAgentParticipation = false;

    protected bool | Closure $isReadOnly = false;

    protected bool | Closure $isReplyable = true;

    protected bool | Closure $isResolvable = true;

    protected ?string $name = null;

    public function __construct(
        protected bool $forRecord,
    ) {}

    public static function forPage(): static
    {
        return app(static::class, ['forRecord' => false]);
    }

    public static function forRecord(): static
    {
        return app(static::class, ['forRecord' => true]);
    }

    public function name(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function authorizeUsing(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function mentionableUsersUsing(?Closure $callback): static
    {
        $this->mentionableUsersUsing = $callback;

        return $this;
    }

    public function allowAgentParticipation(bool | Closure $condition = true): static
    {
        $this->shouldAllowAgentParticipation = $condition;

        return $this;
    }

    public function readOnly(bool | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    public function replyable(bool | Closure $condition = true): static
    {
        $this->isReplyable = $condition;

        return $this;
    }

    public function resolvable(bool | Closure $condition = true): static
    {
        $this->isResolvable = $condition;

        return $this;
    }

    public function getKey(): string
    {
        return $this->name ?? 'discussion';
    }

    public function getType(): string
    {
        return 'discussion';
    }

    /**
     * @internal
     *
     * @param  Closure(): ?string  $heading
     */
    public function getDiscussionTitle(string $pageTitle, ?string $record, Closure $heading): string
    {
        if ($this->forRecord) {
            $pageTitle .= $record === null ? ' · ' . ($heading() ?? Localization::get('filament-panels::collaboration.record_discussion')) : ' #' . $record;
        }

        return $this->name === null ? $pageTitle : $pageTitle . ' · ' . $this->name;
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $conversation = $this->getConversation($context);

        if (! $conversation) {
            return null;
        }

        $entries = $conversation->entries($cursor, $focus, 26);
        $nextCursor = null;

        if (count($entries) > 25) {
            array_pop($entries);
            $nextCursor = $entries[array_key_last($entries)]['id'];
        }

        return new TimelinePage($entries, $nextCursor, $conversation->props());
    }

    /** @internal */
    public function resolveDatabaseNotification(Context $context, string $sourceKey, array $reference): ?Notification
    {
        return $this->getConversation($context)?->notification($reference);
    }

    /** @internal */
    public function getConversation(Context $context): ?Conversation
    {
        $audience = Audience::resolve($context, $this->forRecord, $this->authorizeUsing, $this->name);
        $participant = $audience?->current();

        if (! $audience || ! $participant) {
            return null;
        }

        $parameters = ['participant' => $participant];
        $readOnly = $context->evaluateBoolean($this->isReadOnly, parameters: $parameters);

        return new Conversation(
            $audience,
            $this->getKey(),
            Audience::identity($participant),
            $readOnly,
            ! $readOnly && $context->evaluateBoolean($this->isReplyable, parameters: $parameters),
            ! $readOnly && $context->evaluateBoolean($this->isResolvable, parameters: $parameters),
            $this->mentionableUsersUsing === null ? null : fn (string $search): mixed => $context->evaluate($this->mentionableUsersUsing, parameters: [...$parameters, 'search' => $search]),
            fn (): bool => $context->evaluateBoolean($this->shouldAllowAgentParticipation, parameters: $parameters),
        );
    }

    /**
     * @internal
     *
     * @return array<string, Method>
     */
    public function getMethods(): array
    {
        return [
            'searchMentions' => Method::make(fn (Context $context, array $arguments): array => $this->forRequest($context, $arguments)->search($arguments)),
            'post' => Method::write(fn (Context $context, array $arguments): string => $this->forRequest($context, $arguments)->post($arguments)),
            'askAgent' => Method::write(fn (Context $context, array $arguments): bool => $this->forRequest($context, $arguments)->askAgent($arguments)),
            'follow' => Method::write(fn (Context $context, array $arguments) => $this->forRequest($context, $arguments)->follow($arguments)),
            'resolve' => Method::write(fn (Context $context, array $arguments) => $this->forRequest($context, $arguments)->resolve($arguments)),
            'markRead' => Method::write(fn (Context $context, array $arguments) => $this->forRequest($context, $arguments)->markRead($arguments)),
        ];
    }

    /** @param array<array-key, mixed> $arguments */
    protected function forRequest(Context $context, array $arguments): Conversation
    {
        $conversation = $this->getConversation($context);

        if (! $conversation || ($arguments['scope'] ?? null) !== $conversation->scope()) {
            abort(404);
        }

        return $conversation;
    }
}
