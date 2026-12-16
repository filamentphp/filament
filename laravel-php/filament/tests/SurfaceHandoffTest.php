<?php

use Filament\Actions\Action;
use Filament\Actions\ActionInterrupted;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

it('publishes draft writes, subject replacements and the final result only after a successful surface handoff', function (bool $reject): void {
    $editor = Form::make('editor')->subject((object) ['name' => 'Draft'])->submitActionLabel(null)->schema([
        TextInput::make('title'),
        Text::make(static fn (stdClass $subject): string => $subject->name),
    ]);

    if (! $reject) {
        $editor->submitUsing(static function (Context $context): string {
            $context->replaceSubject((object) ['name' => 'Submitted']);

            return 'Private result';
        });
    }

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->subject((object) ['name' => 'Original'])->schema([
            TextInput::make('mode')->afterStateUpdated(static fn (Set $set) => $set('title', 'Pending')),
            TextInput::make('title'),
            Text::make(static fn (stdClass $subject): string => $subject->name),
            Action::make('edit')->modal(Modal::make()->schema([$editor])->applyUsing(form: 'editor', callback: static function (Context $context, Get $get, Set $set, array $data, ?string $result) use ($reject): string {
                expect($result)->toBe($reject ? null : 'Private result');
                $set('title', $get('title') . ': ' . $data['title']);
                $context->replaceSubject((object) ['name' => 'Applied']);

                if ($reject) {
                    throw ValidationException::withMessages(['title' => 'Rejected']);
                }

                return 'Accepted';
            })),
        ]),
    ])])->register();

    $response = $this->postJson('/admin/dashboard', [
        'component' => 'settings.edit', 'method' => 'applySurface',
        'state' => ['mode' => 'new', 'title' => 'Original'], 'updated' => ['mode'], 'old' => ['mode' => 'old'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'submit',
            'state' => ['title' => 'Edited'], 'arguments' => (object) [], 'updated' => ['title'],
        ]],
    ])->assertOk();

    if ($reject) {
        $response->assertJsonPath('result.errors.title', 'Rejected')
            ->assertJsonMissingPath('result.submitted')->assertJsonMissingPath('result.completion')->assertJsonMissingPath('result.savedWithoutReload')
            ->assertJsonPath('state.title', 'Pending')->assertJsonPath('schema.2.props.content', 'Original')
            ->assertJsonPath('result.schema.1.props.content', 'Draft')->assertJsonPath('result.result', null);
    } else {
        $response->assertJsonPath('result.result', 'Accepted')
            ->assertJsonPath('state.title', 'Pending: Edited')->assertJsonPath('schema.2.props.content', 'Applied')
            ->assertJsonPath('result.submitted.schema.1.props.content', 'Submitted');
    }
})->with(['accepted' => false, 'rejected' => true]);

it('reports a completed `submitUsing()` only on the nested editor when its handoff fails', function (string $failure): void {
    Exceptions::fake();
    DB::statement('create table sent (title text)');
    $editor = Form::make('editor')->schema([TextInput::make('title')])
        ->submitUsing(static fn (array $data): bool => DB::table('sent')->insert($data));
    $edit = Action::make('edit')->modal(Modal::make()->schema([$editor])->applyUsing('editor', static function (Action $action, Set $set) use ($failure): void {
        match ($failure) {
            'validation' => throw ValidationException::withMessages(['title' => 'Rejected']),
            'halt' => $action->halt(),
            'cancel' => $action->cancel(),
            'exception' => throw new RuntimeException('Handoff failed'),
            'item limit' => $set('members', ['one' => ['name' => 'Ada'], 'two' => ['name' => 'Grace']]),
        };
    }));
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('open')->modal(Modal::make()->schema([
            Form::make('owner')->maxItemsForProcessing(1)->schema([Repeater::make('members')->schema([TextInput::make('name')]), $edit]),
        ])),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'open', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'owner.edit', 'method' => 'applySurface', 'state' => ['members' => []],
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'One'], 'arguments' => (object) [],
            ]],
        ]],
    ])->assertOk()->assertExactJson(['result' => ['result' => ['result' => null, 'savedWithoutReload' => true]]]);
    expect(DB::table('sent')->pluck('title')->all())->toBe(['One']);
    Exceptions::assertReportedCount(1);
    $reported = Exceptions::reported()[0];
    $cause = $reported->getPrevious();

    match ($failure) {
        'validation' => expect($cause)->toBeInstanceOf(ValidationException::class),
        'halt', 'cancel' => expect($cause)->toBeInstanceOf(ActionInterrupted::class)->outcome->toBe($failure),
        'exception' => expect($cause?->getMessage())->toBe('Handoff failed'),
        'item limit' => expect($reported)->toBeInstanceOf(AfterSaveException::class)->and($cause)->toBeNull(),
    };
})->with(['validation', 'halt', 'cancel', 'exception', 'item limit']);

it('keeps a primary editor open when another form submits', function (bool $hasPrimary): void {
    $modal = Modal::make()->schema([
        Form::make('editor')->schema([TextInput::make('title')]),
        Form::make('preferences')->schema([TextInput::make('name')])->submitUsing(static fn (): string => 'Saved'),
    ]);

    if ($hasPrimary) {
        $modal->applyUsing('editor', static fn (): never => throw new RuntimeException('Unexpected handoff'));
    }
    Panel::make('admin')->pages([Page::make('dashboard')->content([Action::make('edit')->modal($modal)])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'edit', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'preferences', 'method' => 'submit', 'state' => ['name' => 'Ada'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('result.result', 'Saved')->assertJsonPath('result.completion.close', ! $hasPrimary);
})->with(['primary editor' => true, 'independent forms' => false]);

it('reports a completed action when its result cannot be encoded without marking validation failures saved', function (): void {
    Exceptions::fake();
    $writes = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('owner')->schema([
            Action::make('rename')->schema([TextInput::make('title')])->action(static function (array $data) use (&$writes): string {
                if ($data['title'] === 'Taken') {
                    throw ValidationException::withMessages(['title' => 'Unavailable']);
                }

                $writes++;

                return "\xFF";
            }),
        ]),
    ])])->register();

    $apply = fn (string $title) => $this->postJson('/admin/dashboard', [
        'component' => 'owner.rename', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['title' => $title], 'arguments' => (object) [],
        ]],
    ])->assertOk();

    $apply('Taken')->assertJsonPath('result.errors.title', 'Unavailable')->assertJsonMissingPath('result.savedWithoutReload');
    $apply('New')->assertExactJson(['result' => ['result' => null, 'savedWithoutReload' => true]]);
    expect($writes)->toBe(1);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getPrevious() instanceof InvalidArgumentException);
});

it('refreshes siblings after applying a surface owned by a collection field', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            Repeater::make('members')->schema([TextInput::make('name')])->surface('edit', Modal::make()
                ->schema([Form::make('editor')->schema([TextInput::make('title')])])
                ->applyUsing('editor', static fn (Set $set, array $data) => $set('title', $data['title']))),
            TextInput::make('title'),
            Text::make(static fn (Get $get): string => $get('title')),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.members', 'method' => 'applySurface', 'state' => ['members' => [], 'title' => 'Original'],
        'arguments' => ['surface' => 'edit', 'key' => 'edit', 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'Edited'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('state.title', 'Edited')->assertJsonPath('schema.2.props.content', 'Edited');
});

it('resolves the same form key and subject callback independently for the owner and mounted surface', function (): void {
    $resolve = static fn (array $arguments): stdClass => (object) ['name' => $arguments['record'] ?? 'Owner'];

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('editor')->subject($resolve)->schema([
            Action::make('edit')->modal(Modal::make()
                ->schema(static fn (stdClass $subject): array => [
                    Form::make('editor')->subject($resolve)->schema([
                        Text::make($subject->name),
                        Text::make(static fn (stdClass $subject): string => $subject->name),
                    ])->submitUsing(static fn (stdClass $subject): string => $subject->name),
                ])
                ->applyUsing('editor', static fn (stdClass $subject, string $result): array => [$subject->name, $result])),
        ]),
    ])])->register();

    $arguments = ['surface' => 'modal', 'mount' => ['record' => 'Mounted']];
    $prepared = $this->postJson('/admin/dashboard', [
        'component' => 'editor.edit', 'method' => 'prepareSurface', 'state' => (object) [], 'arguments' => $arguments,
    ])->assertOk();
    $applied = $this->postJson('/admin/dashboard', [
        'component' => 'editor.edit', 'method' => 'applySurface', 'state' => (object) [],
        'arguments' => [...$arguments, 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ])->assertOk();

    $prepared->assertJsonPath('result.schema.0.schema.0.props.content', 'Owner')
        ->assertJsonPath('result.schema.0.schema.1.props.content', 'Mounted');
    $applied->assertJsonPath('result.result', ['Owner', 'Mounted']);
});
