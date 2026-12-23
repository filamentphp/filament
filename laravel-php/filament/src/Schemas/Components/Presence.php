<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Collaboration\Audience;
use Filament\Context;
use Illuminate\Support\Facades\Crypt;
use LogicException;

class Presence extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected ?string $name = null;

    protected ?Closure $authorizeUsing = null;

    public function __construct(
        protected bool $forRecord,
    ) {
        $this->key('presence');
    }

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

    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function validate(): void
    {
        if (! $this->authorizeUsing || blank($this->getKey())) {
            throw new LogicException('Presence requires a key and an `authorizeUsing()` callback.');
        }
    }

    public function getType(): string
    {
        return 'presence';
    }

    /** @internal */
    public function audience(Context $context): ?Audience
    {
        return Audience::resolve($context, $this->forRecord, $this->authorizeUsing ?? throw new LogicException('Missing audience check.'), $this->name);
    }

    /** @internal */
    public function matchesForm(Context $context, Audience $audience): bool
    {
        return $this->forRecord ? $this->audience($context)?->key === $audience->key : $context->getSubjectScope() === null;
    }

    /**
     * @internal
     *
     * @return array{channel: string, scope: string}
     */
    public function subscription(Context $context, Audience $audience, string $identity): array
    {
        $channel = 'private-filament.presence.' . hash_hmac('sha256', $audience->key, Crypt::getKey());
        $binding = [$channel, $audience->page, $context->getComponentDefinitionPath(), $identity];

        return ['channel' => $channel, 'scope' => hash_hmac('sha256', serialize($binding), Crypt::getKey())];
    }

    public function getProps(Context $context): array
    {
        $audience = $this->audience($context);
        $participant = $audience?->current();

        return $participant ? ['subscription' => $this->subscription($context, $audience, Audience::identity($participant))] : [];
    }
}
