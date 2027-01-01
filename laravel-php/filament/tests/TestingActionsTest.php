<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Color;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Testing\TestPage;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;

use function Filament\Testing\page;

it('asserts fallback notifications in the language of the rendered page', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->headerActions([
        Action::make('archive')->action(static fn (Action $action) => $action->failure('')),
    ])])->register();
    app()->setLocale('ar');
    $page = page($this, '/admin/projects');
    app()->setLocale('en');

    $page->callAction('archive')->assertNotified('فشل الإجراء.');
});

it('tests a dialog through the page as the current user, including validation and the reported outcome', function (array $case): void {
    $archived = [];
    Panel::make('admin')->pages([Page::make('projects')->headerActions([
        Action::make('archive')->authorize(static fn (Request $request): bool => $request->user()->manager)
            ->arguments(['source' => 'default'])
            ->schema([TextInput::make('reason')->required()])
            ->fillForm(static fn (array $arguments): array => ['reason' => $arguments['source']])
            ->action(static function (Action $action, array $data, array $arguments, Request $request) use (&$archived): bool {
                if ($data['reason'] === 'Review') {
                    $action->failure('Review the project first');
                    $action->halt();
                }

                match ($data['reason']) {
                    'Locked' => $action->failure('Project locked'),
                    'Offline' => $action->partialSuccess('Archived without email'),
                    'Timeout' => $action->unknown('Check the archive'),
                    'Failed without a message' => $action->failure(''),
                    'Partial without a message' => $action->partialSuccess(''),
                    'Unknown without a message' => $action->unknown(''),
                    default => $archived[] = [$data['reason'], $arguments['source'], $request->query('project')],
                };

                return false;
            })
            ->successNotificationTitle('Project archived')->successRedirectUrl(url('/admin')),
    ])])->register();

    $archive = TestAction::make('archive')->arguments(['source' => 'header']);
    $page = page($this->actingAs(new GenericUser(['id' => 1, 'manager' => true])), '/admin/projects?project=7')
        ->assertActionVisible('archive')->mountAction($archive)->assertActionMounted($archive)
        ->assertSchemaStateSet(['reason' => 'header'])->fillForm(['reason' => ''])->callMountedAction()
        ->assertHasActionErrors(['reason' => 'The reason field is required.'])->assertHasFormErrors(['reason'])->assertNotNotified();
    expect(fn (): TestPage => $page->assertActionHalted('archive'))->toThrow(AssertionFailedError::class);
    expect(fn (): TestPage => $page->assertActionOutcome('success'))->toThrow(AssertionFailedError::class);
    $page->fillForm(['reason' => $case['reason']])->callMountedAction()->assertHasNoActionErrors()->assertActionOutcome($case['outcome']);

    if (isset($case['notification'])) {
        $page->assertNotified($case['notification']);
    } else {
        $page->assertActionHalted('archive')->assertNotNotified();
    }

    if ($case['outcome'] === 'success') {
        $page->assertActionNotMounted()->assertRedirect('/admin')->assertNotified(Notification::make()->title('Project archived')->success());
        expect($archived)->toBe([['Complete', 'header', '7']]);
    } else {
        $page->assertActionMounted('archive')->assertNotNotified('Project archived');
        expect($archived)->toBeEmpty();
    }

    if (in_array($case['outcome'], ['partialSuccess', 'unknown'], true)) {
        expect(fn (): TestPage => $page->callMountedAction())->toThrow(AssertionFailedError::class, 'Reload the page');
    }

    $pending = page($this, '/admin/projects')->mountAction($archive)->fillForm(['reason' => 'Complete']);
    $this->actingAs(new GenericUser(['id' => 2, 'manager' => false]));
    $pending->callMountedAction()->response->assertNotFound();
    page($this, '/admin/projects')->assertActionHidden('archive')
        ->callAction('archive', data: ['reason' => 'Complete'])->response->assertNotFound();
})->with(static fn (): array => array_map(static fn (array $case): array => [$case], json_decode(file_get_contents(__DIR__ . '/../../../conformance/testing-actions.json'), true, flags: JSON_THROW_ON_ERROR)));

it('targets a section and its nested dialog without losing the parent draft', function (): void {
    $rename = Action::make('rename')->schema([
        TextInput::make('name')->live()->afterStateUpdated(static fn (Set $set, string $state) => $set('copy', strtoupper($state))),
        TextInput::make('copy'),
    ])->action(static fn (Set $set, array $data, array $arguments) => $set('title', $arguments['prefix'] . $data['copy']));
    Panel::make('admin')->pages([Page::make('projects')->content([
        Action::make('edit')->url('/projects'),
        Form::make('project')->schema([
            TextInput::make('title')->required(),
            Section::make('Details')->key('details.settings')->schema([
                Action::make('edit')->validateParentForm()->modal(Modal::make()->lazy(false))->fillForm(['title' => Expression::state('title')])
                    ->schema([TextInput::make('title'), $rename])
                    ->action(static fn (Set $set, array $data) => $set('title', $data['title'])),
            ]),
        ]),
        Form::make('project.details')->schema([TextInput::make('title')->default('Unrelated')]),
    ])])->register();
    $edit = TestAction::make('edit')->schemaComponent('details.settings');
    $child = TestAction::make('rename')->arguments(['prefix' => 'New ']);
    page($this, '/admin/projects')
        ->assertActionExists([$edit, $child])->assertActionNotMounted()
        ->assertActionExists(['name' => 'edit', 'context' => ['schemaComponent' => 'project.details.settings']])
        ->fillForm(['title' => 'Draft'], 'project')
        ->callAction([$edit, $child], data: ['name' => 'title'])->assertActionOutcome('success')
        ->assertActionMounted($edit)->assertSchemaStateSet(['title' => 'New TITLE'])
        ->callMountedAction()->assertActionNotMounted()->assertSchemaStateSet(['title' => 'New TITLE'], 'project')
        ->assertSchemaStateSet(['title' => 'Unrelated'], 'project.details');
});

it('uses rendered button properties, sends real requests for refusals and ignores outcome-like return values', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        ActionGroup::make('links')->actions([Action::make('project.open')->label('Open project')->icon('heroicon-eye')->color(Color::Primary)->url('/projects/7', true)]),
        Action::make('hidden')->hidden()->action(static fn (): never => throw new RuntimeException),
        Action::make('locked')->disabled()->action(static fn (): never => throw new RuntimeException),
        Action::make('send')->requiresConfirmation()->action(static function (array $arguments): array {
            Notification::make()->title($arguments['title'])->info()->send();

            return ['outcome' => 'failure'];
        }),
    ])])->register();

    page($this, '/admin/projects')->assertActionExists('project.open', static fn (array $props): bool => $props['label'] === 'Open project')
        ->assertActionDoesNotExist('missing')->assertActionHasLabel('project.open', 'Open project')
        ->assertActionHasIcon('project.open', 'heroicon-eye')->assertActionHasColor('project.open', Color::Primary)
        ->assertActionHasUrl('project.open', '/projects/7')->assertActionShouldOpenUrlInNewTab('project.open')
        ->assertActionEnabled('send')->callAction('send', arguments: ['title' => 'Sent'])
        ->assertActionOutcome('success')->assertNotified(Notification::make()->title('Sent')->info())
        ->assertActionHidden('hidden')->callAction('hidden')->response->assertNotFound();
    page($this, '/admin/projects')->assertActionDisabled('locked')->callAction('locked')->response->assertForbidden();
});

it('follows a replacement dialog and cancels only the named parent', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Action::make('edit')->schema([
            Action::make('invite')->requiresConfirmation()->action(static function (Action $action, array $arguments): void {
                $action->replace('review', ['id' => $arguments['id']]);
            }),
            Action::make('review')->hiddenTrigger()->schema([
                Action::make('done')->cancelParentActions('review')->action(static fn (): null => null),
            ])->action(static fn (): null => null),
        ])->action(static fn (): null => null),
    ])])->register();

    page($this, '/admin/projects')
        ->callAction(['edit', 'invite'], arguments: ['invite' => ['id' => 42]])
        ->assertActionMounted('review')
        ->assertActionNotMounted(['other', 'review'])
        ->assertActionMounted(['edit', TestAction::make('review')->arguments(static fn (array $arguments): bool => $arguments['id'] === 42)])
        ->assertActionNotMounted(['edit', TestAction::make('review')->arguments(['id' => '42'])])
        ->callAction('done')
        ->assertActionMounted('edit')
        ->unmountAction()
        ->assertActionNotMounted();
});

it('submits only the form targeted by a header or dialog button', function (): void {
    $submissions = collect();
    $form = static fn (string $key): Form => Form::make($key)->schema([TextInput::make('title')->required()])
        ->submitUsing(static function (array $data, array $arguments) use ($submissions, $key): void {
            $submissions[] = [$key, $data['title'], $arguments['source']];
        });

    Panel::make('admin')->pages([Page::make('projects')
        ->headerActions([Action::make('publish')->submit('project')->arguments(['source' => 'header'])])
        ->content([
            $form('project')->failureNotificationTitle('Check the title'),
            Action::make('edit')->modal(Modal::make()
                ->schema([$form('editor')->failureNotificationTitle('Check the draft'), $form('previewForm')])
                ->applyUsing('editor', static fn (): never => throw new RuntimeException('Unexpected save'))
                ->extraFooterActions([Action::make('preview')->requiresConfirmation()->submit('previewForm')->arguments(['source' => 'footer'])])),
        ])])->register();

    page($this, '/admin/projects')
        ->callAction('publish')
        ->assertHasActionErrors(['title'])
        ->assertNotified('Check the title')
        ->fillForm(['title' => 'Project'])
        ->callAction('publish')
        ->assertNotified('Saved')
        ->assertNotNotified('Check the title')
        ->mountAction('edit')
        ->fillForm(['title' => 'Draft'], 'previewForm')
        ->callAction('preview')
        ->assertActionMounted('edit')
        ->assertHasNoFormErrors(form: 'previewForm')
        ->callMountedAction()
        ->assertHasActionErrors(['title'])
        ->assertNotified('Check the draft');

    expect($submissions->all())->toBe([['project', 'Project', 'header'], ['previewForm', 'Draft', 'footer']]);
});

it('checks repeater errors by position in the form that owns the errors', function (): void {
    Panel::make('admin')->pages([Page::make('projects')
        ->headerActions([Action::make('publish')->submit('project')])
        ->content([
            Form::make('project')->schema([
                Repeater::make('members')->defaultItems(2)->schema([TextInput::make('name')->required()]),
                Action::make('invite')->requiresConfirmation()->action(static fn (): never => throw ValidationException::withMessages(['members.1.name' => 'Invalid recipient.'])),
            ]),
        ])])->register();

    $page = page($this, '/admin/projects')->removeRepeaterItem('members', 0)->callAction('publish');
    $page->assertHasActionErrors(['members.0.name']);
    expect(fn (): TestPage => $page->assertHasNoActionErrors(['members.0.name']))->toThrow(AssertionFailedError::class);
    $page->callAction('invite')->assertHasActionErrors(['members.0.name' => 'Invalid recipient.']);
});
