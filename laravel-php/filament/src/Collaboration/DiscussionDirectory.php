<?php

namespace Filament\Collaboration;

use Closure;
use Filament\Context;
use Filament\Page;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Timeline;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @internal */
class DiscussionDirectory
{
    private const int PAGE_SIZE = 25;

    /** @return array<string, mixed> */
    public static function page(Context $context, string $tab, int $page): array
    {
        $counts = ['joined' => 0, 'following' => 0, 'unread' => 0, 'mentions' => 0];
        $viewer = $context->request->user();

        if (! $viewer instanceof Authenticatable) {
            return ['counts' => $counts, 'items' => []];
        }

        $identity = Audience::identity($viewer);
        $participant = hash('sha256', $identity);
        $destinations = self::destinations($context);

        if ($destinations === []) {
            return ['counts' => $counts, 'items' => []];
        }

        $scopes = array_keys($destinations);
        // @phpstan-ignore filament.directQuery (Only this participant's follows in reauthorized discussions.)
        $following = DB::table('filament_discussion_followers')->where('participant', $participant)->whereIn('scope', $scopes)->orderBy('scope')->pluck('scope')->flip()->all();
        // @phpstan-ignore filament.directQuery (Only reauthorized discussions and the current participant's read receipts.)
        $messages = DB::table('filament_discussion_messages as messages')
            ->leftJoin('filament_discussion_reads as reads', static fn (JoinClause $join): JoinClause => $join->on('reads.message_id', 'messages.id')->where('reads.participant', $participant))
            ->whereIn('messages.scope', $scopes)
            ->select(['messages.id', 'messages.scope', 'messages.origin', 'messages.author', 'messages.mentions', 'reads.message_id as seen'])
            ->orderByDesc('messages.id');

        $offset = ($page - 1) * self::PAGE_SIZE;
        $latest = [];
        $joined = [];
        $window = [];

        // Resolve each location once, and fetch message bodies only for the displayed page.
        /** @var object{id: int, scope: string, origin: ?string, author: string, mentions: string, seen: ?int} $message */
        foreach ($messages->cursor() as $message) {
            $locations = $destinations[$message->scope];
            $origin = $message->origin ?? array_key_first($locations);

            if (! isset($locations[$origin])) {
                continue;
            }

            $latest[$message->scope] ??= $message;

            if ($message->author === $identity) {
                $joined[$message->scope] = true;
            }

            $unread = $message->seen === null;
            /** @var list<string> $mentions */
            $mentions = json_decode($message->mentions, true, flags: JSON_THROW_ON_ERROR);
            $mentioned = in_array($identity, $mentions, true);
            $counts['unread'] += (int) $unread;
            $counts['mentions'] += (int) $mentioned;

            if ((($tab === 'unread' && $unread) || ($tab === 'mentions' && $mentioned)) && $counts[$tab] > $offset && count($window) < self::PAGE_SIZE) {
                $window[] = $message;
            }
        }

        $counts['joined'] = count($joined);
        $counts['following'] = count($following);

        if ($tab === 'joined' || $tab === 'following') {
            $selected = $tab === 'joined' ? $joined : $following;
            $window = array_slice(array_intersect_key($latest, $selected) + array_fill_keys(array_keys($selected), null), $offset, self::PAGE_SIZE, true);
        }

        // @phpstan-ignore filament.directQuery (IDs come only from the authorized window above.)
        $previews = DB::table('filament_discussion_messages')->whereIn('id', array_column($window, 'id'))->get(['id', 'body', 'created_at'])->keyBy('id');
        $items = [];

        foreach ($window as $scope => $message) {
            $locations = $destinations[$message->scope ?? $scope];
            $item = $locations[$message->origin ?? array_key_first($locations)];
            /** @var object{body: string, created_at: string}|null $preview */
            $preview = $message ? $previews->get($message->id) : null;

            if ($message) {
                $item['url'] .= '&entry=' . $message->id;
            }

            $items[] = $item + [
                'preview' => $preview ? Str::limit($preview->body, 180, '…') : null,
                'occurredAt' => $preview ? Carbon::parse($preview->created_at, 'UTC')->format('Y-m-d\TH:i:s.u\Z') : null,
                'read' => ! $message || $message->seen !== null,
            ];
        }

        return ['counts' => $counts, 'items' => $items];
    }

    /** @return array<string, non-empty-array<string, array{title: string, url: string}>> */
    private static function destinations(Context $context): array
    {
        // @phpstan-ignore filament.directQuery (The current panel and verified tenant only; each source checks access below.)
        $origins = DB::table('filament_discussion_origins')->where('directory', MessageStore::directory($context))->orderBy('id')->get();
        $destinations = [];

        /** @var object{id: string, scope: string, location: string} $origin */
        foreach ($origins as $origin) {
            /** @var array{route: string, page: string, record: ?string, component: string, source: string} $location */
            $location = json_decode($origin->location, true, flags: JSON_THROW_ON_ERROR);
            $destination = ComponentOrigin::resolve($context, $location, static function (Context $context, Component $component, Page $page, Closure $heading) use ($location, $origin): ?array {
                if (! $component instanceof Timeline) {
                    return null;
                }

                foreach ($component->getSources() as $source) {
                    if (! $source instanceof Discussion || $source->getKey() !== $location['source']) {
                        continue;
                    }

                    $conversation = $source->getConversation($context);

                    if (! $conversation?->belongsTo($origin->scope)) {
                        return null;
                    }

                    return ['title' => $source->getDiscussionTitle($page->getTitle(), $location['record'], $heading), 'url' => $conversation->url($location['component'])];
                }

                return null;
            });

            if ($destination !== null) {
                $destinations[$origin->scope][$origin->id] = $destination;
            }
        }

        return $destinations;
    }
}
