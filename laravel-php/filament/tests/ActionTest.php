<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schema\Components\Action;
use Filament\Schema\Components\ActionGroup;
use Filament\Schema\Components\Text;
use Filament\Schema\Method;
use Filament\Schema\Modal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

it('renders nested action groups and keeps submitter defaults separate from opening arguments', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        ActionGroup::make('tools')->color('primary')->schema([
            ActionGroup::make('more')->buttonGroup()->schema(static fn (): array => [
                Action::make('invite')->arguments(['source' => 'teams'])->openFromUrl()
                    ->icon('plus')->iconPosition('after')->size('sm')->outlined()->labeledFrom('md')
                    ->badge(static fn (): string => 'New')->tooltip('Add member')->keyBindings(['ctrl+i'])
                    ->extraAttributes(['data-testid' => 'invite'])->successNotificationTitle('Prepared')
                    ->failureNotificationTitle('Failed')->successRedirectUrl('/')->dispatch('prepared')
                    ->schema([TextInput::make('email')])->action(static fn (array $arguments): array => $arguments)
                    ->modal(Modal::make()->width('lg')->alignment('center')->slideOverPosition('start')
                        ->stickyFooter()->stickyHeader()->closeByClickingAway(false)->closeByEscaping(false)
                        ->autofocus(false)->icon('plus')->eyebrow('Team access')->closeButton()
                        ->extraFooterActions([Action::make('another')->submit()->arguments(['another' => true])->createAnother([])])),
            ]),
            Action::make('guide')->url('/')->openUrlInNewTab()->postToUrl()->badge('Old')->badge(null),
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
            'arguments' => ['source' => 'teams'], 'openFromUrl' => true, 'iconPosition' => 'after', 'size' => 'sm',
            'outlined' => true, 'labeledFrom' => 'md', 'badge' => 'New', 'tooltip' => 'Add member', 'keyBindings' => ['ctrl+i'],
            'extraAttributes' => ['data-testid' => 'invite'], 'successNotificationTitle' => 'Prepared',
            'failureNotificationTitle' => 'Failed', 'successRedirectUrl' => '/', 'dispatch' => 'prepared',
        ])->and($invite['surfaces']['modal']['props'])->toMatchArray([
            'width' => 'lg', 'alignment' => 'center', 'slideOverPosition' => 'start', 'stickyHeader' => true, 'stickyFooter' => true,
            'closeByClickingAway' => false, 'closeByEscaping' => false, 'autofocus' => false, 'icon' => 'plus', 'eyebrow' => 'Team access', 'closeButton' => true,
        ]);

    $this->postJson('/admin/dashboard', [
        'component' => 'tools.more.invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath('result.schema.1.schema.1.props.createAnother', [])
        ->assertJsonPath('result.schema.1.schema.1.props.arguments', ['another' => true]);
});

it('rejects non-action children in static and resolved groups', function (): void {
    $group = ActionGroup::make('tools');
    expect(fn () => Schema::validate([$group->schema([Text::make('Content')])]))->toThrow(LogicException::class, 'only contain actions')
        ->and(fn () => Schema::render([$group->schema(static fn (): array => [Text::make('Content')])], new Context(request())))->toThrow(LogicException::class, 'only contain actions');
});

it('authorizes actions even with browser visibility and checks access again before mounting', function (): void {
    Gate::define('invite', static fn (?object $user): bool => false);
    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        Action::make('invite')->authorize('invite')->hidden(Expression::state('name')->is('Hidden'))
            ->schema(static fn (): never => throw new RuntimeException('Unexpected preparation')),
        Action::make('send')->authorize(static fn (): bool => false)->action(static fn (): never => throw new RuntimeException('Unexpected execution')),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.hidden', true)
        ->assertJsonMissingPath('props.page.schema.0.surfaces');
    $this->postJson('/admin/dashboard', ['component' => 'invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertNotFound();
    $this->postJson('/admin/dashboard', ['component' => 'send', 'method' => 'action'])->assertNotFound();
});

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

    Panel::make('admin')->pages([Page::make('dashboard')->schema([$action])])->register();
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

it('stops direct and validated actions without publishing draft changes and rolls back only on request', function (bool $editor, bool $rollBack): void {
    DB::statement('create table events (name text)');
    $action = Action::make('invite')->databaseTransaction()->action(static function (Action $action, Set $set) use ($rollBack): void {
        DB::table('events')->insert(['name' => 'started']);
        $set('title', 'Discarded');

        if ($rollBack) {
            $action->halt(true);
        }

        $action->cancel();
    })->after(static fn (): never => throw new RuntimeException('Unexpected after hook'));

    if ($editor) {
        $action->schema([TextInput::make('email')]);
    }

    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        Form::make('settings')->schema([TextInput::make('title'), $action]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.invite', 'method' => $editor ? 'applySurface' : 'action', 'state' => ['title' => 'Draft'],
        'arguments' => $editor ? ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['email' => 'member@example.com'], 'arguments' => (object) [],
        ]] : (object) [],
    ])->assertOk()->assertJsonPath($editor ? 'result.outcome' : 'outcome', $rollBack ? 'halt' : 'cancel')
        ->assertJsonMissingPath('state.title')->assertJsonMissingPath('result.submitted')->assertJsonMissingPath('result.completion');
    expect(DB::table('events')->count())->toBe($rollBack ? 0 : 1);
})->with([true, false])->with([true, false]);

it('reserves the primary footer key even after removing the submit action', function (): void {
    $modal = Modal::make()->submitActionUsing(static fn (): false => false)
        ->extraFooterActions([Action::make('submit')->submit()->createAnother()]);

    expect(fn () => Schema::validate([Action::make('edit')->submit()->modal($modal)]))
        ->toThrow(LogicException::class, 'reserves the `submit` key');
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
    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        Form::make('settings')->submitUsing(static fn (): never => throw new RuntimeException('Unexpected save'))->schema([
            TextInput::make('title')->required()->submitUsing(static fn (string $value): string => strtoupper($value)),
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
