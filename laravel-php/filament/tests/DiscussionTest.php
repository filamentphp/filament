<?php

namespace Filament\Tests\Discussion;

use Filament\Collaboration\Discussion;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Member extends User implements HasTenants
{
    use Notifiable;

    public $timestamps = false;

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->north || $tenant->getKey() === 2;
    }

    public function getTenants(Panel $panel): array
    {
        return [];
    }
}

class Organization extends Model {}

class Project extends Model {}

class RenamedProject extends Project
{
    protected $table = 'projects';
}

function discussionContext(Member $member, int $tenant = 1, int $record = 42, string $page = 'projects'): Context
{
    $request = Request::create('/projects');
    $route = (new Route('GET', 'projects', []))->defaults('filamentPage', $page)->defaults('filamentPanel', 'staff')->bind($request);
    $request->setRouteResolver(static fn () => $route);
    $request->setUserResolver(static fn () => $member);
    $request->attributes->set('filament.tenant', (new Organization)->newFromBuilder(['id' => $tenant]));

    return (new Context($request))->withSubjectScope(new SubjectScope(Project::class, (new Project)->newFromBuilder(['id' => $record])));
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/stubs/create_filament_discussions.php.stub')->up();
    DB::statement('create table members (id integer primary key, name text, north boolean default true, staff boolean default true, allowed boolean default true)');
    config(['auth.providers.users.model' => Member::class]);
    $this->alice = Member::forceCreate(['name' => 'Alice']);
    $this->bob = Member::forceCreate(['name' => 'Bob']);
    $this->context = discussionContext($this->alice);
    Panel::make('staff')->canAccessPanel(static fn (Member $user): bool => $user->staff)->tenant(Organization::class)->register();
    $this->discussion = Discussion::forRecord()
        ->authorizeUsing(static fn (Member $participant, Project $subject): Response => $participant->allowed && $subject->exists ? Response::allow() : Response::deny())
        ->mentionableUsersUsing(static fn (string $search) => Member::query()->where('name', 'like', $search . '%')->get());
    $this->methods = $this->discussion->getMethods();
    $this->scope = $this->discussion->getConversation($this->context)->scope();
});

it('notifies current followers and mentions once and hides revoked references from the list and count', function (): void {
    DB::statement('create table notifications (id text primary key, type text, notifiable_type text, notifiable_id integer, data text, read_at datetime, created_at datetime, updated_at datetime)');
    $discussion = Discussion::forPage()->name('team')
        ->authorizeUsing(static fn (Member $participant): bool => (bool) $participant->allowed)
        ->mentionableUsersUsing(static fn () => Member::query()->get());
    Panel::make('admin')->canAccessPanel(static fn (Member $user): bool => (bool) $user->staff)
        ->databaseNotifications(fn (): bool => auth()->id() === $this->bob->getKey())
        ->pages([
            Page::make('projects')->content([
                Section::make()->key('details')->schema([Timeline::make()->sources([$discussion])]),
                Form::make('form')->schema([Repeater::make('tasks')->schema([Timeline::make()->sources([$discussion])])]),
            ]),
            Page::make('dashboard'),
        ])->register();
    $open = fn (Member $member) => $this->actingAs($member->refresh())->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()
        ->json('props.page.schema.0.schema.0.props.sources.0.props.scope');
    $call = fn (string $method, string $scope, array $arguments = []) => $this->postJson('/admin/projects', [
        'component' => 'details.timeline', 'method' => 'team:' . $method, 'arguments' => ['scope' => $scope] + $arguments,
    ])->assertOk()->json('result');
    $bob = $open($this->bob);
    $call('follow', $bob, ['following' => true]);
    $alice = $open($this->alice);
    $call('follow', $alice, ['following' => true]);
    $this->postJson('/admin/projects', [
        'component' => 'form.tasks.transient.timeline', 'method' => 'team:post',
        'arguments' => ['scope' => $alice, 'body' => 'From a repeater'], 'state' => ['tasks' => ['transient']],
    ])->assertOk();
    expect($this->bob->notifications()->count())->toBe(0);

    DB::beginTransaction();
    $call('post', $alice, ['body' => 'Uncommitted']);
    expect($this->bob->notifications()->count())->toBe(0);
    DB::rollBack();

    $key = $call('searchMentions', $alice, ['search' => 'Bo'])[0]['key'];
    $id = $call('post', $alice, ['body' => 'Private question', 'mentions' => [['search' => 'Bo', 'key' => $key]]]);
    expect($this->alice->notifications()->count())->toBe(0)
        ->and($this->bob->notifications()->sole()->data['reference']['id'])->toBe($id);

    $scope = $this->actingAs($this->bob)->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.databaseNotifications.unreadCount', 1)->json('props.panel.databaseNotifications.scope');
    $notifications = fn () => $this->postJson('/admin/dashboard', [
        'component' => 'filament:databaseNotifications', 'method' => 'getNotifications', 'arguments' => ['scope' => $scope],
    ])->assertOk();
    $notifications()->assertJsonPath('result.items.0.content.title', 'New discussion message')
        ->assertSee('timeline=details.timeline', false)->assertSee('source=team', false)->assertSee('entry=' . $id, false);
    $this->actingAs($this->alice);
    $call('post', $alice, ['body' => 'Followers only']);
    $this->actingAs($this->bob);
    $notifications()->assertJsonPath('result.unreadCount', 2);
    $call('follow', $bob, ['following' => false]);
    $this->actingAs($this->alice);
    $call('post', $alice, ['body' => 'After unfollowing']);
    expect($this->bob->notifications()->count())->toBe(2);
    $call('post', $alice, ['body' => 'Mention only', 'mentions' => [['search' => 'Bo', 'key' => $key]]]);
    $this->actingAs($this->bob);
    $notifications()->assertJsonPath('result.unreadCount', 3);
    $call('follow', $bob, ['following' => true]);

    Member::query()->whereKey($this->bob)->update(['allowed' => false]);
    $notifications()->assertJsonCount(0, 'result.items')->assertJsonPath('result.unreadCount', 0);
    $this->actingAs($this->alice);
    $call('post', $alice, ['body' => 'Another question']);
    expect($this->bob->notifications()->count())->toBe(3);

    $carol = Member::forceCreate(['name' => 'Carol']);
    $call('follow', $open($carol), ['following' => true]);
    $this->actingAs($this->alice);
    $discussion->authorizeUsing(static fn (Member $participant): bool => $participant->name === 'Bob' ? throw new RuntimeException('Policy failed') : true);
    Exceptions::fake();
    $id = $call('post', $alice, ['body' => 'Still delivered']);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Policy failed');
    expect($carol->notifications()->sole()->data['reference']['id'])->toBe($id);
});

it('keeps page and record conversations separate and rejects stale submissions', function (): void {
    $scope = ['scope' => $this->scope];
    $id = $this->methods['post']->call($this->context, $scope + ['body' => 'Question']);
    $otherPage = discussionContext($this->alice, page: 'edit');
    expect($this->discussion->getConversation($otherPage)->entries(null, $id, 1)[0]['data']['body'])->toBe('Question');
    $page = Discussion::forPage()->authorizeUsing(static fn (): bool => true);
    expect($page->getConversation($this->context)->entries(null, null, 1))->toBe([])
        ->and($page->getConversation($this->context)->scope())->toBe($page->getConversation(discussionContext($this->alice, record: 5))->scope())
        ->and($page->getConversation($this->context)->scope())->not->toBe($page->getConversation($otherPage)->scope());

    $otherTable = discussionContext($this->alice);
    $otherTable->getSubject()->setTable('archived_projects');

    foreach ([discussionContext($this->alice, tenant: 2), discussionContext($this->alice, record: 5), $otherTable] as $other) {
        $conversation = $this->discussion->getConversation($other);
        expect($this->discussion->getPage($other, null, $id)->entries)->toBe([])
            ->and(fn () => $this->methods['post']->call($other, $scope + ['body' => 'Stale']))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $this->methods['post']->call($other, ['scope' => $conversation->scope(), 'replyTo' => $id, 'body' => 'Reply']))->toThrow(NotFoundHttpException::class)
            ->and($conversation->entries(null, null, 1))->toBe([]);
    }

    try {
        Relation::morphMap(['project' => Project::class], merge: false);
        $original = $this->discussion->getConversation(discussionContext($this->alice))->scope();
        Relation::morphMap(['project' => RenamedProject::class], merge: false);
        $renamed = discussionContext($this->alice)->withSubjectScope(new SubjectScope(RenamedProject::class, (new RenamedProject)->newFromBuilder(['id' => 42])));
        expect($this->discussion->getConversation($renamed)->scope())->toBe($original);
    } finally {
        Relation::morphMap([], merge: false);
    }
});

it('rechecks a specified participant before suggesting, posting and showing mentions', function (string $permission): void {
    $scope = ['scope' => $this->scope];
    $search = ['search' => 'Bo'];
    $options = $this->methods['searchMentions']->call($this->context, $scope + $search);
    expect(array_column($options, 'name'))->toBe(['Bob']);
    $post = $scope + ['body' => 'Can you check?', 'mentions' => [$search + ['key' => $options[0]['key']]]];
    $id = $this->methods['post']->call($this->context, $post);
    $bob = discussionContext($this->bob);
    $bobScope = ['scope' => $this->discussion->getConversation($bob)->scope()];
    $this->methods['follow']->call($bob, $bobScope + ['following' => true]);
    expect($this->discussion->getConversation($bob)->entries(null, $id, 1)[0]['data']['mentions'])->toBe(['Bob']);

    Member::query()->whereKey($this->bob)->update([$permission => false]);
    expect($this->discussion->getConversation($bob))->toBeNull()
        ->and($this->methods['searchMentions']->call($this->context, $scope + $search))->toBe([])
        ->and(fn () => $this->methods['post']->call($this->context, $post))->toThrow(HttpException::class)
        ->and(fn () => $this->methods['post']->call($bob, $bobScope + ['body' => 'Stale']))->toThrow(NotFoundHttpException::class)
        ->and($this->discussion->getConversation($this->context)->entries(null, $id, 1)[0]['data']['mentions'])->toBe([]);
})->with(['staff', 'north', 'allowed']);

it('enforces reply and resolution settings even when a caller bypasses the controls', function (): void {
    $scope = ['scope' => $this->scope];
    $id = $this->methods['post']->call($this->context, $scope + ['body' => 'Question']);
    $this->discussion->replyable(false)->resolvable(static fn (Member $participant): bool => $participant->name === 'Bob');

    expect(fn () => $this->methods['post']->call($this->context, $scope + ['body' => 'Reply', 'replyTo' => $id]))->toThrow(HttpException::class)
        ->and(fn () => $this->methods['resolve']->call($this->context, $scope + ['resolved' => true]))->toThrow(HttpException::class);

    $bob = discussionContext($this->bob);
    $bobScope = ['scope' => $this->discussion->getConversation($bob)->scope()];
    $this->methods['resolve']->call($bob, $bobScope + ['resolved' => true]);
    $this->methods['resolve']->call($bob, $bobScope + ['resolved' => false]);
    $this->discussion->replyable();
    $reply = $this->methods['post']->call($this->context, $scope + ['body' => 'Reply', 'replyTo' => $id]);
    expect($this->discussion->getConversation($bob)->entries($reply, null, 1)[0]['id'])->toBe($id);
});

it('tracks individual reads separately from following and restricts writes', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/discussions.json'), true, flags: JSON_THROW_ON_ERROR);
    $scope = ['scope' => $this->scope];
    $first = $this->methods['post']->call($this->context, $scope + ['body' => $case['first']]);
    $second = $this->methods['post']->call($this->context, $scope + ['body' => $case['reply'], 'replyTo' => $first]);
    $bob = discussionContext($this->bob);
    $conversation = $this->discussion->readOnly(static fn (Member $participant): bool => $participant->name === 'Bob')->getConversation($bob);
    $bobScope = ['scope' => $conversation->scope()];
    $this->methods['markRead']->call($bob, $bobScope + ['ids' => [$second]]);
    $this->methods['follow']->call($bob, $bobScope + ['following' => true]);
    $entries = $conversation->entries(null, null, 2);
    $author = $this->discussion->getConversation($this->context);
    expect($entries[0]['data']['replyTo'])->toBe($first)
        ->and(array_column(array_column($entries, 'data'), 'read'))->toBe($case['reader']['read'])
        ->and(array_column(array_column($author->entries(null, null, 2), 'data'), 'read'))->toBe($case['author']['read'])
        ->and($conversation->props()['following'])->toBe($case['reader']['following'])
        ->and($author->props()['following'])->toBe($case['author']['following'])
        ->and(fn () => $this->methods['post']->call($bob, $bobScope + ['body' => 'Denied']))->toThrow(HttpException::class)
        ->and(fn () => $this->methods['resolve']->call($bob, $bobScope + ['resolved' => true]))->toThrow(HttpException::class);
    $this->methods['resolve']->call($this->context, $scope + ['resolved' => true]);
    expect($conversation->props()['resolved'])->toBeTrue()
        ->and(fn () => $this->methods['post']->call($this->context, $scope + ['body' => 'Too late']))->toThrow(HttpException::class);
});
