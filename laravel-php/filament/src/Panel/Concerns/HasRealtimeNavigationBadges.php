<?php

namespace Filament\Panel\Concerns;

use Filament\Context;
use Filament\Page;
use Filament\Realtime;
use Filament\Resources;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait HasRealtimeNavigationBadges
{
    /** @var list<class-string<Resources\Resource> | string> */
    protected array $realtimeNavigationBadges = [];

    /** @param list<class-string<Resources\Resource> | string> $resources */
    public function realtimeNavigationBadges(array $resources): static
    {
        $this->realtimeNavigationBadges = $resources;

        return $this;
    }

    /** @return list<class-string<Resources\Resource> | string> */
    public function getRealtimeNavigationBadges(): array
    {
        return $this->realtimeNavigationBadges;
    }

    /**
     * @internal
     *
     * @return list<array{channel: string, scope: string}>
     */
    public function getRealtimeNavigationSubscriptions(Context $context): array
    {
        $realtime = app(Realtime::class);
        $subscriptions = [];

        foreach ($this->getRealtimeNavigationBadges() as $name) {
            $resource = $this->getResource($name);

            // A list signal reveals when its model changes, so only viewers of the list may join.
            if (! $resource->canViewAny()) {
                continue;
            }

            try {
                $subscriptions[] = $realtime->bind($context, $realtime->resourceListChannel($context, $this, $resource), ['navigation']);
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 403) {
                    throw $exception;
                }
            }
        }

        return $subscriptions;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     */
    public function handleRealtimeNavigation(Context $context, Page $page, string $method, array $arguments): mixed
    {
        $subscriptions = $this->getRealtimeNavigationSubscriptions($context);
        abort_if($subscriptions === [], 404);

        if ($method === 'getNavigation') {
            return $this->getNavigationProps($page);
        }

        abort_unless($method === 'filament:authorizeRealtime', 404);

        foreach ($subscriptions as $subscription) {
            if (($arguments['scope'] ?? null) === $subscription['scope']) {
                return app(Realtime::class)->authorize($subscription['channel'], $arguments['socketId'] ?? null);
            }
        }

        abort(404);
    }
}
