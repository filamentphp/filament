<?php

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Presence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PresenceUser extends User
{
    protected $guarded = [];

    public $timestamps = false;
}

beforeEach(function (): void {
    config([
        'database.default' => 'testing',
        'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'auth.providers.users.model' => PresenceUser::class,
        'cache.default' => 'array',
        'broadcasting.default' => 'null',
    ]);
    Schema::create('presence_users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('allowed')->default(true);
    });
    $this->users = [1 => PresenceUser::create(['name' => 'Ada']), 2 => PresenceUser::create(['name' => 'Ben'])];
});

it('shares only other participants and their current focus', function (): void {
    Panel::make('admin')->login()->canAccessPanel(true)->pages([Page::make('projects')->content([
        Form::make('project')->schema([
            Presence::forPage()->authorizeUsing(static fn (PresenceUser $participant): bool => (bool) $participant->allowed),
            TextInput::make('title'),
        ]),
        Form::make('create')->subject(PresenceUser::class)->schema([TextInput::make('title')]),
    ])])->register();

    foreach ($this->users as $id => $user) {
        $scope = $this->actingAs($user)->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props.subscription.scope');
        $sessions[$id] = ['scope' => $scope, 'tab' => (string) Str::uuid()];
    }

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/presence.json'), true, flags: JSON_THROW_ON_ERROR) as $step) {
        $this->actingAs($this->users[$step['user']])->postJson('/admin/projects', [
            'form' => 'project', 'component' => 'project.presence', 'method' => 'filament:presence',
            'arguments' => $sessions[$step['user']] + ['focus' => $step['focus'], 'leave' => $step['leave'] ?? false],
        ])->assertOk()->assertExactJson(['result' => $step['expected']]);
    }
});

it('rechecks the record, fields and each participant even if a tab stops responding', function (): void {
    $record = $this->users[1];
    $check = static fn (PresenceUser $participant): bool => (bool) $participant->allowed;
    Panel::make('admin')->login()->canAccessPanel(true)->pages([Page::make('projects')->content([
        Presence::forRecord()->subject(static fn () => $record)->authorizeUsing($check),
        Form::make('project')->subject(static fn () => $record)->schema([
            TextInput::make('private')->hidden(static fn (): bool => auth()->id() === 2),
            TextInput::make('title'),
        ]),
        Form::make('other')->subject(fn () => $this->users[2])->schema([TextInput::make('title')]),
    ])])->register();

    foreach ($this->users as $id => $user) {
        $scope = $this->actingAs($user)->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.subscription.scope');
        $sessions[$id] = ['scope' => $scope, 'tab' => (string) Str::uuid()];
    }
    $visit = fn (int $id, ?string $path = null, string $form = 'project') => $this->actingAs($this->users[$id])->postJson('/admin/projects', [
        'component' => 'presence', 'method' => 'filament:presence',
        'arguments' => $sessions[$id] + ['focus' => $path ? compact('form', 'path') : null],
    ]);
    $visit(1, 'private')->assertOk();
    $visit(2)->assertExactJson(['result' => [['name' => 'Ada', 'fields' => []]]]);
    $visit(1, 'title', 'other')->assertOk();
    $visit(2)->assertJsonPath('result.0.fields', []);
    $visit(1, 'title')->assertOk();
    $visit(2)->assertJsonPath('result.0.fields.0.path', 'title');
    $this->travel(31)->seconds();
    $visit(2)->assertExactJson(['result' => []]);
    $visit(1, 'title')->assertOk();
    $this->users[1]->update(['allowed' => false]);
    $visit(2)->assertExactJson(['result' => []]);
    $visit(1)->assertForbidden();
});
