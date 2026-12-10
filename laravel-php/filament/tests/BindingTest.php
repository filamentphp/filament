<?php

use Filament\Laravel\Binding;
use Filament\Laravel\Context;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Repeater;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Method;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Validation\ValidationException;

class BoundArticle
{
    public function __construct(public string $title) {}
}

it('keeps passive binding server-only and isolates overrides and form boundaries', function (): void {
    $binding = Binding::model(BoundArticle::class)->recordUsing(static fn (): BoundArticle => new BoundArticle('Private title'));
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Section::make('Parent')->binding($binding)->schema([
            Text::make(static fn (BoundArticle $record): string => $record->title),
            Section::make('Override')->binding(Binding::model(BoundArticle::class))->schema([
                Text::make(static fn (?BoundArticle $record): string => $record?->title ?? 'No record'),
            ]),
            Section::make('Data')->binding(null)->schema([Text::make(static fn ($model): string => $model ?? 'No model')]),
            Form::make('independent')->schema([TextInput::make('title')->default(static fn ($record): string => $record?->title ?? 'Fresh')]),
        ]),
        Form::make('edit')->binding($binding)->schema([TextInput::make('title')]),
    ])])->register();
    $this->get('/admin/binding', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', 'Private title')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.content', 'No record')
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.props.content', 'No model')
        ->assertJsonPath('props.page.schema.0.schema.3.props.state.title', 'Fresh')
        ->assertJsonPath('props.page.schema.1.props.state.title', '');
});

it('publishes successful replacements but retains input and the original record on handler validation errors', function (): void {
    $binding = Binding::model(BoundArticle::class)->recordUsing(static fn (): BoundArticle => new BoundArticle('Original'));
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Form::make('form')->binding($binding)
            ->fillUsing(static fn (BoundArticle $record): array => ['title' => $record->title])
            ->submitUsing(static function (Context $context, array $data): void {
                $context->rebind(new BoundArticle('Saved: ' . $data['title']));
                if ($data['title'] === 'reject') {
                    throw ValidationException::withMessages(['title' => 'Rejected']);
                }
            })->schema([
                TextInput::make('title')->live(),
                Text::make(static fn (BoundArticle $record): string => $record->title),
            ]),
    ])])->register();
    $this->postJson('/admin/binding', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'New']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Saved: New')->assertJsonPath('submitted.schema.1.props.content', 'Saved: New');
    $this->postJson('/admin/binding', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'reject'], 'updated' => ['title']])
        ->assertOk()->assertJsonPath('errors.title', 'Rejected')->assertJsonMissingPath('submitted')->assertJsonPath('schema.1.props.content', 'Original');
});

it('renders the whole form when a collection method rebinds its record', function (): void {
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Form::make('form')->binding(Binding::model(BoundArticle::class)->recordUsing(static fn (): BoundArticle => new BoundArticle('Original')))->schema([
            Repeater::make('rows')->methods([
                'replace' => Method::write(static fn (Context $context) => $context->rebind(new BoundArticle('Replacement'))),
            ]),
            Text::make(static fn (BoundArticle $record): string => $record->title),
        ]),
    ])])->register();
    $this->postJson('/admin/binding', ['component' => 'form.rows', 'method' => 'replace', 'state' => ['rows' => []]])
        ->assertOk()->assertJsonPath('schema.1.props.content', 'Replacement')->assertJsonMissingPath('nodes');
});

it('resolves and authorizes records on every request before field callbacks', function (): void {
    $allowed = true;
    $fills = 0;
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Form::make('form')->binding(Binding::model(BoundArticle::class)->recordUsing(static function () use (&$allowed): BoundArticle {
            abort_unless($allowed, 404);

            return new BoundArticle('Allowed');
        }))->fillUsing(static function () use (&$fills): array {
            $fills++;

            return [];
        })->schema([TextInput::make('title')]),
    ])])->register();
    $this->get('/admin/binding', ['X-Inertia' => 'true'])->assertOk();
    $allowed = false;
    $this->postJson('/admin/binding', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Forged']])->assertNotFound();
    expect($fills)->toBe(1);
});

it('prevents denied repeater operation guards from publishing record replacements', function (): void {
    $rejections = 0;
    $guard = static function (Context $context) use (&$rejections): bool {
        try {
            $context->rebind(new BoundArticle('Must not be published'));
        } catch (LogicException) {
            $rejections++;
        }

        return false;
    };
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Form::make('form')->binding(Binding::model(BoundArticle::class)->recordUsing(static fn (): BoundArticle => new BoundArticle('Original')))->schema([
            Repeater::make('rows')->addable($guard)->deletable($guard)->schema([TextInput::make('name')]),
            Text::make(static fn (BoundArticle $record): string => $record->title),
        ]),
    ])])->register();

    foreach (['add', 'delete'] as $method) {
        $rejections = 0;
        $this->postJson('/admin/binding', ['component' => 'form.rows', 'method' => $method, 'arguments' => ['item' => 'kept'], 'state' => ['rows' => ['kept'], 'rows.kept.name' => 'Ada']])
            ->assertOk()->assertJsonMissingPath('schema')->assertJsonMissingPath('state');
        expect($rejections)->toBeGreaterThan(0);
    }
});

it('rejects rebinding from reading methods and display callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('binding')->schema([
        Form::make('form')->binding(Binding::model(BoundArticle::class))->schema([
            TextInput::make('title')->methods(['replace' => Method::make(static fn (Context $context) => $context->rebind(new BoundArticle('Forbidden')))]),
        ]),
    ])])->register();
    $this->withoutExceptionHandling()->postJson('/admin/binding', ['component' => 'form.title', 'method' => 'replace', 'state' => (object) []]);
})->throws(LogicException::class, 'Records may only be rebound');
