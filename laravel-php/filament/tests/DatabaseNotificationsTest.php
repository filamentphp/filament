<?php

namespace Filament\Tests\DatabaseNotifications;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Models\Contracts\HasTenants;
use Filament\Notifications\DatabaseNotifications;
use Filament\Notifications\FilamentBroadcastChannel;
use Filament\Notifications\Notification;
use Filament\Notifications\ResolvesDatabaseNotifications;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

class NotificationBroadcaster extends NullBroadcaster
{
    public array $signals = [];

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        $this->signals[] = [$channels, $event, $payload];
    }

    public function validAuthenticationResponse($request, $result): array
    {
        return ['auth' => $request->socket_id . ':' . $request->channel_name];
    }
}

class Recipient extends User implements HasTenants
{
    use Notifiable;

    public function getTenants(Panel $panel): array
    {
        return Organization::whereIn('slug', ['north', 'south'])->get()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->slug, ['north', 'south'], true);
    }
}

class Organization extends Model
{
    public $timestamps = false;

    public function getMorphClass(): string
    {
        return 'organization';
    }
}

class Source extends Text implements ResolvesDatabaseNotifications
{
    public bool $allowed = true;

    public array $origins = [];

    public function resolveDatabaseNotification(Context $context, string $sourceKey, array $reference): ?Notification
    {
        $this->origins[] = $context->request;
        expect($context->getSubject())->toBe(['project' => 51])
            ->and($context->request->user()->getKey())->toBe(1)
            ->and($context->request->getRequestUri())->toBe('/admin/projects')
            ->and($context->request->session()->get('reviewer'))->toBe('recipient')
            ->and($context->request->all())->toBe([])
            ->and($sourceKey)->toBe('discussion');

        abort_if($reference['id'] === '32', 403);

        return $this->allowed ? Notification::make()->title('Message ' . $reference['id']) : null;
    }
}

beforeEach(function (): void {
    Schema::create('notifications', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $table->json('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
    Schema::create('recipients', static function (Blueprint $table): void {
        $table->id();
        $table->timestamps();
    });
    $this->recipient = Recipient::create();
    $this->other = Recipient::create();
    $this->actingAs($this->recipient);
});

it('delivers the shared broadcast cases only to the intended recipient after commit', function (): void {
    app()->instance(Broadcaster::class, $broker = new NotificationBroadcaster);
    $panel = Panel::make('admin')->databaseNotifications();
    $panel->register();
    $cases = json_decode(file_get_contents(dirname(__DIR__, 3) . '/conformance/broadcast-notifications.json'), true);

    $visit = fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.broadcastNotifications');
    ['channel' => $channel, 'scope' => $scope] = $visit();
    $call = fn (string $method, array $arguments = []) => $this->postJson('/admin/dashboard', [
        'component' => 'filament:broadcastNotifications', 'method' => $method, 'arguments' => $arguments + ['scope' => $scope],
    ]);
    $authorize = fn () => $call('filament:authorizeRealtime', ['socketId' => '12.34']);
    $authorize()->assertOk()->assertJsonPath('result.auth', '12.34:' . $channel);

    $message = Notification::make('assignment')->title('Project assigned')->info()->persistent();
    DB::beginTransaction();
    $message->broadcast($this->recipient, panel: 'admin')->sendToDatabase($this->recipient, isEventDispatched: true, panel: 'admin');
    DB::rollBack();

    expect($broker->signals)->toBeEmpty();

    foreach ($cases['deliveries'] as $delivery) {
        $broker->signals = [];
        $this->actingAs($this->other);
        DB::beginTransaction();

        if ($delivery['popup']) {
            $message->broadcast([$this->recipient], panel: 'admin');
        }

        if ($delivery['store']) {
            $message->sendToDatabase($this->recipient, isEventDispatched: true, panel: 'admin');
        }

        expect($broker->signals)->toBeEmpty();
        DB::commit();
        expect($broker->signals)->toHaveCount($delivery['signals']);

        $this->actingAs($this->recipient);

        foreach ($broker->signals as [$channels, $event, $payload]) {
            expect($channels)->toBe([$channel])->and($event)->toBe('filament.subject.changed');

            if (isset($payload['popup'])) {
                $id = $payload['popup'];
                expect($payload)->toBe(['popup' => $id]);
                $call('getBroadcastNotification', ['id' => $id])->assertExactJson(['result' => $cases['popup']]);
            } else {
                expect($payload)->toBeEmpty();
            }
        }

        $this->postJson('/admin/dashboard', [
            'component' => 'filament:databaseNotifications', 'method' => 'getUnreadCount', 'arguments' => ['scope' => $scope],
        ])->assertExactJson(['result' => ['unreadCount' => $delivery['unreadCount']]]);
    }

    $this->actingAs($this->other);
    $authorize()->assertNotFound();
    $call('getBroadcastNotification', ['id' => $id])->assertNotFound();
    $call('getBroadcastNotification', ['id' => $id, 'scope' => $visit()['scope']])->assertExactJson(['result' => null]);

    $this->actingAs($this->recipient);
    $panel->broadcasting(static fn (): bool => false);
    $authorize()->assertNotFound();
    $call('getBroadcastNotification', ['id' => $id])->assertNotFound();

    $panel->broadcasting();
    $this->travel(61)->seconds();
    $call('getBroadcastNotification', ['id' => $id])->assertExactJson(['result' => null]);
});

it('does not queue live notifications against an unrelated transaction', function (): void {
    Panel::make('admin')->register();
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::beginTransaction();
    DB::connection('other')->beginTransaction();
    $message = Notification::make()->title('Project assigned');

    try {
        expect(fn (): Notification => $message->broadcast($this->recipient, panel: 'admin'))->toThrow(LogicException::class, 'Multiple connections');
        expect(fn (): Notification => $message->sendToDatabase($this->recipient, isEventDispatched: true, panel: 'admin'))->toThrow(LogicException::class, 'Multiple connections');
    } finally {
        DB::connection('other')->rollBack();
        DB::rollBack();
    }
});

it('shows live notifications without requiring a polymorphic database relationship', function (): void {
    app()->instance(Broadcaster::class, $broker = new NotificationBroadcaster);
    Panel::make('admin')->register();
    $required = Relation::requiresMorphMap();
    Relation::requireMorphMap();

    try {
        $channel = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.broadcastNotifications.channel');
        Notification::make()->title('Ready')->broadcast($this->recipient, panel: 'admin');
        expect($broker->signals[0][0])->toBe([$channel]);
    } finally {
        Relation::requireMorphMap($required);
    }
});

it('leaves the panel usable without an encodable notification recipient identifier', function (mixed $id): void {
    Panel::make('admin')->register();
    $this->actingAs((new User)->setIncrementing(false)->forceFill(['id' => $id]));
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.panel.broadcastNotifications');
})->with(["\xff", [(object) ['id' => 1]]]);

it('uses the same live channel for native and custom notifications without enabling storage', function (): void {
    app()->instance(Broadcaster::class, $broker = new NotificationBroadcaster);
    Panel::make('admin')->register();
    $subscription = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.panel.databaseNotifications')->json('props.panel.broadcastNotifications');

    $this->recipient->notify(Notification::make()->title('Ready')->toBroadcast(panel: 'admin'));
    $this->recipient->notify(new class extends \Illuminate\Notifications\Notification
    {
        public function via(): array
        {
            return [FilamentBroadcastChannel::class];
        }

        public function toBroadcast(Recipient $notifiable): BroadcastMessage
        {
            return Notification::make()->title('Welcome')->getBroadcastMessage(panel: 'admin');
        }
    });

    expect(array_column($broker->signals, 0))->toBe([[$subscription['channel']], [$subscription['channel']]]);

    Notification::make()->title('Silent')->sendToDatabase($this->recipient, panel: 'admin');
    expect($broker->signals)->toHaveCount(2);
});

it('rejects a custom `toBroadcast()` message without a Filament destination', function (): void {
    $this->recipient->notify(new class extends \Illuminate\Notifications\Notification
    {
        public function via(): array
        {
            return [FilamentBroadcastChannel::class];
        }

        public function toBroadcast(): BroadcastMessage
        {
            return new BroadcastMessage(['title' => 'Welcome']);
        }
    });
})->throws(LogicException::class, 'Return a Filament broadcast message');

it('keeps the popup independent of the stored copy across panel visits', function (): void {
    Panel::make('admin')->databaseNotifications()->register();
    Notification::make('progress')->title('Import finished')->success()->persistent()
        ->sendToDatabase($this->recipient, panel: 'admin')
        ->send($this->recipient, panel: 'admin');
    $visit = fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $this->actingAs($this->other);
    $visit()->assertJsonMissingPath('flash.filamentNotifications');
    $this->actingAs($this->recipient);
    $this->call('HEAD', '/admin/dashboard', server: ['HTTP_X_INERTIA' => 'true'])->assertOk();
    $visit()->assertJsonPath('flash.filamentNotifications.0.id', 'progress')
        ->assertJsonPath('flash.filamentNotifications.0.persistent', true)
        ->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1);
    $visit()->assertJsonMissingPath('flash.filamentNotifications')->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1);
    expect($this->recipient->notifications()->sole()->data['content'])->toBe(['title' => 'Import finished', 'status' => 'success']);
});

it('runs the shared notification lifecycle in one tenant without changing another', function (): void {
    Schema::create('organizations', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug');
    });
    $fixtures = dirname(__DIR__, 3) . '/conformance/';
    Organization::insert(json_decode(file_get_contents($fixtures . 'tenancy.json'), true)['organizations']);
    Panel::make('app')->tenant(Organization::class, slugAttribute: 'slug')->databaseNotifications()->register();
    $north = Organization::findOrFail(1);
    $south = Organization::findOrFail(2);
    app()->instance(Broadcaster::class, $broker = new NotificationBroadcaster);
    Notification::make()->title('Import finished')
        ->broadcast($this->recipient, panel: 'app', tenant: $north)
        ->sendToDatabase($this->recipient, isEventDispatched: true, panel: 'app', tenant: $north);
    // A stored notification must still match when the model now supplies the same alias itself.
    $map = Relation::morphMap();
    Relation::morphMap(['organization' => Organization::class]);

    try {
        Notification::make()->title('Export ready')->sendToDatabase($this->recipient, panel: 'app', tenant: $north);
    } finally {
        Relation::morphMap($map, merge: false);
    }

    Notification::make()->title('South only')->sendToDatabase($this->recipient, panel: 'app', tenant: $south);
    $visit = fn (string $slug) => $this->get("/app/{$slug}/dashboard", ['X-Inertia' => 'true']);
    $page = $visit('north')->assertOk()->assertJsonPath('props.panel.databaseNotifications.unreadCount', 2);
    $scope = $page->json('props.panel.databaseNotifications.scope');
    $channel = $page->json('props.panel.broadcastNotifications.channel');
    expect(array_column($broker->signals, 0))->toBe([[$channel], [$channel]]);
    $otherPage = $visit('south')->assertOk();
    $this->postJson($otherPage->json('props.page.methodsUrl'), [
        'component' => 'filament:broadcastNotifications', 'method' => 'getBroadcastNotification',
        'arguments' => ['scope' => $otherPage->json('props.panel.broadcastNotifications.scope'), 'id' => $broker->signals[0][2]['popup']],
    ])->assertOk()->assertExactJson(['result' => null]);
    $items = [];

    foreach (json_decode(file_get_contents($fixtures . 'database-notifications.json'), true) as $case) {
        $arguments = ['scope' => $scope];

        if (isset($case['title'])) {
            $arguments['id'] = $items[$case['title']]['id'];
        }
        $response = $this->postJson($page->json('props.page.methodsUrl'), [
            'component' => 'filament:databaseNotifications', 'method' => $case['method'], 'arguments' => $arguments,
        ])->assertOk()->assertJsonPath('result.unreadCount', $case['unreadCount'])->assertJsonCount($case['items'], 'result.items')->assertDontSee('South only');
        $items = collect($response->json('result.items'))->keyBy('content.title')->all();

        if (isset($case['read'])) {
            expect($items[$case['title']]['read'])->toBe($case['read']);
        }
    }

    $visit('south')->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1);
    $visit('west')->assertNotFound();
});

it('scopes queued, native and bulk database notifications to the current recipient and panel', function (): void {
    $panel = Panel::make('admin')->databaseNotifications();
    $panel->register();
    Panel::make('staff')->databaseNotifications()->register();
    Notification::make()->title('Import finished')->sendToDatabase(Recipient::cursor(), panel: 'admin');
    $this->recipient->notify(Notification::make()->title('Private')->toDatabase(panel: 'staff'));
    $foreign = $this->other->notifications()->sole();
    $scope = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1)
        ->assertDontSee('Import finished')->json('props.panel.databaseNotifications.scope');
    $call = fn (string $operation, ?string $id = null) => $this->postJson('/admin/dashboard', [
        'component' => 'filament:databaseNotifications', 'method' => $operation, 'arguments' => ['scope' => $scope, 'id' => $id],
    ]);
    $call('removeNotification', $foreign->id)->assertOk()->assertJsonCount(1, 'result.items')->assertJsonPath('result.items.0.content.title', 'Import finished');
    $this->actingAs($this->other);
    $call('clearNotifications')->assertNotFound();
    $this->actingAs($this->recipient);
    $call('markAllNotificationsAsRead')->assertOk()->assertJsonPath('result.unreadCount', 0);
    $call('clearNotifications')->assertOk()->assertJsonCount(0, 'result.items');
    expect($this->other->unreadNotifications()->sole()->id)->toBe($foreign->id)
        ->and($this->recipient->unreadNotifications()->sole()->data['content']['title'])->toBe('Private');
    $panel->databaseNotifications(false);
    $call('getNotifications')->assertNotFound();
});

it('rebuilds a nested source for the recipient and excludes revoked references from counts and writes', function (string $location): void {
    $source = Source::make('Messages')->key('timeline')
        ->hidden(static fn (#[RouteParameter] string $filamentPage): bool => $filamentPage !== 'projects');
    $owner = match ($location) {
        'header' => Form::make('details')->header([$source]),
        'form' => Form::make('details')->schema([$source, TextInput::make('visibility')]),
        default => Section::make()->key('details')->schema([$source]),
    };
    $key = $location === 'header' ? 'details.header.timeline' : 'details.timeline';
    $panel = Panel::make('admin')->pages([
        Page::make('projects')->content([$owner->subject(['project' => 51])]),
        Page::make('dashboard'),
    ]);
    $panel->register();
    $this->actingAs($this->other)->get('/admin/projects?draft=secret', ['X-Inertia' => 'true'])->assertOk();
    DatabaseNotifications::storeReference(app(Context::class), $this->recipient, $key, 'discussion', ['id' => '30']);
    expect($this->recipient->notifications()->count())->toBe(0);
    $panel->databaseNotifications(fn (): bool => auth()->id() === $this->recipient->getKey());
    DatabaseNotifications::storeReference(app(Context::class), $this->recipient, $key, 'discussion', ['id' => '31']);
    DatabaseNotifications::storeReference(app(Context::class), $this->recipient, $key, 'discussion', ['id' => '32']);
    $scope = $this->actingAs($this->recipient)->withSession(['reviewer' => 'recipient'])->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1)->json('props.panel.databaseNotifications.scope');
    expect($source->origins[0])->toBe($source->origins[1]);
    $call = fn (string $operation) => $this->postJson('/admin/dashboard?draft=private', [
        'component' => 'filament:databaseNotifications', 'method' => $operation, 'arguments' => ['scope' => $scope],
    ]);
    $call('getNotifications')->assertOk()->assertJsonPath('result.items.0.content.title', 'Message 31');
    expect($source->origins[2])->toBe($source->origins[3])->not->toBe($source->origins[0]);
    expect(request()->route('filamentPage'))->toBe('dashboard');
    $this->actingAs($this->other);
    request()->setUserResolver(fn () => $this->recipient);
    expect(new DatabaseNotifications(app(Context::class), $this->recipient)->unreadCount())->toBe(1)
        ->and(request()->user())->toBe($this->recipient);
    $this->actingAs($this->recipient);
    $owner->hidden();
    $call('getNotifications')->assertOk()->assertJsonCount(0, 'result.items')->assertJsonPath('result.unreadCount', 0);
    $owner->hidden(false);

    if ($location === 'form') {
        $source->hidden(static fn (Get $get): bool => $get('visibility') === 'private');
        $owner->fillUsing(static fn (): array => ['visibility' => 'private']);
        $call('getNotifications')->assertOk()->assertJsonCount(0, 'result.items')->assertJsonPath('result.unreadCount', 0);
        $owner->fillUsing(static fn (): array => ['visibility' => 'shared']);
        $call('getNotifications')->assertOk()->assertJsonPath('result.unreadCount', 1);
    }

    foreach ([400, 422, 503] as $status) {
        $source->hidden(static fn (): never => abort($status));
        $response = $call('getNotifications');

        if ($status === 503) {
            $response->assertStatus(503);
        } else {
            $response->assertOk()->assertJsonCount(0, 'result.items');
        }
    }
    $source->hidden(false);
    $source->allowed = false;
    $call('markAllNotificationsAsRead')->assertOk()->assertJsonCount(0, 'result.items')->assertJsonPath('result.unreadCount', 0);
    $call('clearNotifications')->assertOk();
    expect($this->recipient->unreadNotifications()->count())->toBe(2);
})->with(['section', 'form', 'header']);
