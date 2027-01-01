<?php

namespace Filament\Tests\CheckboxList;

use Filament\Actions\Action;
use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Contracts\HasDescription;
use Filament\Contracts\HasLabel;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\SelectOption;
use Filament\GridDirection;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;
use LogicException;

enum Technology: string implements HasDescription, HasLabel
{
    case Tailwind = 'tailwind';
    case Laravel = 'laravel';

    public function getLabel(): string
    {
        return $this === self::Tailwind ? 'Tailwind CSS' : 'Laravel';
    }

    public function getDescription(): ?string
    {
        return $this === self::Tailwind ? 'Utility-first CSS' : null;
    }
}

enum TaskAttribute: string implements HasAttribute
{
    case Labels = 'labels';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->label('Task labels')->options(['bug' => 'Bug', 'feature' => 'Feature']);
    }
}

class Member extends Model
{
    public $timestamps = false;

    protected $table = 'members';

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'member_role')->withPivot('source');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}

class Role extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'roles';
}

/**
 * @param  list<Component>  $components
 * @param  array<string, mixed> | null  $fill
 */
function registerSettings(array $components, ?array &$submitted = null, ?array $fill = null): void
{
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => $fill ?? [])->schema($components)->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();
}

/** @param array<string, mixed> $state */
function submitSettings(array $state): TestResponse
{
    return test()->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state]);
}

function rolesField(): CheckboxList
{
    return CheckboxList::make('roles')
        ->relationship(titleAttribute: 'name', modifyQueryUsing: static fn (Builder $query): Builder => $query->where('active', true))
        ->authorizeOptionUsing(static fn (Role $record): bool => (bool) $record->allowed)
        ->getOptionDescriptionFromRecordUsing(static fn (Role $record): ?string => $record->description)
        ->pivotData(test()->case['pivotData']);
}

/** @param list<Component> $fields */
function registerMemberForm(array $fields, ?ModelPersistence $persistence = null): void
{
    Panel::make('admin')->pages([Page::make('member')->content([
        Form::make('form')->subject(static fn (): Member | string => Member::first() ?? Member::class)
            ->persistence($persistence ?? ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema($fields),
    ])])->register();
}

/** @param array<string, mixed> $state */
function submitMember(array $state): TestResponse
{
    return test()->postJson('/admin/member', ['component' => 'form', 'method' => 'submit', 'state' => $state]);
}

/** @return array<int, string | null> */
function links(): array
{
    return DB::table('member_role')->where('member_id', 1)->orderBy('role_id')->pluck('source', 'role_id')->all();
}

function addRoles(int $count, bool $allowed = true): void
{
    $start = (int) DB::table('roles')->max('id') + 1;
    DB::table('roles')->insert(array_map(static fn (int $id): array => ['id' => $id, 'name' => "Role {$id}", 'allowed' => $allowed, 'active' => true], range($start, $start + $count - 1)));
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/relationship-checkbox-list.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table members (id integer primary key, name text, team_id integer)');
    DB::statement('create table roles (id integer primary key, name text, description text, allowed boolean, active boolean, deleted_at text)');
    DB::statement('create table member_role (member_id integer, role_id integer, source text, primary key (member_id, role_id))');
    DB::table('roles')->insert($this->case['roles']);
});

it('sends options, descriptions, layout, search and bulk toggle settings, and submits typed values', function (): void {
    $submitted = null;
    registerSettings([
        CheckboxList::make('technologies')
            ->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js', 'laravel' => new HtmlString('<strong>Laravel</strong>')])
            ->descriptions(['alpine' => new HtmlString('<em>Composes</em> behavior')])
            ->columns(['md' => 2])->columns(3)
            ->gridDirection(GridDirection::Row)
            ->searchable()
            ->searchPrompt('Search technologies')
            ->noSearchResultsMessage('No technologies found.')
            ->bulkToggleable()
            ->minItems(1)
            ->maxItems(2),
        CheckboxList::make('stack')->options(Technology::class),
        CheckboxList::make('priorities')->options([SelectOption::make(1, 'Low'), SelectOption::make(2, 'High')]),
        CheckboxList::make('flags')->options(['a' => 'A'])->default(['a']),
    ], $submitted, ['technologies' => ['laravel', 'laravel', 'tailwind'], 'stack' => [Technology::Laravel], 'priorities' => 2]);

    $form = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($form['props']['state'])->toBe(['technologies' => ['laravel', 'tailwind'], 'stack' => ['laravel'], 'priorities' => ['2'], 'flags' => ['a']])
        ->and($form['schema'][0]['type'])->toBe('checkbox-list')
        ->and($form['schema'][0]['props'])->toMatchArray([
            'options' => [
                ['value' => 'tailwind', 'label' => 'Tailwind CSS'],
                ['value' => 'alpine', 'label' => 'Alpine.js'],
                ['value' => 'laravel', 'label' => ['html' => '<strong>Laravel</strong>', 'plain' => 'Laravel']],
            ],
            'descriptions' => ['alpine' => ['html' => '<em>Composes</em> behavior', 'plain' => 'Composes behavior']],
            'columns' => ['md' => 2, 'lg' => 3],
            'gridDirection' => 'row',
            'searchable' => true,
            'searchPrompt' => 'Search technologies',
            'noSearchResultsMessage' => 'No technologies found.',
            'bulkToggleable' => true,
            'minItems' => 1,
            'maxItems' => 2,
        ])
        ->and($form['schema'][1]['props']['options'])->toBe([
            ['value' => 'tailwind', 'label' => 'Tailwind CSS', 'description' => 'Utility-first CSS'],
            ['value' => 'laravel', 'label' => 'Laravel'],
        ])
        ->and($form['schema'][3]['props'])->not->toHaveKey('columns')->not->toHaveKey('gridDirection');

    submitSettings(['technologies' => ['alpine'], 'stack' => ['tailwind', 'laravel'], 'priorities' => ['2', '1'], 'flags' => []])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['technologies' => ['alpine'], 'stack' => [Technology::Tailwind, Technology::Laravel], 'priorities' => [2, 1], 'flags' => []]);
});

it('resolves default messages and button labels in the request locale', function (): void {
    registerSettings([CheckboxList::make('technologies')->options(['a' => 'A'])->searchable()->searchPrompt(' ')->bulkToggleable()]);
    app()->setLocale('ar');

    $props = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props');
    expect($props['searchPrompt'])->toBe(__('filament-forms::components.select.search_prompt'))
        ->and($props['searchPrompt'])->not->toBe('Start typing to search')
        ->and($props['noSearchResultsMessage'])->toBe(__('filament-forms::components.select.no_search_results_message'))
        ->and(__('filament-forms::components.checkbox_list.actions.select_all.label'))->toBe('تحديد الكل')
        ->and(__('filament-forms::components.checkbox_list.actions.deselect_all.label'))->toBe('إلغاء تحديد الكل');
});

it('validates each value against the enabled options, the enum and the item limits', function (): void {
    registerSettings([
        CheckboxList::make('technologies')
            ->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js', 'laravel' => 'Laravel', 'livewire' => 'Livewire'])
            ->disableOptionWhen(static fn (string $value): bool => $value === 'livewire')
            ->disableOptionWhen(static fn (string $label): bool => $label === 'Laravel', merge: true)
            ->maxItems(2),
        CheckboxList::make('stack')->enum(Technology::class)->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js']),
        CheckboxList::make('required')->options(['a' => 'A'])->required(),
    ]);

    foreach ([['livewire'], ['laravel'], ['unknown'], ['tailwind', 'tailwind'], 'tailwind', ['tailwind' => 'tailwind'], [1]] as $value) {
        submitSettings(['technologies' => $value, 'stack' => [], 'required' => ['a']])->assertOk()
            ->assertJsonPath('errors.technologies', 'The selected technologies is invalid.');
    }

    submitSettings(['technologies' => ['tailwind', 'alpine', 'laravel'], 'stack' => ['alpine'], 'required' => []])->assertOk()
        ->assertJsonPath('errors.technologies', 'The selected technologies is invalid.')
        ->assertJsonPath('errors.stack', 'The selected stack is invalid.')
        ->assertJsonPath('errors.required', 'The required field is required.');
    submitSettings(['technologies' => ['tailwind', 'alpine'], 'stack' => ['tailwind'], 'required' => ['a']])->assertOk()->assertJsonMissingPath('errors');
});

it('reads enabled options and replaces disabling conditions unless they merge', function (): void {
    $field = CheckboxList::make('technologies')
        ->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js', 'laravel' => 'Laravel'])
        ->disableOptionWhen(static fn (string $value): bool => $value === 'alpine')
        ->disableOptionWhen(static fn (string $value): bool => $value === 'laravel')
        ->helperText(static fn (CheckboxList $component, Context $context): string => implode(', ', $component->getEnabledOptions($context)));
    registerSettings([$field]);

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.helperText', 'Tailwind CSS, Alpine.js');

    $field->disableOptionWhen(static fn (string $value): bool => $value === 'alpine', merge: true);
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.helperText', 'Tailwind CSS');
});

it('takes options and its label from an attribute, which component settings override', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([CheckboxList::fromAttribute(TaskAttribute::Labels)]),
        Form::make('override')->schema([CheckboxList::fromAttribute(TaskAttribute::Labels)->label('Other')->options(['docs' => 'Docs'])]),
    ])])->register();

    $schema = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');
    expect($schema[0]['schema'][0]['props']['label'])->toBe('Task labels')
        ->and(array_column($schema[0]['schema'][0]['props']['options'], 'value'))->toBe(['bug', 'feature'])
        ->and($schema[1]['schema'][0]['props']['label'])->toBe('Other')
        ->and(array_column($schema[1]['schema'][0]['props']['options'], 'value'))->toBe(['docs']);
    $this->postJson('/admin/settings', ['component' => 'override', 'method' => 'submit', 'state' => ['labels' => ['bug']]])->assertOk()
        ->assertJsonPath('errors.labels', 'The selected other is invalid.');
});

it('sends customized bulk toggle buttons that still run in the browser', function (): void {
    registerSettings([
        CheckboxList::make('technologies')->options(['a' => 'A'])->bulkToggleable()
            ->selectAllAction(static fn (Action $action): Action => $action->label('Select every technology'))
            ->deselectAllAction(static fn (Action $action) => null),
    ]);

    $field = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
    $slots = collect($field['schema'] ?? [])->keyBy('key');
    $selectAll = $slots['form.technologies.@selectAllButton']['schema'][0]['props'];
    $deselectAll = $slots['form.technologies.@deselectAllButton']['schema'][0]['props'];
    expect($selectAll)->toMatchArray(['label' => 'Select every technology', 'trigger' => 'link', 'size' => 'sm'])
        ->and($selectAll['action']['repeaterOperation'])->toBe('selectAll')
        ->and($deselectAll['label'])->toBe('Deselect all')
        ->and($deselectAll['action']['repeaterOperation'])->toBe('deselectAll');
});

it('rejects a modal on a customized bulk toggle button', function (): void {
    registerSettings([
        CheckboxList::make('technologies')->options(['a' => 'A'])->bulkToggleable()
            ->selectAllAction(static fn (Action $action): Action => $action->modal(Modal::make()->heading('Confirm'))),
    ]);
    expect(fn () => $this->withoutExceptionHandling()->get('/admin/settings', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "The selectAll action runs in the browser, so it can't open a modal.");
});

it('disables values chosen in sibling repeater items', function (): void {
    registerSettings([
        Repeater::make('members')->schema([
            CheckboxList::make('roles')->options(['lead' => 'Lead', 'reviewer' => 'Reviewer'])->disableOptionsWhenSelectedInSiblingRepeaterItems(),
        ]),
    ], fill: ['members' => [['roles' => ['lead']], ['roles' => []]]]);

    $items = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.schema');
    $options = array_map(static fn (array $item): array => collect($item['schema'])->firstWhere('type', 'checkbox-list')['props']['options'], $items);
    expect($options[0])->toBe([['value' => 'lead', 'label' => 'Lead'], ['value' => 'reviewer', 'label' => 'Reviewer']])
        ->and($options[1])->toBe([['value' => 'lead', 'label' => 'Lead', 'disabled' => true], ['value' => 'reviewer', 'label' => 'Reviewer']]);
});

it('rejects relationship settings without a relationship, a missing authorization and a `BelongsTo` relationship', function (): void {
    expect(static fn () => registerMemberForm([CheckboxList::make('roles')->options(['a' => 'A'])->pivotData(['source' => 'form'])]))
        ->toThrow(LogicException::class, 'Relationship option settings require relationship().')
        ->and(static fn () => registerMemberForm([CheckboxList::make('roles')->relationship(titleAttribute: 'name')]))
        ->toThrow(LogicException::class, 'authorizeOptionUsing');

    registerMemberForm([CheckboxList::make('team')->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (): bool => true)]);
    expect(fn () => $this->withoutExceptionHandling()->get('/admin/member', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'BelongsToMany');
});

it('writes pivot data to visible links on an unchanged save and leaves links the user cannot see or manage untouched', function (): void {
    DB::table('members')->insert(['id' => 1, 'name' => 'Ada']);
    Member::sole()->roles()->attach([1 => ['source' => 'import'], 2 => ['source' => 'import'], 4 => ['source' => 'import'], 5 => ['source' => 'import']]);
    registerMemberForm([TextInput::make('name'), rolesField()]);

    $draft = $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect($draft['roles'])->toBe(['1', '2']);
    submitMember(['name' => 'Changed', 'roles' => $draft['roles']])->assertOk()->assertJsonMissingPath('errors');
    expect(Member::sole()->name)->toBe('Changed')->and(links())->toBe([1 => 'form', 2 => 'form', 4 => 'import', 5 => 'import']);
});

it('rejects a role that `disableOptionWhen()` disables without saving the member', function (): void {
    DB::table('members')->insert(['id' => 1, 'name' => 'Original']);
    Member::sole()->roles()->attach(1, ['source' => 'import']);
    registerMemberForm([TextInput::make('name'), rolesField()->disableOptionWhen(static fn (string $value): bool => $value === '3')]);

    $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.options.2', ['value' => '3', 'label' => 'Viewer', 'disabled' => true]);
    submitMember(['name' => 'Changed', 'roles' => ['3']])->assertOk()->assertJsonStructure(['errors' => ['roles']]);
    expect(Member::sole()->name)->toBe('Original')->and(links())->toBe([1 => 'import']);
});

it('excludes soft-deleted records from the options and leaves their links alone', function (): void {
    DB::table('members')->insert(['id' => 1, 'name' => 'Ada']);
    Member::sole()->roles()->attach([1 => ['source' => 'import'], 3 => ['source' => 'import']]);
    Role::findOrFail(3)->delete();
    registerMemberForm([rolesField()]);

    $form = $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect(array_column($form['schema'][0]['props']['options'], 'value'))->toBe(['1', '2'])
        ->and($form['props']['state']['roles'])->toBe(['1']);

    submitMember(['roles' => ['2', '3']])->assertOk()->assertJsonStructure(['errors' => ['roles']]);
    submitMember(['roles' => ['2']])->assertOk()->assertJsonMissingPath('errors');
    expect(links())->toBe([2 => 'form', 3 => 'import']);
});

it('neither requires a value nor evaluates pivot data above 100 options, and explains the limit in Arabic', function (): void {
    $case = $this->case['oversized'];
    DB::table('members')->insert(['id' => 1, 'name' => 'Original']);
    Member::sole()->roles()->attach([1 => ['source' => 'import'], 2 => ['source' => 'import']]);
    addRoles($case['count'] - 2);
    $original = links();
    registerMemberForm([TextInput::make('name'), rolesField()->submittedWhenDisabled()->required()
        ->pivotData(static fn (): never => throw new LogicException('Unexpected pivot write'))]);

    $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Role 9')
        ->assertJsonPath('props.page.schema.0.schema.1.props.helperText', $case['helperText']);
    submitMember($case['forged'])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('submitted.state.roles', $case['state']);
    expect(Member::sole()->name)->toBe('Changed')->and(links())->toBe($original);

    app()->setLocale('ar');
    $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.helperText', $case['arabicHelperText']);
});

it('explains the link limit like a select when its own options replace the relationship\'s', function (): void {
    DB::table('members')->insert(['id' => 1, 'name' => 'Original']);
    addRoles(100);
    Member::sole()->roles()->attach([1, 2, 3, ...range(6, 105)], ['source' => 'import']);
    $original = links();
    registerMemberForm([TextInput::make('name'), rolesField()->options(['1' => 'Admin', '2' => 'Editor'])]);

    $form = $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($form['props']['state']['roles'])->toBeNull()
        ->and($form['schema'][1]['props'])->toMatchArray([
            'options' => [],
            'disabled' => true,
            'helperText' => 'You can’t edit more than 100 links here. Saving other changes leaves these links unchanged.',
        ]);

    submitMember(['name' => 'Changed', 'roles' => ['1']])->assertOk()->assertJsonMissingPath('errors');
    expect(Member::sole()->name)->toBe('Changed')->and(links())->toBe($original);
});

it('counts only authorized records towards the limit', function (): void {
    addRoles(97);
    addRoles(50, allowed: false);
    $checks = 0;
    registerMemberForm([rolesField()->authorizeOptionUsing(static function (Role $record) use (&$checks): bool {
        $checks++;

        return (bool) $record->allowed;
    })]);

    $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(100, 'props.page.schema.0.schema.0.props.options')
        ->assertJsonPath('props.page.schema.0.schema.0.props.disabled', false);
    // Filling and rendering each load the options once, as the form state changes in between.
    expect($checks)->toBe(2 * 151);
});

it('rechecks authorization after validation inside the save transaction', function (): void {
    registerMemberForm([TextInput::make('name'), rolesField()], ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->mutateDataBeforeCreateUsing(static function (array $data): array {
            DB::table('roles')->where('id', 2)->update(['allowed' => false]);

            return $data;
        }));

    submitMember(['name' => 'Ada', ...$this->case['create']])->assertOk()->assertJsonStructure(['errors' => ['roles']]);
    expect(Member::count())->toBe(0)->and(links())->toBe([]);
});

it('submits typed related keys and uses record labels from a callback', function (): void {
    $submitted = null;
    registerMemberForm([rolesField()->getOptionLabelFromRecordUsing(static fn (Role $record): Htmlable => new HtmlString('<b>' . e($record->name) . '</b>'))
        ->submitUsing(static function (array $state) use (&$submitted): array {
            $submitted = $state;

            return $state;
        })]);

    $options = $this->get('/admin/member', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.props.options');
    expect($options[0]['label'])->toBe(['html' => '<b>Admin</b>', 'plain' => 'Admin']);

    submitMember(['roles' => ['2']])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe([2])->and(links())->toBe([2 => 'form']);
});
