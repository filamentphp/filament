<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Badge;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Dropdown;
use Filament\Schemas\Components\DropdownItem;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Link;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Trigger;
use Filament\Schemas\Method;
use Filament\SlideOverPosition;
use Filament\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

enum TeamIcon: string
{
    case Invite = 'heroicon-envelope';
}

enum NumericIcon: int
{
    case Invite = 1;
}

it('renders nested action groups and keeps submitter defaults separate from opening arguments', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        ActionGroup::make('tools')->color('primary')->actions([
            ActionGroup::make('more')->buttonGroup()->actions(static fn (): array => [
                Action::make('invite')->arguments(['source' => 'teams'])->openFromUrl()
                    ->icon('heroicon-plus')
                    ->trigger(static fn (DropdownItem $item): DropdownItem => $item->badge(static fn (): string => 'New')->tooltip('Add member'))
                    ->keyBindings(['ctrl+i'])
                    ->extraAttributes(['data-testid' => 'invite'])->successNotificationTitle('Prepared')
                    ->failureNotificationTitle('Failed')->successRedirectUrl('/')
                    ->schema([TextInput::make('email')])->action(static fn (array $arguments): array => $arguments)
                    ->modal(Modal::make()->width(static fn (): Width => Width::FiveExtraLarge)->alignment(static fn (): Alignment => Alignment::Center)->slideOverPosition(static fn (): SlideOverPosition => SlideOverPosition::Start)
                        ->stickyFooter()->stickyHeader()->closeByClickingAway(false)->closeByEscaping(false)
                        ->autofocus(false)->icon('heroicon-plus')->eyebrow('Team access')->closeButton()
                        ->extraFooterActions([Action::make('another')->submit()->arguments(['another' => true])->resetFormAfterSubmit()])),
            ]),
            Action::make('guide')->url('/')->openUrlInNewTab()->postToUrl()->trigger(static fn (DropdownItem $item): DropdownItem => $item->badge('Old')->badge(null)),
        ]),
    ])])->register();

    $group = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $invite = $group['schema'][0]['schema'][0];
    expect($group['type'])->toBe('action-group')
        ->and($group['props'])->not->toHaveKey('buttonGroup')
        ->and($group['schema'][0]['props']['buttonGroup'])->toBeTrue()
        ->and($group['schema'][1]['props'])->toMatchArray(['openUrlInNewTab' => true, 'postToUrl' => true])->not->toHaveKey('badge')
        ->and($invite['key'])->toBe('tools.more.invite')
        ->and($invite['props'])->toMatchArray([
            'arguments' => ['source' => 'teams'], 'openFromUrl' => true, 'trigger' => 'dropdownItem',
            'badge' => 'New', 'tooltip' => 'Add member', 'keyBindings' => ['ctrl+i'],
            'extraAttributes' => ['data-testid' => 'invite'], 'successNotificationTitle' => 'Prepared',
            'failureNotificationTitle' => 'Failed', 'successRedirectUrl' => '/',
        ])->and($invite['surfaces']['modal']['props'])->toMatchArray([
            'width' => '5xl', 'alignment' => 'center', 'slideOverPosition' => 'start', 'stickyHeader' => true, 'stickyFooter' => true,
            'closeByClickingAway' => false, 'closeByEscaping' => false, 'autofocus' => false, 'icon' => 'heroicon-plus', 'eyebrow' => 'Team access', 'closeButton' => true,
        ]);

    $this->postJson('/admin/dashboard', [
        'component' => 'tools.more.invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath('result.schema.1.schema.1.props.resetFormAfterSubmit', [])
        ->assertJsonPath('result.schema.1.schema.1.props.arguments', ['another' => true]);
});

it('resolves string-backed icons on actions, groups and dialogs', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        ActionGroup::make('tools')->icon(TeamIcon::Invite)->actions([
            Action::make('remove')->iconButton()->icon(static fn (): Heroicon => Heroicon::Trash)
                ->modal(Modal::make()->icon(Expression::when(Expression::state('mode')->is('archive'), then: 'archive', otherwise: Heroicon::OutlinedTrash))),
            Action::make('invite')->icon(TeamIcon::Invite)->icon(null)->modal(Modal::make()->icon(static fn (): TeamIcon => TeamIcon::Invite)),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.icon', 'heroicon-envelope')
        ->assertJsonPath('props.page.schema.0.schema.0.props.icon', 'heroicon-trash')
        ->assertJsonPath('props.page.schema.0.schema.0.surfaces.modal.props.icon', 'heroicon-o-trash')
        ->assertJsonPath('props.page.schema.0.schema.0.surfaces.modal.expressions.icon.if.1.value', 'archive')
        ->assertJsonPath('props.page.schema.0.schema.0.surfaces.modal.expressions.icon.if.2.value', 'heroicon-o-trash')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.props.icon')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.modal.props.icon', 'heroicon-envelope');

    expect(fn (): array => Action::make('invite')->icon(NumericIcon::Invite)->getProps(app(Context::class)))
        ->toThrow(LogicException::class, 'string-backed enum');
});

it('rejects trigger sizes and breakpoints the UI cannot draw, including expression results', function (): void {
    $context = app(Context::class);

    expect(fn (): array => Action::make('filter')->icon('heroicon-funnel')->trigger(Button::make()->iconSize(IconSize::ExtraLarge))->getProps($context))
        ->toThrow(LogicException::class, 'Unsupported trigger icon size')
        ->and(fn (): array => Action::make('filter')->trigger(Button::make()->labeledFrom(Expression::when(Expression::state('compact')->is(true), then: 'tablet', otherwise: 'md')))->getProps($context))
        ->toThrow(LogicException::class, "Unsupported breakpoint ['tablet']")
        ->and(fn (): array => Action::make('filter')->trigger(Link::make()->size('huge'))->getProps($context))
        ->toThrow(LogicException::class, 'Unsupported size');
});

it('rejects dropdown placements and heights the browser cannot apply safely', function (): void {
    $context = app(Context::class);
    $group = static fn (): ActionGroup => ActionGroup::make('tools')->actions([Action::make('help')->url('/help')]);

    expect(fn (): array => $group()->dropdown(Dropdown::make()->placement('middle'))->getProps($context))
        ->toThrow(LogicException::class, 'Unsupported dropdown placement')
        ->and(fn (): array => $group()->dropdown(static fn (Dropdown $dropdown): Dropdown => $dropdown->maxHeight('1px; background: red'))->getProps($context))
        ->toThrow(LogicException::class, 'Unsupported dropdown max height')
        ->and($group()->dropdown(static fn (Dropdown $dropdown): Dropdown => $dropdown->autoPlacement())->dropdown(static fn (Dropdown $dropdown): Dropdown => $dropdown->maxHeight('50vh'))->getProps($context))
        ->toMatchArray(['trigger' => 'iconButton', 'dropdownPlacement' => 'auto', 'dropdownMaxHeight' => '50vh']);
});

it('resolves an explicit trigger over a slot default regardless of order, using the default size unless it sets one, then applies trigger callbacks in order', function (): void {
    $context = app(Context::class);
    $action = static fn (): Action => Action::make('edit')->icon('heroicon-pencil');

    expect($action()->getProps($context))->toMatchArray(['trigger' => 'button'])->not->toHaveKey('size')
        ->and($action()->link()->defaultTrigger(IconButton::make()->size('sm'))->getProps($context))->toMatchArray(['trigger' => 'link', 'size' => 'sm'])
        ->and($action()->trigger(Link::make()->size('lg'))->defaultTrigger(IconButton::make()->size('sm'))->getProps($context))->toMatchArray(['trigger' => 'link', 'size' => 'lg'])
        ->and($action()->defaultTrigger(Link::make()->size('sm'))->getProps($context))->toMatchArray(['trigger' => 'link', 'size' => 'sm'])
        ->and($action()->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('First'))->defaultTrigger(Link::make()->size('sm'))
            ->trigger(static fn (Link $link): Link => $link->tooltip('Second')->size('lg'))->getProps($context))
        ->toMatchArray(['trigger' => 'link', 'size' => 'lg', 'tooltip' => 'Second'])
        ->and($action()->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('Dropped'))->badge()->trigger(Badge::make())->getProps($context))
        ->not->toHaveKey('tooltip')
        ->and(ActionGroup::make('more')->actions([$action()])->getProps($context))->toMatchArray(['trigger' => 'iconButton'])
        ->and(ActionGroup::make('more')->actions([$action()->link()->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('Edit it'))])
            ->getSchema($context)->getComponents()[0]->getProps($context))
        ->toMatchArray(['trigger' => 'dropdownItem', 'tooltip' => 'Edit it'])
        ->and(ActionGroup::make('row')->buttonGroup()->actions([$action()->link()])->getSchema($context)->getComponents()[0]->getProps($context))
        ->toMatchArray(['trigger' => 'link'])
        ->and(fn (): array => $action()->trigger(DropdownItem::make())->getProps($context))
        ->toThrow(LogicException::class, 'A dropdown item trigger must be in an action group');

    $firstChild = static fn (ActionGroup $group): array => $group->getSchema($context)->getComponents()[0]->getProps($context);

    expect($firstChild(ActionGroup::make('row')->dropdown(false)->actions([$action()->link()])))->toMatchArray(['trigger' => 'link'])
        ->and(ActionGroup::make('row')->dropdown(false)->getProps($context))->toMatchArray(['dropdown' => false])
        ->and($firstChild(ActionGroup::make('more')->actions([ActionGroup::make('row')->buttonGroup()->dropdown(false)->actions([$action()->link()])])
            ->getSchema($context)->getComponents()[0]))->toMatchArray(['trigger' => 'dropdownItem'])
        ->and(ActionGroup::make('more')->dropdown(false)->dropdown(static fn ($dropdown) => $dropdown->width('xs'))->getProps($context))
        ->toMatchArray(['dropdownWidth' => 'xs'])->not->toHaveKey('dropdown')
        ->and(fn (): Action => $action()->badge('3'))
        ->toThrow(LogicException::class, 'takes no arguments');
});

it('leaves `url()` and `close()` settings replaceable by later calls', function (): void {
    $context = app(Context::class);
    $props = Action::make('docs')->url('/docs', shouldOpenInNewTab: true)->url('/help')->getProps($context);
    $closed = Action::make('dismiss')->close()->close(false)->getProps($context);

    expect($props)->toMatchArray(['url' => '/help', 'openUrlInNewTab' => true])
        ->and($closed)->not->toHaveKey('close');
});

it('omits only the dialog trigger without hiding its content from preparation', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('review')->hiddenTrigger()->schema([Text::make('Details')]),
        Action::make('help')->modal(Modal::make()->heading('Help'))->hiddenTrigger()->hiddenTrigger(false),
        Action::make('home')->hiddenTrigger()->url('/'),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.hiddenTrigger', true)
        ->assertJsonMissingPath('props.page.schema.1.props.hiddenTrigger')
        ->assertJsonMissingPath('props.page.schema.2.props.hiddenTrigger');
    $this->postJson('/admin/dashboard', ['component' => 'review', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.props.content', 'Details');
});

it('rejects non-action children in static and resolved groups', function (): void {
    $group = ActionGroup::make('tools');
    expect(fn () => Schema::validate([$group->actions([Text::make('Content')])]))->toThrow(LogicException::class, 'only contain actions')
        ->and(fn (): array => Schema::render([$group->actions(static fn (): array => [Text::make('Content')])], new Context(request())))->toThrow(LogicException::class, 'only contain actions');
});

it('rejects `schema()` on an action group in favor of `actions()`', function (): void {
    expect(fn (): ActionGroup => ActionGroup::make('tools')->schema([Action::make('invite')]))
        ->toThrow(LogicException::class, 'with `actions()`, not `schema()`');
});

it('rejects layout and state settings on actions and groups', function (string $class): void {
    $trigger = $class::make('tools');
    $unused = static fn (): never => throw new RuntimeException('Unexpected callback');

    expect(fn () => $trigger->columns(2))->toThrow(LogicException::class)
        ->and(fn () => $trigger->gap(false))->toThrow(LogicException::class)
        ->and(fn () => $trigger->dense(false))->toThrow(LogicException::class)
        ->and(fn () => $trigger->slot('footer', $unused))->toThrow(LogicException::class)
        ->and(fn () => $trigger->statePath('details'))->toThrow(LogicException::class)
        ->and(fn () => $trigger->afterStateUpdated($unused))->toThrow(LogicException::class)
        ->and(fn () => $trigger->clearAfterStateUpdatedHooks())->toThrow(LogicException::class)
        ->and([$trigger, 'relationship'])->not->toBeCallable();
})->with([Action::class, ActionGroup::class]);

it('authorizes actions even with browser visibility and checks access again before mounting', function (): void {
    Gate::define('invite', static fn (?object $user): bool => false);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('invite')->authorize('invite')->hidden(Expression::state('name')->is('Hidden'))
            ->schema(static fn (): never => throw new RuntimeException('Unexpected preparation')),
        Action::make('send')->authorize(static fn (): bool => false)->action(static fn (): never => throw new RuntimeException('Unexpected execution')),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.hidden', true)
        ->assertJsonMissingPath('props.page.schema.0.surfaces');
    $this->postJson('/admin/dashboard', ['component' => 'invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertNotFound();
    $this->postJson('/admin/dashboard', ['component' => 'send', 'method' => 'action'])->assertNotFound();
});

it('distinguishes unavailable, immediate and confirmed actions embedded in a field', function (): void {
    $context = app(Context::class);
    $action = Action::make('insert')->action(static fn (): array => [])
        ->requiresConfirmation(static fn (): bool => true);

    expect($action->getActionFormModal(null))->toBeNull()
        ->and($action->getActionFormModal($context))->toBeInstanceOf(Modal::class)
        ->and($action->requiresConfirmation(false)->getActionFormModal($context))->toBeNull()
        ->and($action->disabled()->getActionFormModal($context))->toBeFalse()
        ->and($action->disabled(false)->schema([])->getActionFormModal($context))->toBeInstanceOf(Modal::class)
        ->and(fn () => $action->validateParentForm()->getActionFormModal($context))->toThrow(LogicException::class, 'validateParentForm()');
});

it('opens a form from an untrusted argument without replacing protected defaults', function (): void {
    $action = Action::make('edit')->fillForm(static fn (): never => throw new LogicException('Replaced fill'))
        ->fillFormFromArgument('config')->schema([
            TextInput::make('heading')->required(),
            TextInput::make('owner')->disabled()->submittedWhenDisabled()->default('staff'),
            TextInput::make('secret')->hidden()->submittedWhenHidden()->default('private'),
            Repeater::make('links')->defaultItems(0)->schema([
                TextInput::make('label'),
                TextInput::make('source')->disabled()->submittedWhenDisabled()->default('site'),
            ]),
        ])->action(static fn (array $data): array => $data);
    Panel::make('admin')->pages([Page::make('dashboard')->content([$action])])->register();

    $arguments = ['surface' => 'modal', 'key' => 'modal', 'mount' => ['config' => [
        'heading' => 'Stored', 'owner' => 'forged', 'secret' => 'forged', 'other' => 'unknown',
        'links' => [['label' => 'Shop', 'source' => 'forged']],
    ]]];
    $response = $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => $arguments]);
    $state = $response->assertOk()->assertDontSee('private')->assertDontSee('forged')->assertDontSee('unknown')->json('result.schema.0.props.state');
    $key = $state['links'][0];
    expect($state)->toMatchArray(['heading' => 'Stored', 'owner' => 'staff', "links.{$key}.label" => 'Shop', "links.{$key}.source" => 'site']);

    $arguments['request'] = ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => [
        ...$state, 'heading' => 'Edited', 'owner' => 'forged', 'secret' => 'forged', "links.{$key}.source" => 'forged',
    ]];
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'applySurface', 'arguments' => $arguments])
        ->assertOk()->assertJsonPath('result.result', [
            'heading' => 'Edited', 'owner' => 'staff', 'secret' => 'private', 'links' => [['label' => 'Shop', 'source' => 'site']],
        ]);
    $arguments['mount']['config'] = 'invalid';
    unset($arguments['request']);
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => $arguments])->assertUnprocessable();
});

it('keeps the original value when a draft changes how a field edits it', function (string $format, bool $simple): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->fillFormFromArgument('config')->schema([
            TextInput::make('kind'),
            Section::make('Format')->schema(static fn (Get $get): array => $get('kind') === 'post' ? [TextInput::make('format')] : []),
            Section::make('Post')->schema(static fn (Get $get): array => [
                match ($get('format')) {
                    'select' => Select::make('tags')->multiple()->options(['one' => 'One', 'two' => 'Two']),
                    'text' => TextInput::make('tags'),
                    'names' => Repeater::make('tags')->simple(TextInput::make('name')),
                    default => $simple
                        ? Repeater::make('tags')->maxItemsForProcessing($get('kind') === 'post' ? 1 : 2)->simple(TextInput::make('tag'))
                        : Repeater::make('tags')->schema([TextInput::make('tag')]),
                },
            ]),
        ])->action(static fn (array $data): array => $data),
    ])])->register();

    $tags = $format === 'text' ? 'two' : ['two', 'one'];
    $arguments = ['surface' => 'modal', 'key' => 'modal', 'mount' => ['config' => ['kind' => 'post', 'format' => $format, 'tags' => $tags]]];
    $response = $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => $arguments]);

    if ($format === 'rows') {
        $response->assertUnprocessable();

        return;
    }

    $state = $response->assertOk()->json('result.schema.0.props.state');
    $arguments['request'] = ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => $state];
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'applySurface', 'arguments' => $arguments])
        ->assertOk()->assertJsonPath('result.result.tags', $tags);
})->with([['select', true], ['select', false], ['names', true], ['names', false], ['text', false], ['rows', false], ['rows', true]]);

it('runs hooks and rate limits only after validation without trusting argument defaults', function (bool $editor): void {
    $events = [];
    $action = Action::make('invite')->rateLimit(1)->arguments(['source' => 'default'])
        ->before(static function (array $arguments, array $data) use (&$events): void {
            $events[] = [$arguments['source'], $data];
        })->action(static function (Action $action, array $arguments) use (&$events): string {
            $events[] = $action->getKey();

            return $arguments['source'];
        })->after(static function (string $result) use (&$events): void {
            $events[] = $result;
        });

    if ($editor) {
        $action->schema([TextInput::make('email')->required()]);
    }

    Panel::make('admin')->pages([Page::make('dashboard')->content([$action])])->register();
    $arguments = ['source' => 'browser', 'data' => ['email' => 'forged'], 'action' => 'forged'];
    $invoke = fn (string $email) => $this->postJson('/admin/dashboard', [
        'component' => 'invite', 'method' => $editor ? 'applySurface' : 'action',
        'arguments' => $editor ? ['surface' => 'modal', 'key' => 'modal', 'mount' => $arguments, 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['email' => $email], 'arguments' => (object) [],
        ]] : $arguments,
    ]);

    if ($editor) {
        $invoke('')->assertOk()->assertJsonStructure(['result' => ['errors' => ['email']]]);
    }

    $invoke('member@example.com')->assertOk()->assertJsonPath($editor ? 'result.result' : 'result', 'browser');
    $invoke('other@example.com')->assertTooManyRequests();
    expect($events)->toBe([['browser', $editor ? ['email' => 'member@example.com'] : []], 'invite', 'browser']);
})->with([true, false]);

it('injects the nearest field slot owner as `$state` only for actions in that slot', function (): void {
    $inspect = Action::make('inspect')->icon(Heroicon::MagnifyingGlass)
        ->action(Method::make(static fn (mixed $state = 'unbound'): mixed => $state));
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('name')->hintAction($inspect)->belowContent([
                TextInput::make('alias')->prefixAction($inspect)->suffixAction($inspect),
                Repeater::make('members')->schema([$inspect]),
            ]),
            $inspect,
        ]),
    ])])->register();

    $invoke = fn (string $key) => $this->postJson('/admin/dashboard', [
        'component' => "settings.{$key}", 'method' => 'action',
        'state' => ['name' => 'Grace', 'alias' => 'G', 'members' => ['first']],
    ])->assertOk();
    $invoke('name.@hintActions.inspect')->assertJsonPath('result', 'Grace');
    $invoke('name.@belowContent.alias.@prefixActions.inspect')->assertJsonPath('result', 'G');
    $invoke('name.@belowContent.alias.@suffixActions.inspect')->assertJsonPath('result', 'G');
    $invoke('name.@belowContent.members.first.inspect')->assertJsonPath('result', 'unbound');
    $invoke('inspect')->assertJsonPath('result', 'unbound');
});

it('keeps field slot state separate from grouped actions and their modal data', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('title')->default('Draft')->belowContent(ActionGroup::make('tools')
                ->label(static fn (string $state): string => "Tools for {$state}")
                ->actions([
                    Action::make('edit')->schema([TextInput::make('title')->required()])
                        ->action(static function (Action $component, Action $action, string $state, array $data, Get $get, Set $set): array {
                            $set('title', $data['title']);

                            return [$component === $action, $component->getKey(), $state, $get('title')];
                        }),
                ])),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonFragment(['label' => 'Tools for Draft']);
    $this->postJson('/admin/dashboard', [
        'component' => 'settings.title.@belowContent.tools.edit', 'method' => 'applySurface', 'state' => ['title' => 'Edited'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['title' => 'New'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('result.result', [true, 'edit', 'Edited', 'New'])->assertJsonPath('state.title', 'New');
});

it('limits each action by its owning path, sharing a limit across repeater items', function (): void {
    $send = Action::make('send')->rateLimit(1)->action(static fn (): string => 'Sent');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        ActionGroup::make('billing')->actions([$send]),
        ActionGroup::make('reports')->actions([$send]),
        Form::make('settings')->schema([Repeater::make('members')->schema([$send])]),
    ])])->register();

    $invoke = fn (string $component) => $this->postJson('/admin/dashboard', [
        'component' => $component, 'method' => 'action', 'state' => ['members' => ['first', 'second']],
    ]);
    $invoke('billing.send')->assertOk()->assertJsonPath('result', 'Sent');
    $invoke('reports.send')->assertOk()->assertJsonPath('result', 'Sent');
    $invoke('billing.send')->assertTooManyRequests();
    $invoke('settings.members.first.send')->assertOk()->assertJsonPath('result', 'Sent');
    $invoke('settings.members.second.send')->assertTooManyRequests();
});

it('separates limits on identical local actions mounted by different surface owners', function (): void {
    $modal = Modal::make()->schema([Action::make('send')->rateLimit(1)->action(static fn (): string => 'Sent')]);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('billing')->modal($modal),
        Action::make('reports')->modal($modal),
    ])])->register();

    $invoke = fn (string $owner) => $this->postJson('/admin/dashboard', [
        'component' => $owner, 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'send', 'method' => 'action', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ]);
    $invoke('billing')->assertOk()->assertJsonPath('result.result', 'Sent');
    $invoke('reports')->assertOk()->assertJsonPath('result.result', 'Sent');
    $invoke('billing')->assertTooManyRequests();
});

it('rejects `before()` and `after()` without an executable action handler', function (): void {
    $hook = static fn (): never => throw new RuntimeException('Unexpected hook');

    foreach ([
        Action::make('visit')->before($hook)->url('/admin'),
        Action::make('save')->action($hook)->after($hook)->submit(),
        Action::make('dismiss')->close()->before($hook),
        Action::make('view')->schema([Text::make('Details')])->after($hook),
    ] as $action) {
        expect(fn () => Schema::validate([$action]))->toThrow(LogicException::class, 'require an action handler');
    }

    Schema::validate([Action::make('visit')->before($hook)->after($hook)->url('/admin')->before(null)->after(null)]);
});

it('keeps `replace()` local to the confirmed invocation without interrupting the transaction or changing the result', function (): void {
    DB::statement('create table events (name text)');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('invite')->requiresConfirmation()->databaseTransaction()
            ->action(static function (Action $action, array $arguments): string {
                if ($arguments['review'] ?? false) {
                    $action->replace('review', ['id' => 42]);
                }

                return 'Prepared';
            })->after(static function (string $result): void {
                DB::table('events')->insert(['name' => $result]);
            }),
    ])])->register();

    $request = ['component' => 'invite', 'method' => 'action'];
    $this->postJson('/admin/dashboard', [...$request, 'arguments' => ['review' => true]])->assertOk()
        ->assertExactJson(['result' => 'Prepared', 'replacement' => ['action' => 'review', 'arguments' => ['id' => 42]]]);
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertExactJson(['result' => 'Prepared']);
    expect(DB::table('events')->pluck('name')->all())->toBe(['Prepared', 'Prepared']);
});

it('returns a nested reading action replacement beside its result and omits empty arguments', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('editor')->schema([
            Action::make('inspect')->action(Method::make(static fn (): bool => false))
                ->after(static function (Action $action): void {
                    $action->replace('review');
                }),
        ])->action(static fn (): null => null),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'editor', 'method' => 'readSurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form.inspect', 'method' => 'action', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertExactJson(['result' => ['result' => false, 'replacement' => ['action' => 'review']]]);
});

it('stops direct and validated actions without publishing draft changes and rolls back by default', function (bool $editor, string $outcome, bool $rollBack): void {
    DB::statement('create table events (name text)');
    $action = Action::make('invite')->databaseTransaction()->action(static function (Action $action, Set $set) use ($outcome, $rollBack): void {
        DB::table('events')->insert(['name' => 'started']);
        $set('title', 'Discarded');
        $action->replace('review');

        if ($rollBack) {
            $action->{$outcome}();
        }

        $action->{$outcome}(shouldRollBackDatabaseTransaction: false);
    })->after(static fn (): never => throw new RuntimeException('Unexpected after hook'));

    if ($editor) {
        $action->schema([TextInput::make('email')]);
    }

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([TextInput::make('title'), $action]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.invite', 'method' => $editor ? 'applySurface' : 'action', 'state' => ['title' => 'Draft'],
        'arguments' => $editor ? ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['email' => 'member@example.com'], 'arguments' => (object) [],
        ]] : (object) [],
    ])->assertOk()->assertJsonPath($editor ? 'result.outcome' : 'outcome', $outcome)
        ->assertJsonMissingPath('replacement')->assertJsonMissingPath('result.replacement')
        ->assertJsonMissingPath('state.title')->assertJsonMissingPath('result.submitted')->assertJsonMissingPath('result.completion');
    expect(DB::table('events')->count())->toBe($rollBack ? 0 : 1);
})->with([true, false])->with(['halt', 'cancel'])->with([true, false]);

it('withholds confirmation when middleware owns the transaction', function (?string $connection): void {
    config(['database.connections.orders' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $database = DB::connection($connection);
    $database->statement('create table orders (name text)');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('place')->action(static function (Action $action) use ($database): void {
            $database->table('orders')->insert(['name' => 'pending']);
            $action->partialSuccess('Order saved. Receipt not sent.');
        }),
    ])])->register();

    $database->beginTransaction();
    $this->postJson('/admin/dashboard', ['component' => 'place', 'method' => 'action'])
        ->assertOk()->assertJsonPath('outcome', 'unknown')->assertJsonMissing(['message' => 'Order saved. Receipt not sent.']);
    $database->rollBack();
    expect($database->table('orders')->count())->toBe(0);
})->with([null, 'orders']);

it('publishes feedback only after the action transaction settles', function (): void {
    DB::statement('create table attempts (name text)');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('place')->databaseTransaction()
            ->before(static function (Action $action): void {
                $action->failure('Order pending.');
            })
            ->action(static function (Action $action, array $arguments): string {
                $action->replace('review');
                DB::table('attempts')->insert(['name' => $arguments['name']]);

                match ($arguments['name']) {
                    'rejected' => $action->failure('Order not saved.'),
                    'timeout' => $action->unknown('Order saved. Receipt delivery unknown.'),
                    'refused', 'pending', 'rollback' => $action->partialSuccess('Order saved. Receipt not sent.'),
                    default => $action->success(),
                };

                if ($arguments['name'] === 'rollback') {
                    $action->halt();
                }

                return 'Done';
            })->after(static function (): void {
                DB::table('attempts')->insert(['name' => 'after']);
            }),
    ])])->register();

    $place = fn (string $name) => $this->postJson('/admin/dashboard', ['component' => 'place', 'method' => 'action', 'arguments' => ['name' => $name]])->assertOk();
    $place('rejected')->assertExactJson(['result' => null, 'outcome' => 'failure', 'message' => 'Order not saved.']);
    $place('timeout')->assertExactJson(['result' => null, 'outcome' => 'unknown', 'message' => 'Order saved. Receipt delivery unknown.']);
    $place('refused')->assertExactJson(['result' => null, 'outcome' => 'partialSuccess', 'message' => 'Order saved. Receipt not sent.']);
    $place('rollback')->assertExactJson(['result' => null, 'outcome' => 'halt']);
    DB::beginTransaction();
    $place('pending')->assertJsonPath('outcome', 'unknown')->assertJsonMissing(['message' => 'Order saved. Receipt not sent.']);
    $place('timeout')->assertJsonPath('outcome', 'unknown')->assertJsonMissing(['message' => 'Order saved. Receipt delivery unknown.']);
    DB::rollBack();
    $place('sent')->assertExactJson(['result' => 'Done', 'replacement' => ['action' => 'review']]);
    expect(DB::table('attempts')->pluck('name')->all())->toBe(['rejected', 'after', 'timeout', 'after', 'refused', 'after', 'sent', 'after']);
});

it('preserves validation exceptions without editable errors after rolling back', function (int $status): void {
    DB::statement('create table orders (name text)');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('order')->schema([
            TextInput::make('email'),
            Action::make('place')->databaseTransaction()->action(static function (Set $set) use ($status): never {
                DB::table('orders')->insert(['name' => 'Ada']);
                $set('email', 'discarded@example.org');

                throw ValidationException::withMessages($status === 422 ? [] : ['email' => 'Conflict.'])->status($status);
            }),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', ['component' => 'order.place', 'method' => 'action', 'state' => ['email' => 'ada@example.org']])
        ->assertStatus($status)->assertJsonMissingPath('state')->assertJsonMissingPath('result');
    expect(DB::table('orders')->count())->toBe(0);
})->with([422, 409]);

it('does not invite a second save when a commit callback rejects input', function (bool $editor, bool $partial): void {
    DB::statement('create table orders (name text)');
    $place = Action::make('place')->databaseTransaction()
        ->action(static function (): void {
            DB::table('orders')->insert(['name' => 'Ada']);
            DB::afterCommit(static function (): never {
                throw ValidationException::withMessages(['email' => 'Invalid recipient.']);
            });
        });

    if ($partial) {
        $place->after(static function (Action $action): void {
            $action->partialSuccess('Order saved. Receipt not sent.');
        });
    }

    if ($editor) {
        $place->schema([TextInput::make('email')]);
    }

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('order')->schema([TextInput::make('email'), $place]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'order.place', 'method' => $editor ? 'applySurface' : 'action', 'state' => ['email' => 'ada@example.org'],
        'arguments' => $editor ? ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['email' => 'ada@example.org'], 'arguments' => (object) [],
        ]] : (object) [],
    ])->assertOk()->assertJsonPath($editor ? 'result.outcome' : 'outcome', 'unknown')
        ->assertJsonMissingPath('errors')->assertJsonMissingPath('result.errors')->assertDontSee('Invalid recipient.');
    expect(DB::table('orders')->count())->toBe(1);
})->with([false, true])->with([false, true]);

it('does not turn a completed write into a validation rejection when a later form hook fails', function (string $outcome): void {
    DB::statement('create table orders (name text)');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('order')->schema([
            TextInput::make('email'),
            Action::make('place')->databaseTransaction()->action(static function (Action $action) use ($outcome): void {
                DB::table('orders')->insert(['name' => 'Ada']);

                if ($outcome === 'partialSuccess') {
                    $action->partialSuccess('Order saved. Receipt not sent.');
                } elseif ($outcome === 'success') {
                    $action->success();
                }
            }),
        ])->afterStateUpdated(static fn (): never => throw ValidationException::withMessages(['email' => 'Invalid recipient.'])),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'order.place', 'method' => 'action', 'state' => ['email' => 'ada@example.org'], 'updated' => ['email'],
    ])->assertOk()->assertExactJson($outcome === 'partialSuccess'
        ? ['result' => null, 'outcome' => 'partialSuccess', 'message' => 'Order saved. Receipt not sent.']
        : ['result' => null, 'outcome' => 'unknown', 'message' => 'Check the result before continuing.']);
    expect(DB::table('orders')->count())->toBe(1);
})->with(['implicit', 'success', 'partialSuccess']);

it('reserves the primary footer key even after removing the submit action', function (): void {
    $modal = Modal::make()->submitAction(false)
        ->extraFooterActions([Action::make('submit')->submit()->resetFormAfterSubmit()]);

    expect(fn () => Schema::validate([Action::make('edit')->submit()->modal($modal)]))
        ->toThrow(LogicException::class, 'reserves the `submit` key');
});

function refreshableActionForm(): Form
{
    return Form::make('editor')
        ->subject(static fn (): stdClass => (object) ['title' => 'Original'])
        ->subjectKey('articles.7')
        ->fillUsing(static fn (stdClass $subject): array => ['title' => $subject->title])
        ->protectAgainstConflicts()
        ->schema([TextInput::make('title')])
        ->submitUsing(static fn (): never => throw new RuntimeException('Unexpected submission'));
}

it('checks fixed `saveFormComponentOnly()` targets without evaluating dynamic schemas', function (): void {
    $save = Action::make('save')->saveFormComponentOnly('details.title');
    expect(static fn () => Schema::validate([Form::make('editor')->schema([$save])]))
        ->toThrow(LogicException::class, 'editor.details.title');

    Schema::validate([Form::make('editor')->schema([
        $save,
        Section::make()->key('details')->schema(static fn (): never => throw new RuntimeException('Resolved during registration')),
    ])]);
    Schema::validate([Form::make('editor')->schema([$save->submit()])]);
});

it('keeps `refreshForm()` independent of handler order and only exposes the configured handler', function (): void {
    $events = [];
    $handler = static function () use (&$events): void {
        $events[] = 'handler';
    };
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('publish')->refreshForm('details.editor', only: ['title'])
            ->before(static function () use (&$events): void {
                $events[] = 'before';
            })->action($handler)->after(static function () use (&$events): void {
                $events[] = 'after';
            }),
        Section::make()->key('details')->schema(static fn (): array => [
            refreshableActionForm()->schema([
                TextInput::make('title'),
                ActionGroup::make('tools')->actions(static fn (): array => [
                    Action::make('refresh')->refreshForm('missing', ['title'])->refreshForm()->requiresConfirmation(),
                    Action::make('update')->action($handler)->refreshForm(only: ['title']),
                    Action::make('clear')->refreshForm('missing')->action(null)->submit(),
                ]),
            ]),
        ]),
    ])])->register();

    $schema = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');
    [$refresh, $update, $clear] = $schema[1]['schema'][0]['schema'][1]['schema'];
    expect($schema[0]['props']['refreshForm'])->toBe(['form' => 'details.editor', 'only' => ['title']])
        ->and($clear['props'])->not->toHaveKey('refreshForm')
        ->and($refresh['props']['refreshForm'])->toBe(['form' => true])
        ->and($refresh['props']['action'])->toBeNull()
        ->and($refresh['surfaces']['modal']['action'])->toBeTrue()
        ->and($update['props']['refreshForm'])->toBe(['form' => true, 'only' => ['title']])
        ->and($update['props']['action']['writing'])->toBeTrue();

    $this->postJson('/admin/dashboard', ['component' => 'details.editor.tools.refresh', 'method' => 'action'])->assertNotFound();
    $this->postJson('/admin/dashboard', ['component' => 'publish', 'method' => 'action'])->assertOk();
    expect($events)->toBe(['before', 'handler', 'after']);
});

it('resolves `refreshForm()` against the local modal primary and grouped footer bindings', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('editor'),
        Action::make('open')->modal(Modal::make()
            ->schema(static fn (): array => [
                Action::make('refresh')->refreshForm(),
                Section::make()->key('details')->schema([refreshableActionForm()]),
            ])
            ->applyUsing('details.editor', static fn () => null)
            ->footerActions([
                ActionGroup::make('tools')->actions([Action::make('refresh')->refreshForm()]),
                Action::make('reload')->parentForm(false)->refreshForm('details.editor'),
            ])),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'open', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath('result.schema.0.props.refreshForm.form', true)
        ->assertJsonPath('result.schema.1.schema.0.schema.1.schema.0.schema.0.props.refreshForm.form', true)
        ->assertJsonPath('result.schema.2.schema.1.props.refreshForm.form', 'details.editor');
});

it('rejects conflicting operations and invalid or unbound `refreshForm()` targets', function (): void {
    foreach ([
        Action::make('save')->refreshForm()->submit(),
        Action::make('close')->refreshForm()->close(),
        Action::make('visit')->refreshForm()->url('/'),
        Action::make('save')->submit()->refreshForm(),
        Action::make('close')->close()->refreshForm(),
        Action::make('visit')->url('/')->refreshForm(),
    ] as $action) {
        expect(fn () => Schema::validate([$action]))->toThrow(LogicException::class, 'refreshForm() cannot be combined');
    }

    $refresh = Action::make('refresh')->refreshForm();
    expect(fn () => Schema::validate([refreshableActionForm(), $refresh]))->toThrow(LogicException::class, 'refreshForm() requires a local form key')
        ->and(fn () => Schema::validate([Action::make('open')->modal(Modal::make()->schema([refreshableActionForm()])->footerActions([$refresh]))]))
        ->toThrow(LogicException::class, 'refreshForm() requires a local form key')
        ->and(fn () => Schema::validate([Section::make()->key('details')->schema([refreshableActionForm()]), Action::make('reload')->refreshForm('editor')]))
        ->toThrow(LogicException::class, 'refreshForm() must address a local form [editor]')
        ->and(fn () => Schema::validate([Form::make('edit')->schema([$refresh])]))
        ->toThrow(LogicException::class, 'refreshForm() requires `protectAgainstConflicts()`')
        ->and(fn () => Schema::validate([Action::make('refresh')->refreshForm('editor', [''])]))
        ->toThrow(LogicException::class, 'list of non-empty state paths');
});

it('checks dynamic `refreshForm()` targets at resolution without crossing modal boundaries', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        refreshableActionForm(),
        Action::make('open')->modal(Modal::make()->schema(static fn (): array => [
            Form::make('other')->schema([ActionGroup::make('tools')->actions(static fn (): array => [
                Action::make('refresh')->refreshForm('editor'),
            ])]),
        ])),
    ])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/dashboard', [
        'component' => 'open', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ]))->toThrow(LogicException::class, 'refreshForm() must address a local form [editor]');
});

it('rejects `validateParentForm()` without a writing action during configuration', function (): void {
    foreach ([
        Action::make('preview')->validateParentForm()->action(Method::make(static fn (): string => 'Preview')),
        Action::make('save')->submit()->validateParentForm(),
    ] as $action) {
        expect(fn () => Schema::validate([Form::make('settings')->schema([$action])]))
            ->toThrow(LogicException::class, 'validateParentForm() requires a writing action');
    }
});

it('validates the parent without saving and provides earlier drafts to nested actions', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->submitUsing(static fn (): never => throw new RuntimeException('Unexpected save'))->schema([
            TextInput::make('title')->required()->submitUsing(static fn (string $state): string => strtoupper($state)),
            Action::make('preview')->validateParentForm()->action(static fn (array $parentData): array => $parentData),
            Action::make('editor')->validateParentForm()->schema([
                Action::make('inspect')->action(static fn (Context $context): array => $context->getAncestorDrafts()),
            ])->action(static fn (array $parentData): array => $parentData),
        ]),
    ])])->register();

    $preview = fn (string $title) => $this->postJson('/admin/dashboard', ['component' => 'settings.preview', 'method' => 'action', 'state' => ['title' => $title]]);
    $preview('')->assertOk()->assertJsonStructure(['errors' => ['title']])->assertJsonPath('outcome', 'halt');
    $response = $preview('Draft')->assertOk()->assertJsonPath('result.title', 'DRAFT');
    expect($response->getData()->errors)->toEqual((object) []);

    $editor = fn (string $title, bool $apply) => $this->postJson('/admin/dashboard', [
        'component' => 'settings.editor', 'method' => $apply ? 'applySurface' : 'surface', 'state' => ['title' => $title],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => $apply ? 'form' : 'form.inspect', 'method' => $apply ? 'submit' : 'action', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ]);
    $editor('Draft', false)->assertOk()->assertJsonPath('result.result.0.title', 'Draft');
    $editor('', true)->assertOk()->assertJsonStructure(['errors' => ['title']])->assertJsonPath('result.outcome', 'halt');
    $response = $editor('Draft', true)->assertOk()->assertJsonPath('result.result.title', 'DRAFT');
    expect($response->getData()->errors)->toEqual((object) []);
});

it('rejects `submitDirectly()` in fixed and dynamic modal content', function (): void {
    $content = [Section::make()->schema([Form::make('invite')->submitDirectly()])];
    expect(static fn () => Schema::validate([Action::make('open')->modal(Modal::make()->schema($content))]))
        ->toThrow(LogicException::class, 'Only page forms');

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('open')->modal(Modal::make()->schema(static fn (): array => $content)),
    ])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/dashboard', [
        'component' => 'open', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ]))->toThrow(LogicException::class, 'Only page forms');
});

it('can require an enabled owner even to open a read-only modal', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Section::make()->disabled()->schema([
            Action::make('invite')->requiresEnabledOwner()->modal(Modal::make()->schema(['Invite'])),
            Action::make('view')->requiresEnabledOwner()->requiresEnabledOwner(false)->modal(Modal::make()->schema(['Details'])),
        ]),
    ])])->register();

    $prepare = fn (string $name) => $this->postJson('/admin/dashboard', [
        'component' => $name, 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ]);
    $prepare('invite')->assertNotFound();
    $prepare('view')->assertOk();
});

it('checks fixed footer form targets without evaluating dynamic schemas', function (): void {
    $review = Action::make('review')->validateParentForm()->action(static fn (): bool => true);
    $editor = Action::make('edit')->schema([TextInput::make('title')])->action(static fn (): bool => true);
    expect(fn () => Schema::validate([$editor->modal(Modal::make()->extraFooterActions([(clone $review)->parentForm('missing')]))]))
        ->toThrow(LogicException::class, 'parentForm() must address a local form [missing]');
    expect(fn () => Schema::validate([$editor->modal(Modal::make()->extraFooterActions([ActionGroup::make('tools')->parentForm(false)->actions([$review])]))]))
        ->toThrow(LogicException::class, 'validateParentForm() requires a writing action inside a form');
    expect(fn () => Schema::validate([$editor->modal(Modal::make()->footerActions([Section::make('Tools')->slot('header', [$review])]))]))
        ->toThrow(LogicException::class, 'validateParentForm() requires a writing action inside a form');

    Schema::validate([Action::make('edit')->modal(Modal::make()->schema([
        Section::make('Details')->key('details')->schema(static fn (): never => throw new RuntimeException('Unexpected evaluation')),
    ])->footerActions([$review->parentForm('details.editor')]))]);
});

it('reads the group subject and enclosing state in a grouped action', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            Section::make('Details')->statePath('details')->schema([
                TextInput::make('title'),
                ActionGroup::make('tools')->subject(['name' => 'Team'])->actions([
                    Action::make('review')->action(static fn (array $subject, Get $get): array => [$subject['name'], $get('title')]),
                ]),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.tools.review', 'method' => 'action', 'state' => ['details.title' => 'Draft'],
    ])->assertOk()->assertJsonPath('result', ['Team', 'Draft']);
});

it('rejects a replacement writer when a pending field hook changes the validation requirement', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('title')->required()->afterStateUpdated(static fn (Context $context) => $context->set('mode', 'other')),
            TextInput::make('mode'),
            ActionGroup::make('tools')->actions(static fn (Get $get): array => [
                Action::make('review')->validateParentForm($get('mode') !== 'other')->action(static fn (): never => throw new RuntimeException('Unexpected execution')),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.tools.review', 'method' => 'action', 'state' => ['title' => '', 'mode' => 'review'], 'updated' => ['title'], 'old' => ['title' => 'Draft'],
    ])->assertNotFound();
});

it('bubbles a pending change once before a validating action writes in the same section', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('mode'),
            Section::make('Editor')->schema(static fn (Get $get): array => [
                ...($get('mode') === 'compact' ? [] : [Section::make('Options')
                    ->afterStateUpdated(static fn (Context $context) => $context->set('mode', 'compact'))
                    ->schema([TextInput::make('option')])]),
                Section::make('Details')->afterStateUpdated(static fn (Context $context) => $context->set('title', $context->getString('title') . '!'))->schema([
                    TextInput::make('title')->required(),
                    Action::make('review')->validateParentForm()->action(static function (Context $context, array $parentData): string {
                        $context->set('title', 'Reviewed');

                        return $parentData['title'];
                    }),
                ]),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.review', 'method' => 'action', 'state' => ['option' => 'New', 'title' => 'Edited'], 'updated' => ['option', 'title'], 'old' => ['option' => 'Old', 'title' => 'Draft'],
    ])->assertOk()->assertJsonPath('result', 'Edited!')->assertJsonPath('state.title', 'Reviewed');
});

it('resolves dependent defaults when an action changes a select mode', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->subject(['multiple' => false])->schema([
            TextInput::make('mode')->afterStateUpdated(static fn (Set $set) => $set('mode', 'one')),
            Section::make('Options')->schema(static fn (Get $get): array => $get('mode') === 'none' ? [] : [
                Select::make('choice')->options(['a' => 'A'])->default('a')
                    ->multiple(static fn (Get $get, array $subject): bool => $get('mode') === 'many' || $subject['multiple']),
            ]),
            Section::make('Details')->schema(static fn (Get $get): array => $get('choice') === ['a']
                ? [TextInput::make('company')->required()->default('Acme')]
                : []),
            Action::make('direct')->action(static function (Get $get, Set $set): string {
                $set('mode', 'many');

                return $get('choice');
            }),
            Action::make('expand')->validateParentForm()->action(static function (Set $set, array $parentData): string {
                $set('mode', 'many');

                return $parentData['choice'];
            }),
            Action::make('replace')->validateParentForm()->action(static function (Context $context, array $parentData): string {
                $context->replaceSubject(['multiple' => true]);

                return $parentData['choice'];
            }),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.expand', 'method' => 'action', 'state' => ['mode' => 'none'], 'updated' => ['mode'],
    ])->assertOk()->assertJsonPath('result', 'a')->assertJsonPath('state.choice', ['a'])->assertJsonPath('state.company', 'Acme');

    foreach (['expand', 'replace', 'direct'] as $action) {
        $this->postJson('/admin/dashboard', [
            'component' => "settings.{$action}", 'method' => 'action', 'state' => ['mode' => 'one', 'choice' => 'a'],
        ])->assertOk()->assertJsonPath('result', 'a')->assertJsonPath('state.choice', ['a'])->assertJsonPath('state.company', 'Acme');
    }
});

it('copies only static grid placement to the footer and resolves callbacks in the local form', function (): void {
    $calls = 0;
    $review = Action::make('review')->parentForm('editor')->columnSpanFull()->columnOrder(static function (Get $get) use (&$calls): int {
        $calls++;

        return $get('title') === 'Draft' ? -1 : 0;
    });

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()
            ->schema([Form::make('editor')->schema([TextInput::make('title')->default('Draft')])])
            ->footerActions([
                $review,
                (clone $review)->key('hidden')->hidden(),
                Action::make('fixed')->parentForm('editor')->columnSpanFull()->columnStart(1)->columnOrder(0)->gridContainer(),
            ])),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath('result.schema.0.schema.1.schema.0.columnOrder.lg', -1)
        ->assertJsonMissingPath('result.schema.1.schema.0.columnOrder')
        ->assertJsonMissingPath('result.schema.1.schema.0.columnSpan')
        ->assertJsonMissingPath('result.schema.1.schema.1.columnOrder')
        ->assertJsonPath('result.schema.1.schema.2.columnSpan.default', 'full')
        ->assertJsonPath('result.schema.1.schema.2.columnStart.lg', 1)
        ->assertJsonPath('result.schema.1.schema.2.columnOrder.lg', 0)
        ->assertJsonPath('result.schema.1.schema.2.gridContainer', true);

    expect($calls)->toBe(1);
});

it('binds footer groups to the selected local form without changing other mounts of the same form', function (): void {
    $editor = Form::make('editor')->schema([
        TextInput::make('title')->required()->submitUsing(static fn (string $state): string => strtoupper($state)),
    ])->submitUsing(static fn (): never => throw new RuntimeException('Unexpected save'));
    $tools = ActionGroup::make('tools')->parentForm(false)->parentForm('details.editor')
        ->disabled(Expression::state('title')->is('Locked'))
        ->actions(static fn (): array => [
            Action::make('rename')->validateParentForm()->schema([TextInput::make('title')->required()])
                ->action(static function (Get $get, Set $set, array $parentData, array $data): array {
                    $before = $get('title');
                    $set('title', $data['title']);

                    return [$before, $parentData['title'], $data['title']];
                }),
        ]);
    $body = [Form::make('other'), Section::make('Details')->key('details')->schema([$editor])];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()
            ->schema(static fn (): array => $body)
            ->applyUsing('other', static fn (): never => throw new RuntimeException('Unexpected apply'))
            ->extraFooterActions([$tools])),
        Action::make('plain')->modal(Modal::make()->schema($body)),
    ])])->register();

    $call = fn (string $owner, string $title) => $this->postJson('/admin/dashboard', [
        'component' => $owner, 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'details.editor.modalFooter.tools.rename', 'method' => 'applySurface', 'state' => ['title' => $title],
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Updated'], 'arguments' => (object) [],
            ]],
        ]],
    ]);
    $call('edit', 'Draft')->assertOk()->assertJsonPath('result.result.result', ['Draft', 'DRAFT', 'Updated'])->assertJsonPath('result.state.title', 'Updated');
    $call('edit', 'Locked')->assertForbidden();
    $call('plain', 'Draft')->assertNotFound();
});
