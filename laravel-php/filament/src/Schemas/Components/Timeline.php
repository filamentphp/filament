<?php

namespace Filament\Schemas\Components;

use Filament\Context;
use Filament\Notifications\Notification;
use Filament\Notifications\ResolvesDatabaseNotifications;
use Filament\Schemas\Contracts\ProvidesSurfaces;
use Filament\Schemas\Contracts\RendersDisabledState;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use LogicException;

class Timeline extends Component implements RendersDisabledState, ResolvesDatabaseNotifications
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var list<TimelineSource> */
    protected array $sources = [];

    public static function make(): static
    {
        return app(static::class);
    }

    public function getType(): string
    {
        return 'timeline';
    }

    public function getKey(): string
    {
        return parent::getKey() ?? 'timeline';
    }

    /** @param list<TimelineSource> $sources */
    public function sources(array $sources): static
    {
        $this->sources = $sources;

        return $this;
    }

    /** @return list<TimelineSource> */
    public function getSources(): array
    {
        return $this->sources;
    }

    /** @internal */
    public function resolveDatabaseNotification(Context $context, string $sourceKey, array $reference): ?Notification
    {
        foreach ($this->getSources() as $source) {
            if ($source->getKey() === $sourceKey && $source instanceof ResolvesDatabaseNotifications) {
                return $source->resolveDatabaseNotification($context, $sourceKey, $reference);
            }
        }

        return null;
    }

    public function validate(): void
    {
        $keys = [];

        foreach ($this->getSources() as $source) {
            $key = $source->getKey();

            if (blank($key) || str_contains($key, ':') || isset($keys[$key])) {
                throw new LogicException('Timeline sources need unique, nonempty keys without colons.');
            }

            $keys[$key] = true;
        }
    }

    protected function resolveSurfaces(): array
    {
        $surfaces = parent::resolveSurfaces();

        foreach ($this->getSources() as $source) {
            if (! $source instanceof ProvidesSurfaces) {
                continue;
            }

            foreach ($source->getSurfaces() as $name => $surface) {
                if (isset($surfaces[$name])) {
                    throw new LogicException("Timeline surface [{$name}] is already registered.");
                }

                $surfaces[$name] = $surface;
            }
        }

        return $surfaces;
    }

    public function getMethods(): array
    {
        $methods = parent::getMethods();
        $methods['getTimeline'] = Method::make($this->page(...));

        foreach ($this->getSources() as $source) {
            foreach ($source->getMethods() as $name => $method) {
                $methods[$source->getKey() . ':' . $name] = $method;
            }
        }

        return $methods;
    }

    public function getProps(Context $context): array
    {
        return $this->page($context, []);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function page(Context $context, array $arguments): array
    {
        $input = $arguments['cursors'] ?? [];
        $focus = $arguments['focus'] ?? null;

        if (! is_array($input)) {
            abort(422);
        }

        $cursors = [];

        foreach ($input as $name => $cursor) {
            if (! is_string($cursor)) {
                abort(422);
            }

            $cursors[$name] = $cursor;
        }

        $focusSource = null;
        $focusId = null;

        if ($focus !== null) {
            if (! is_array($focus) || ! is_string($focus['source'] ?? null) || ! is_string($focus['id'] ?? null)) {
                abort(422);
            }

            $focusSource = $focus['source'];
            $focusId = $focus['id'];
        }

        $sources = [];

        foreach ($this->getSources() as $source) {
            $key = $source->getKey();
            $page = $source->getPage(
                $context->inside(''),
                $cursors[$key] ?? null,
                $focusSource === $key ? $focusId : null,
            );

            if ($page === null) {
                continue;
            }

            $sources[] = [
                'key' => $key,
                'type' => $source->getType(),
                'props' => (object) $page->props,
                'entries' => array_map(static fn (array $entry): array => [
                    'id' => $entry['id'],
                    'occurredAt' => $entry['occurredAt'],
                    'data' => (object) $entry['data'],
                ], $page->entries),
                'nextCursor' => $page->nextCursor,
            ];
        }

        return ['sources' => $sources];
    }
}
