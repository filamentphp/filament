<?php

namespace Filament\Tests\DatabaseNotifications;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Models\Contracts\HasTenants;
use Filament\Notifications\DatabaseNotifications;
use Filament\Notifications\Notification;
use Filament\Notifications\ResolvesDatabaseNotifications;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;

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
    Notification::make()->title('Import finished')->sendToDatabase($this->recipient, panel: 'app', tenant: $north);
    Notification::make()->title('Export ready')->sendToDatabase($this->recipient, panel: 'app', tenant: $north);
    Notification::make()->title('South only')->sendToDatabase($this->recipient, panel: 'app', tenant: $south);
    $visit = fn (string $slug) => $this->get("/app/{$slug}/dashboard", ['X-Inertia' => 'true']);
    $page = $visit('north')->assertOk()->assertJsonPath('props.panel.databaseNotifications.unreadCount', 2);
    $scope = $page->json('props.panel.databaseNotifications.scope');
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
