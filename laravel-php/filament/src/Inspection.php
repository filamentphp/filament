<?php

namespace Filament;

use ArrayObject;
use Closure;
use Filament\Forms\FormState;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Facades\Auth;
use JsonSerializable;
use Throwable;

/**
 * Describes which interfaces expose a panel's reads and actions, and the restrictions each one applies,
 * without running an action or reading a record.
 */
class Inspection implements JsonSerializable
{
    protected ?Authenticatable $user = null;

    /** @var array<string, mixed> */
    protected array $state = [];

    public function __construct(
        protected Panel $panel,
    ) {}

    public static function make(Panel $panel): static
    {
        return app(static::class, ['panel' => $panel]);
    }

    /** @param array<string, mixed> $state */
    public function as(?Authenticatable $user, array $state = []): static
    {
        $inspection = clone $this;
        $inspection->user = $user;
        $inspection->state = $state;

        return $inspection;
    }

    /** @internal */
    public function isResolved(): bool
    {
        return $this->user !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return self::normalize($this->collect());
    }

    /**
     * Turns empty JSON objects into arrays, so saved inspections compare equal to fresh ones.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function normalize(array $facts): array
    {
        return array_map(self::normalizeValue(...), $facts);
    }

    private static function normalizeValue(mixed $value): mixed
    {
        return (is_array($value) || ($value instanceof ArrayObject)) ? array_map(self::normalizeValue(...), (array) $value) : $value;
    }

    /** @return array<string, mixed> */
    private function collect(): array
    {
        if ($this->user === null) {
            return $this->panel->getInspectionFacts($this);
        }

        // Policies and callbacks read the caller from the guard in the console and from the request during a request.
        $guard = Auth::guard();
        $previous = $guard->hasUser() ? $guard->user() : null;
        $request = request();
        $resolver = $request->getUserResolver();
        $user = $this->user;
        // Signing the caller in mustn't run `Authenticated` listeners, which could write.
        $events = ($guard instanceof SessionGuard) ? $guard->getDispatcher() : null;

        if ($guard instanceof SessionGuard && $events instanceof Dispatcher) {
            $guard->setDispatcher(new NullDispatcher($events));
        }

        $guard->setUser($user);
        $request->setUserResolver(static fn (): Authenticatable => $user);

        try {
            return $this->panel->getInspectionFacts($this);
        } finally {
            $request->setUserResolver($resolver);

            if ($previous === null) {
                Auth::forgetUser();
            } else {
                $guard->setUser($previous);
            }

            if ($guard instanceof SessionGuard && $events instanceof Dispatcher) {
                $guard->setDispatcher($events);
            }
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->collect();
    }

    /**
     * Lists each fact or group of facts that differs between two inspections, by its dotted path.
     *
     * @param  self | array<string, mixed>  $before
     * @param  self | array<string, mixed>  $after
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    public static function compare(self | array $before, self | array $after): array
    {
        $changes = [];
        self::diff($before instanceof self ? $before->toArray() : $before, $after instanceof self ? $after->toArray() : $after, '', $changes);

        return $changes;
    }

    /** @param list<array{path: string, before: mixed, after: mixed}> $changes */
    private static function diff(mixed $before, mixed $after, string $path, array &$changes): void
    {
        if (self::isGroup($before) && self::isGroup($after)) {
            foreach (array_keys([...$before, ...$after]) as $key) {
                self::diff($before[$key] ?? null, $after[$key] ?? null, ltrim("{$path}.{$key}", '.'), $changes);
            }

            return;
        }

        if ($before !== $after) {
            $changes[] = ['path' => $path, 'before' => $before, 'after' => $after];
        }
    }

    /**
     * Whether a value groups more facts, rather than being a fact or a list.
     *
     * @phpstan-assert-if-true array<string, mixed> $value
     *
     * @internal
     */
    public static function isGroup(mixed $value): bool
    {
        return is_array($value) && ($value !== []) && ! array_is_list($value) && ! isset($value['state']);
    }

    /**
     * @return array{state: 'none'}
     *
     * @internal
     */
    public static function none(): array
    {
        return ['state' => 'none'];
    }

    /**
     * @return array{state: 'fixed', value: mixed}
     *
     * @internal
     */
    public static function fixed(mixed $value): array
    {
        return ['state' => 'fixed', 'value' => $value];
    }

    /**
     * @return array{state: 'unknown', reason: string}
     *
     * @internal
     */
    public static function unknown(string $reason): array
    {
        return ['state' => 'unknown', 'reason' => $reason];
    }

    /**
     * Describes a setting that a callback, expression or policy decides, and resolves it for the caller
     * when `$resolve` doesn't need a record.
     *
     * @param  (Closure(): mixed) | null  $resolve
     * @return array{state: 'dynamic', source: string, resolved?: mixed}
     *
     * @internal
     */
    public function dynamic(string $source, ?Closure $resolve = null): array
    {
        $fact = ['state' => 'dynamic', 'source' => $source];

        if ($this->isResolved() && ($resolve !== null)) {
            try {
                $resolved = $resolve();
            } catch (Throwable) {
                return $fact;
            }

            // Only report on/off and numeric results, which can't carry record data.
            if (is_bool($resolved) || is_int($resolved) || is_float($resolved)) {
                $fact['resolved'] = $resolved;
            }
        }

        return $fact;
    }

    /**
     * Describes a boolean, numeric or text setting that may be a callback or expression.
     *
     * @param  (Closure(): mixed) | null  $resolve
     * @return array<string, mixed>
     *
     * @internal
     */
    public function setting(mixed $value, string $name, ?Closure $resolve = null): array
    {
        return match (true) {
            $value instanceof Closure => $this->dynamic("{$name} callback", $resolve),
            $value instanceof Expression => $this->dynamic("{$name} expression", $resolve),
            ($value === null) || ($value === false) => self::none(),
            default => self::fixed($value),
        };
    }

    /** @internal */
    public function context(): Context
    {
        return app(Context::class, ['request' => request(), 'state' => new FormState($this->state)]);
    }
}
