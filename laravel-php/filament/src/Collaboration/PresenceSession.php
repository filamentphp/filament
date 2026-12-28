<?php

namespace Filament\Collaboration;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Realtime;
use Filament\Schemas\Components\Presence;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Facades\Cache;

/**
 * @internal
 *
 * @phpstan-type Focus array{page: string, form: string, path: string}
 * @phpstan-type Members array<string, array{identity: string, focus: Focus|null, expires: int, left: bool}>
 */
class PresenceSession
{
    /** @var array<string, array{Context, FormState, Tree}|null> */
    private array $forms = [];

    public function __construct(
        private readonly Context $context,
        private readonly Tree $page,
        private readonly FormState $state,
    ) {}

    /** @param array<string, mixed> $arguments */
    public function handle(string $component, ?string $form, array $arguments): mixed
    {
        [$context, $state, $tree] = $form === null
            ? [$this->context, $this->state, $this->page]
            : ($this->form($form) ?? abort(404));
        $entry = $tree->find($component);

        if (! $entry?->component instanceof Presence || $entry->isHidden($context, $state)) {
            abort(404);
        }

        $presence = $entry->component;
        $here = $entry->context($context, $state);
        $audience = $presence->audience($here) ?? abort(404);
        $identity = Audience::identity($audience->current() ?? abort(403));
        $subscription = $presence->subscription($here, $audience, $identity);
        abort_unless(($arguments['scope'] ?? null) === $subscription['scope'], 403);
        $channel = $subscription['channel'];

        if (isset($arguments['socketId'])) {
            return app(Realtime::class)->authorize($channel, $arguments['socketId']);
        }

        $tab = $arguments['tab'] ?? null;

        if (! is_string($tab) || ! preg_match('/\A[a-f0-9-]{36}\z/', $tab)) {
            abort(422);
        }

        $session = hash('sha256', $identity . $tab);
        $focus = $this->focus($arguments['focus'] ?? null, $presence, $audience);
        $member = ['identity' => $identity, 'focus' => $focus];
        $leave = ($arguments['leave'] ?? false) === true;

        // Don't hold the shared lock during permission checks or network calls.
        /** @var array{Members, bool} $snapshot */
        $snapshot = Cache::lock($channel . ':lock', 5)->block(2, static function () use ($channel, $session, $member, $leave): array {
            $now = now()->getTimestamp();
            /** @var Members $previous */
            $previous = Cache::get($channel, []);
            $members = array_filter($previous, static fn (array $entry): bool => $entry['expires'] > $now);
            $changed = count($previous) !== count($members);

            // Keep a departed tab until its last in-flight heartbeat has expired.
            $existing = $members[$session] ?? null;

            if (! ($existing['left'] ?? false)) {
                $changed = $changed || ($existing === null ? ! $leave : $leave || $existing['focus'] !== $member['focus']);
                $members[$session] = $member + ['expires' => $now + 30, 'left' => $leave];
            }
            Cache::put($channel, $members, 30);

            return [$members, $changed];
        });

        [$members, $changed] = $snapshot;

        if ($changed) {
            rescue(static fn () => app(Broadcaster::class)->broadcast([$channel], 'filament.subject.changed'));
        }

        $people = [];

        foreach ($members as $member) {
            $other = $member['identity'];

            if ($leave || $member['left'] || $other === $identity) {
                continue;
            }

            if (! isset($people[$other])) {
                $participant = $audience->participant($other);

                if (! $participant) {
                    continue;
                }
                $people[$other] = ['name' => Audience::displayName($participant), 'fields' => []];
            }
            $field = $member['focus'];

            if ($field !== null && $field['page'] === $audience->page && $field === $this->focus($field, $presence, $audience)) {
                $people[$other]['fields'][] = ['form' => $field['form'], 'path' => $field['path']];
            }
        }

        return array_values($people);
    }

    /** @return array{Context, FormState, Tree}|null */
    private function form(string $key): ?array
    {
        $entry = $this->page->find($key);

        if (! $entry?->component instanceof Form || $entry->isHidden($this->context, $this->state)) {
            return null;
        }

        return $this->forms[$key] ??= $entry->component->resolveInitialState($this->context, $key);
    }

    /** @return Focus|null */
    private function focus(mixed $focus, Presence $presence, Audience $audience): ?array
    {
        if (! is_array($focus) || ! is_string($focus['form'] ?? null) || ! is_string($focus['path'] ?? null)) {
            return null;
        }
        $form = $this->form($focus['form']);

        if (! $form) {
            return null;
        }
        [$context, $state, $tree] = $form;

        if (! $presence->matchesForm($context, $audience)) {
            return null;
        }

        foreach ($tree->fields() as $entry) {
            if ($entry->path !== $focus['path'] || $entry->component->getType() === 'hidden' || $entry->isHidden($context, $state)) {
                continue;
            }

            // A repeated item's position can refer to a different row in another session.
            if (array_any($entry->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->isCollectionField())) {
                return null;
            }

            return [
                'page' => $audience->page,
                'form' => $focus['form'],
                'path' => $entry->path,
            ];
        }

        return null;
    }
}
