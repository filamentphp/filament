<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class ValidatedUser extends Model
{
    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}

it('resolves rule shortcut paths relative to the container, up a level and from the form', function (): void {
    $saved = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->submitUsing(function (array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('type'),
                TextInput::make('email'),
                Section::make('Billing')->statePath('billing')->schema([
                    TextInput::make('company')->requiredIf('../type', 'business'),
                    TextInput::make('contact_email')->different('/email'),
                    TextInput::make('confirmation')->same('email', isStatePathAbsolute: true),
                    TextInput::make('vat')->requiredWith('company'),
                ]),
            ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['type' => 'business', 'email' => 'a@example.com', 'billing.contact_email' => 'a@example.com', 'billing.confirmation' => 'b@example.com'],
    ])->assertOk()->assertJsonPath('errors', [
        'billing.company' => 'The company field is required when type is business.',
        'billing.contact_email' => 'The contact email field and email must be different.',
        'billing.confirmation' => 'The confirmation field must match email.',
    ]);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['type' => 'personal', 'email' => 'a@example.com', 'billing.company' => 'Acme', 'billing.confirmation' => 'a@example.com'],
    ])->assertOk()->assertJsonPath('errors', ['billing.vat' => 'The vat field is required when company is present.']);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['type' => 'personal', 'email' => 'a@example.com', 'billing.contact_email' => 'b@example.com', 'billing.confirmation' => 'a@example.com'],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($saved['billing'])->toBe(['company' => null, 'contact_email' => 'b@example.com', 'confirmation' => 'a@example.com', 'vat' => null]);
});

it('adds Laravel rules from shortcuts, which `validationMessages()` customizes', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('username')->alphaDash()->startsWith(['user_'])->validationMessages(['starts_with' => 'Start with user_.']),
            TextInput::make('status')->in(['draft', 'published']),
            TextInput::make('code')->regex('/^[A-Z]{3}$/'),
            TextInput::make('slug')->notIn(['admin'])->alpha(false),
            TextInput::make('nickname')->nullable(false),
            TextInput::make('quantity')->numeric()->multipleOf(5),
            Select::make('tags')->multiple()->options(['news' => 'News', 'blog' => 'Blog', 'internal' => 'Internal'])->in(['news', 'blog']),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['username' => 'admin', 'status' => 'archived', 'code' => 'abc', 'slug' => 'admin', 'quantity' => 7, 'tags' => ['news', 'internal']],
    ])->assertOk()->assertJsonPath('errors', [
        'username' => 'Start with user_.',
        'status' => 'The selected status is invalid.',
        'code' => 'The code field format is invalid.',
        'slug' => 'The selected slug is invalid.',
        'nickname' => 'The nickname field is required.',
        'quantity' => 'The quantity field must be a multiple of 5.',
        'tags' => 'The selected tags is invalid.',
    ]);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['username' => 'user_1', 'status' => 'draft', 'code' => 'ABC', 'slug' => 'about-us', 'nickname' => 'Al', 'quantity' => 10, 'tags' => ['news', 'blog']],
    ])->assertOk()->assertJsonMissingPath('errors');
});

it('checks `unique()` against the subject model, ignoring the subject record', function (): void {
    config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
    });
    Schema::create('admins', static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
    });
    $taylor = ValidatedUser::create(['email' => 'taylor@example.com']);
    ValidatedUser::create(['email' => 'dan@example.com']);
    DB::table('admins')->insert(['id' => $taylor->getKey(), 'email' => 'taylor@example.com']);

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('edit')->subject(static fn (): ValidatedUser => $taylor->fresh())->schema([
            TextInput::make('email')->unique(),
        ]),
        Form::make('strict')->subject(static fn (): ValidatedUser => $taylor->fresh())->schema([
            TextInput::make('email')->unique(ignoreRecord: false),
        ]),
        Form::make('scoped')->subject(static fn (): ValidatedUser => $taylor->fresh())->schema([
            TextInput::make('email')->scopedUnique()->validationMessages(['unique' => 'Already registered.']),
        ]),
        Form::make('admins')->subject(static fn (): ValidatedUser => $taylor->fresh())->schema([
            TextInput::make('email')->unique('admins'),
        ]),
        Form::make('lookup')->schema([
            TextInput::make('email')->exists(ValidatedUser::class),
        ]),
    ])])->register();

    $submit = fn (string $form, string $email) => $this->postJson('/admin/settings', ['component' => $form, 'method' => 'submit', 'state' => ['email' => $email]])->assertOk();

    $submit('edit', 'taylor@example.com')->assertJsonMissingPath('errors');
    $submit('edit', 'dan@example.com')->assertJsonPath('errors.email', 'The email has already been taken.');
    $submit('strict', 'taylor@example.com')->assertJsonPath('errors.email', 'The email has already been taken.');
    $submit('scoped', 'taylor@example.com')->assertJsonMissingPath('errors');
    $submit('scoped', 'dan@example.com')->assertJsonPath('errors.email', 'Already registered.');
    $submit('admins', 'taylor@example.com')->assertJsonPath('errors.email', 'The email has already been taken.');
    $submit('lookup', 'dan@example.com')->assertJsonMissingPath('errors');
    $submit('lookup', 'nobody@example.com')->assertJsonPath('errors.email', 'The selected email is invalid.');
});

it('uses the tenant from the validation context only for `scopedExists()` and `scopedUnique()`', function (): void {
    DB::statement('create table users (id integer primary key, email text)');
    $tenant = ValidatedUser::create(['email' => 'tenant@example.com']);
    ValidatedUser::create(['email' => 'other@example.com']);
    Panel::make('admin')->tenant(ValidatedUser::class)->scopeModelToTenant(ValidatedUser::class)->register();

    // The application request has no tenant, but this form's request does.
    $request = Request::create('/admin');
    $route = new Route('GET', 'admin', [])->defaults('filamentPanel', 'admin')->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);
    $request->attributes->set('filament.tenant', $tenant);
    $context = new Context($request);
    $rules = [
        'exists' => TextInput::make('email')->exists(ValidatedUser::class)->getRules($context),
        'unique' => TextInput::make('email')->unique(ValidatedUser::class)->getRules($context),
        'scopedExists' => TextInput::make('email')->scopedExists(ValidatedUser::class)->getRules($context),
        'scopedUnique' => TextInput::make('email')->scopedUnique(ValidatedUser::class)->getRules($context),
    ];
    $errors = static fn (string $email): array => Validator::make(array_fill_keys(array_keys($rules), $email), $rules)->errors()->keys();

    expect($errors('tenant@example.com'))->toBe(['unique', 'scopedUnique'])
        ->and($errors('other@example.com'))->toBe(['unique', 'scopedExists']);
});

it('checks `distinct()` against the same field in the repeater\'s other items', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('team')->schema([
            TextInput::make('email')->distinct(),
            Repeater::make('members')->schema([
                Section::make('Contact')->statePath('contact')->schema([TextInput::make('email')->distinct()]),
                Select::make('roles')->multiple()->options(['admin' => 'Admin', 'editor' => 'Editor', 'viewer' => 'Viewer'])->distinct()
                    ->validationMessages(['distinct' => 'Each role belongs to one member.']),
            ]),
        ]),
    ])])->register();

    $submit = fn (array $state) => $this->postJson('/admin/settings', ['component' => 'team', 'method' => 'submit', 'state' => $state])->assertOk();

    $submit([
        'email' => 'a@example.com',
        'members' => ['k1', 'k2', 'k3'],
        'members.k1.contact.email' => 'a@example.com', 'members.k1.roles' => ['admin', 'editor'],
        'members.k2.contact.email' => 'b@example.com', 'members.k2.roles' => ['viewer'],
        'members.k3.contact.email' => 'a@example.com', 'members.k3.roles' => ['editor'],
    ])->assertJsonPath('errors', [
        'members.k1.contact.email' => 'The email field has a duplicate value.',
        'members.k1.roles' => 'Each role belongs to one member.',
        'members.k3.contact.email' => 'The email field has a duplicate value.',
        'members.k3.roles' => 'Each role belongs to one member.',
    ]);

    $submit([
        'email' => 'a@example.com',
        'members' => ['k1', 'k2', 'k3'],
        'members.k1.contact.email' => 'a@example.com', 'members.k1.roles' => ['admin'],
        'members.k2.contact.email' => '', 'members.k2.roles' => [],
        'members.k3.contact.email' => '', 'members.k3.roles' => [],
    ])->assertJsonMissingPath('errors');
});
