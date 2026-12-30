<?php

namespace Filament\Tests\Files;

use Filament\Actions\ActionReceipts;
use Filament\Actions\Files\FileAction;
use Filament\Actions\Files\FileResult;
use Filament\Actions\Files\ProcessFile;
use Filament\Context;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery;
use RuntimeException;

class Organization extends Model {}

class Recipient extends User implements HasTenants
{
    use Notifiable;

    public function getTenants(Panel $panel): array
    {
        return Organization::whereIn('slug', ['north', 'south'])->get()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->member && in_array($tenant->slug, ['north', 'south'], true);
    }
}

class Report extends FileAction
{
    protected function recordAccess(Model | Record | null $record): Response
    {
        return Response::allow();
    }

    public function processFile(Context $context, array $payload): FileResult
    {
        return ($this->using)($context, $payload);
    }
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table notifications (id text primary key, type text, notifiable_type text, notifiable_id integer, data text, read_at text, created_at text, updated_at text)');
    DB::statement('create table jobs (id integer primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert(json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true)['organizations']);
    DB::statement('create table recipients (id integer primary key, member integer)');
    DB::statement('insert into recipients values (1, 1), (2, 1)');
    config([
        'auth.providers.users.model' => Recipient::class,
        'auth.guards.staff' => ['driver' => 'session', 'provider' => 'users'],
        'queue.default' => 'database',
    ]);
    $this->disk = Storage::fake('local');
    $this->owner = Recipient::findOrFail(1);
    $this->other = Recipient::findOrFail(2);
    $this->receipts = app(ActionReceipts::class);
    $this->scope = ['requester' => ['staff', Recipient::class, '1'], 'panel' => 'admin', 'tenant' => [Organization::class, 1]];
    [$this->receipt] = $this->receipts->claim([
        'scope' => $this->scope, 'resource' => 'organizations', 'action' => 'report', 'target' => null,
    ], [], accepted: true);
    $this->payload = ['page' => 'reports', 'component' => 'report', 'tenant' => 'north', 'input' => ['secret value']];
    $this->authorized = true;
    $this->runs = [];
    $this->action = Report::make('report')->authorize(fn (): bool => $this->authorized)->using(function (Context $context, array $payload): FileResult {
        $this->runs[] = [Auth::getDefaultDriver(), Auth::id(), $context->request->user()->getKey(), $context->getTenantIdentity(), request()->route('filamentPage')];
        $this->temporary = tempnam(sys_get_temp_dir(), 'filament-');
        file_put_contents($this->temporary, $payload['input'][0]);

        if ($payload['race'] ?? false) {
            $this->receipts->complete($this->receipt->id, ['rows' => 42]);
        }

        return new FileResult($payload['disk'] ?? 'local', $payload['name'] ?? 'nested/report.txt', $this->temporary, 1, 'Ready', '<unsafe>');
    });
    $this->resource = Resource::make(Organization::class)->scopeToTenant(false)->authorizeResourceUsing(static fn (): bool => true)->actions([$this->action]);
    $this->page = Page::make('reports')->content([$this->resource->getAction('report')]);
    $this->panel = Panel::make('admin')->tenant(Organization::class, slugAttribute: 'slug')->canAccessPanel(true)
        ->databaseNotifications()->pages([$this->page])->resources([$this->resource]);
    $this->panel->register();
    Route::getRoutes()->refreshNameLookups();
});

it('queues only encrypted inputs and publishes one scoped link with the winning receipt', function (): void {
    DB::transaction(function (): void {
        ProcessFile::dispatch($this->receipt->id, $this->payload)->afterCommit();
        expect(Queue::size())->toBe(0);
    });
    expect(DB::table('jobs')->sole()->payload)->not->toContain('secret value');

    $this->actingAs($this->other, 'web');
    $previous = request();
    $previous->setUserResolver(fn () => $this->other);
    Queue::pop()->fire();
    new ProcessFile($this->receipt->id, $this->payload)->handle($this->receipts);
    [$receipt] = $this->receipts->find($this->scope, $this->receipt->id);
    expect($this->runs)->toBe([['staff', 1, 1, ['admin', Organization::class, 1], 'reports']])
        ->and($receipt->outcome)->toBe('success')->and($receipt->data)->toBe(['rows' => 1])
        ->and(Queue::size())->toBe(0)->and(request())->toBe($previous)->and(request()->user())->toBe($this->other)
        ->and(Auth::getDefaultDriver())->toBe('web')->and(Auth::user())->toBe($this->other)->and(Auth::guard('staff')->hasUser())->toBeFalse()
        ->and(is_file($this->temporary))->toBeFalse()->and($this->disk->allFiles())->toHaveCount(1);
    $path = $this->disk->allFiles()[0];
    expect($path)->toEndWith('/nested/report.txt')->and($this->disk->getVisibility($path))->toBe('private');

    $html = $this->owner->notifications()->sole()->data['content']['body']['html'];
    expect($html)->toContain('&lt;unsafe&gt;')->not->toContain($path);
    preg_match('/href="([^"]+)"/', $html, $matches);
    $url = html_entity_decode($matches[1]);
    $this->actingAs($this->other, 'staff')->get($url)->assertNotFound();
    $this->actingAs($this->owner, 'web')->get($url)->assertNotFound();
    $this->actingAs($this->owner, 'staff')->get(str_replace('/north/', '/south/', $url))->assertNotFound();
    $this->get(str_replace('file=', 'file=x', $url))->assertNotFound();
    $this->get($url)->assertOk()->assertDownload('report.txt')->assertStreamedContent('secret value');
    $this->authorized = false;
    $this->get($url)->assertNotFound();
    $this->authorized = true;
    config(['filesystems.disks.local.visibility' => 'public']);
    $this->get($url)->assertNotFound();
    config(['filesystems.disks.local.visibility' => 'private']);
    $this->disk->delete($path);
    $this->get($url)->assertNotFound();
    $this->actingAsGuest()->getJson($url)->assertUnauthorized();
});

it('requires the requester on a shared panel with cached routes and no panel authentication middleware', function (): void {
    Panel::make('shared')->databaseNotifications()->pages([$this->page])->resources([$this->resource])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    [$receipt] = $this->receipts->claim([
        'scope' => ['requester' => ['staff', Recipient::class, '1'], 'panel' => 'shared', 'tenant' => null],
        'resource' => 'organizations', 'action' => 'report', 'target' => null,
    ], [], accepted: true);
    $this->payload['tenant'] = null;
    new ProcessFile($receipt->id, $this->payload)->handle($this->receipts);
    expect($this->runs)->toBe([['staff', 1, 1, null, 'reports']]);
    preg_match('/href="([^"]+)"/', $this->owner->notifications()->sole()->data['content']['body']['html'], $matches);
    $url = html_entity_decode($matches[1]);
    $this->get($url)->assertUnauthorized();
    $this->actingAs($this->owner, 'staff')->get($url)->assertOk()->assertStreamedContent('secret value');
    $this->get(str_replace('/shared/', '/admin/north/', $url))->assertNotFound();
});

it('checks the current requester, tenant, panel, page and registered action before processing', function (string $denied): void {
    match ($denied) {
        'user' => $this->owner->delete(),
        'membership' => DB::table('recipients')->update(['member' => 0]),
        'tenant' => $this->payload['tenant'] = 'south',
        'panel' => $this->panel->canAccessPanel(false),
        'page' => $this->page->authorizeAccess(Response::deny()),
        'action' => $this->authorized = false,
        'removed' => $this->resource->actions([]),
    };
    new ProcessFile($this->receipt->id, $this->payload)->handle($this->receipts);
    [$receipt] = $this->receipts->find($this->scope, $this->receipt->id);
    expect($receipt->outcome)->toBe('failure')->and($this->runs)->toBe([])
        ->and($this->disk->allFiles())->toBe([])->and($this->owner->notifications()->count())->toBe(0);
})->with(['user', 'membership', 'tenant', 'panel', 'page', 'action', 'removed']);

it('cleans up the attempted file without exposing a link on failure or lost completion', function (string $failure): void {
    $this->actingAs($this->other, 'staff');
    $previous = request();
    match ($failure) {
        'name' => $this->payload['name'] = '../neighbor/report.txt',
        'disk' => $this->payload['disk'] = 'public',
        'notification' => DB::statement('drop table notifications'),
        'race' => $this->payload['race'] = true,
    };
    new ProcessFile($this->receipt->id, $this->payload)->handle($this->receipts);
    [$receipt] = $this->receipts->find($this->scope, $this->receipt->id);
    expect($receipt->outcome)->toBe($failure === 'race' ? 'success' : 'failure')
        ->and($receipt->data)->toBe($failure === 'race' ? ['rows' => 42] : [])
        ->and(is_file($this->temporary))->toBeFalse()->and($this->disk->allFiles())->toBe([])
        ->and(request())->toBe($previous)->and(Auth::user())->toBe($this->other);

    if ($failure !== 'notification') {
        expect($this->owner->notifications()->count())->toBe(0);
    }
})->with(['name', 'disk', 'notification', 'race']);

it('removes an incomplete private write before reporting the failure', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->expects('put')->andReturnUsing(function (string $path, $stream, array $options): bool {
        $this->disk->put($path, fread($stream, 1), $options);

        return false;
    });
    $disk->expects('delete')->andReturnUsing($this->disk->delete(...));
    Storage::set('local', $disk);
    new ProcessFile($this->receipt->id, $this->payload)->handle($this->receipts);
    [$receipt] = $this->receipts->find($this->scope, $this->receipt->id);
    expect($receipt->outcome)->toBe('failure')->and(is_file($this->temporary))->toBeFalse()
        ->and($this->disk->allFiles())->toBe([])->and($this->owner->notifications()->count())->toBe(0);
});

it('rejects callbacks in nested inputs and marks interrupted jobs unknown', function (): void {
    expect(fn () => new ProcessFile($this->receipt->id, ['input' => [static fn () => true]]))->toThrow(InvalidArgumentException::class);
    ProcessFile::dispatch($this->receipt->id, $this->payload)->afterCommit();
    Queue::pop()->fail(new RuntimeException('Worker interrupted.'));
    [$receipt] = $this->receipts->find($this->scope, $this->receipt->id);
    expect($receipt->outcome)->toBe('unknown');
});
