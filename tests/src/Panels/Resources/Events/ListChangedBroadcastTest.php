<?php

use Filament\Facades\Filament;
use Filament\Resources\Events\ListChangedBroadcast;
use Filament\Support\Enums\ModelEvent;
use Filament\Support\Events\RecordChangedBroadcast;
use Filament\Support\Facades\FilamentRealtime;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListPosts;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\Panels\Resources\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    config([
        'filament.broadcasting.echo' => ['broadcaster' => 'null'],
        'broadcasting.default' => 'pusher',
        'broadcasting.connections.pusher' => [
            'driver' => 'pusher',
            'key' => 'list-key',
            'secret' => 'list-secret',
            'app_id' => 'list',
            'options' => ['cluster' => 'mt1'],
        ],
    ]);

    Event::fake([RecordChangedBroadcast::class, ListChangedBroadcast::class]);
});

it('routes updates in strict mode and notifies the original tenant when its key was loaded', function (
    array $columns,
    array $transferRecipients,
    ModelEvent $event,
): void {
    $tenants = [
        'A' => User::factory()->create(),
        'B' => User::factory()->create(),
        'C' => User::factory()->create(),
    ];
    $post = Post::factory()->create(['author_id' => $tenants['A']->getKey()]);

    $panel = Filament::getPanel('tenancy')
        ->tenant(User::class, ownershipRelationship: 'author');

    Filament::setCurrentPanel($panel);
    PostResource::registerTenancyModelGlobalScope($panel);

    FilamentRealtime::subscribe(Post::class)
        ->onlyEvents([$event]);

    $channels = [];

    foreach ($tenants as $label => $tenant) {
        Filament::setTenant($tenant);

        $channels[$label] = 'private-' . livewire(ListPosts::class)
            ->instance()
            ->getListBroadcastChannel();
    }

    $record = Post::withoutGlobalScopes()
        ->select($columns)
        ->findOrFail($post->getKey());

    $wasStrict = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        DB::beginTransaction();

        try {
            (clone $record)->update(['author_id' => $tenants['C']->getKey()]);
        } finally {
            DB::rollBack();
        }

        $record->update(['title' => 'Rename in A']);

        DB::transaction(function () use ($record, $tenants): void {
            $record->update(['author_id' => $tenants['B']->getKey()]);
            $record->update(['title' => 'Rename in B']);

            Event::assertDispatchedTimes(ListChangedBroadcast::class, 1);
        });
    } finally {
        Model::preventAccessingMissingAttributes($wasStrict);
    }

    $recipients = Event::dispatched(ListChangedBroadcast::class)
        ->pluck(0)
        ->map(static function (ListChangedBroadcast $event) use ($channels): array {
            $destinations = array_map(strval(...), $event->broadcastOn());

            return array_keys(array_intersect($channels, $destinations));
        });

    expect($recipients->all())->toBe([['A'], $transferRecipients, ['B']]);
})
    ->with([
        'tenant key not selected' => [['id', 'title'], ['B']],
        'tenant key selected' => [['id', 'title', 'author_id'], ['A', 'B']],
    ])
    ->with([ModelEvent::Updated, ModelEvent::Saved]);

it('routes deletions to the tenant that owned the record', function (
    ModelEvent $event,
    string $method,
    array $columns,
    array $recipients,
): void {
    $tenant = User::factory()->create();
    $otherTenant = User::factory()->create();
    $post = Post::factory()->create(['author_id' => $tenant->getKey()]);

    $panel = Filament::getPanel('tenancy')
        ->tenant(User::class, ownershipRelationship: 'author');

    Filament::setCurrentPanel($panel);
    PostResource::registerTenancyModelGlobalScope($panel);

    FilamentRealtime::subscribe(Post::class)
        ->onlyEvents([$event]);

    $channels = [];

    foreach (['owner' => $tenant, 'other' => $otherTenant] as $label => $channelTenant) {
        Filament::setTenant($channelTenant);

        $channels[$label] = 'private-' . livewire(ListPosts::class)
            ->instance()
            ->getListBroadcastChannel();
    }

    Post::withoutGlobalScopes()
        ->select($columns)
        ->findOrFail($post->getKey())
        ->{$method}();

    $dispatched = Event::dispatched(ListChangedBroadcast::class)
        ->pluck(0)
        ->map(static fn (ListChangedBroadcast $event): array => array_keys(array_intersect($channels, array_map(strval(...), $event->broadcastOn()))))
        ->all();

    expect($dispatched)->toBe($recipients);
})->with([
    'trashed without the tenant key' => [ModelEvent::Trashed, 'delete', ['id'], [['owner']]],
    'trashed with the tenant key' => [ModelEvent::Trashed, 'delete', ['id', 'author_id'], [['owner']]],
    'deleted with the tenant key' => [ModelEvent::Deleted, 'delete', ['id', 'author_id'], [['owner']]],
    'force deleted with the tenant key' => [ModelEvent::ForceDeleted, 'forceDelete', ['id', 'author_id'], [['owner']]],
    // The row is gone, so no tenant can be recovered. The non-tenant panel still receives its own channel.
    'force deleted without the tenant key' => [ModelEvent::ForceDeleted, 'forceDelete', ['id'], [[]]],
]);
