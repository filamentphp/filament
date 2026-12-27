<?php

namespace Filament\History;

use Closure;
use Filament\Actor;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

class Change
{
    protected ?Actor $requester = null;

    protected ?Actor $actor = null;

    protected ?string $group = null;

    protected ?string $reason = null;

    public function __construct(
        protected string $source,
    ) {
        if (blank($source)) {
            throw new InvalidArgumentException('A change needs a source.');
        }
    }

    public static function make(string $source): static
    {
        return app(static::class, ['source' => $source]);
    }

    public function requestedBy(?Authenticatable $user, ?string $guard = null): static
    {
        $this->requester = $user ? Actor::user($user, $guard) : null;

        return $this;
    }

    public function performedBy(Actor | Authenticatable | null $actor): static
    {
        $this->actor = $actor instanceof Authenticatable ? Actor::user($actor) : $actor;

        return $this;
    }

    public function group(?string $id): static
    {
        $this->group = $id;

        return $this;
    }

    public function reason(?string $reason): static
    {
        $this->reason = $reason;

        return $this;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(Closure $callback): mixed
    {
        $current = app(CurrentChange::class);
        $previous = $current->change;
        $current->change = $this;

        try {
            return $callback();
        } finally {
            $current->change = $previous;
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'requestedBy' => $this->requester,
            'performedBy' => $this->actor,
            'group' => $this->group,
            'reason' => $this->reason,
        ];
    }
}
