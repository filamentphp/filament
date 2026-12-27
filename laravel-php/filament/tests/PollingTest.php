<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Upload;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;

it('refreshes a read-only branch using the current draft without running form hooks or saving', function (): void {
    $writes = 0;
    Panel::make('admin')->pages([Page::make('sales')->content([
        Form::make('filters')->schema([
            TextInput::make('period')->default('month')->afterStateUpdated(static function () use (&$writes): void {
                $writes++;
            }),
            Section::make('Sales')->key('sales')->poll('10s')->schema([
                Text::make(static fn (Context $context): string => $context->getString('period')),
            ]),
        ])->submitUsing(static function () use (&$writes): void {
            $writes++;
        }),
    ])])->register();

    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.schema.1.pollingInterval', 10000);
    $this->postJson('/admin/sales', [
        'component' => 'filters.sales', 'method' => 'filament:refresh',
        'state' => ['period' => 'year'], 'updated' => ['period'], 'old' => ['period' => 'month'],
    ])->assertOk()->assertJsonPath('result.schema.0.props.content', 'year')->assertJsonMissingPath('state');
    expect($writes)->toBe(0);
});

it('rechecks visibility and polling configuration without a subject or broadcaster', function (): void {
    $settings = (object) ['allowed' => true, 'interval' => '250ms'];
    Panel::make('admin')->pages([Page::make('sales')->content([
        Text::make('Revenue')->key('total')->hidden(static fn (): bool => ! $settings->allowed)
            ->poll(static fn (): ?string => $settings->interval),
        Text::make('Static')->key('static')->poll('1m')->poll(null),
    ])])->register();
    $read = ['component' => 'total', 'method' => 'filament:refresh'];

    $this->postJson('/admin/sales', $read)->assertOk()->assertJsonPath('result.pollingInterval', 250);
    $this->postJson('/admin/sales', [...$read, 'component' => 'static'])->assertNotFound();
    $settings->allowed = false;
    $this->postJson('/admin/sales', $read)->assertNotFound();
    $settings->allowed = true;
    $settings->interval = null;
    $this->postJson('/admin/sales', $read)->assertOk()->assertJsonPath('result.props.content', 'Revenue')->assertJsonMissingPath('result.pollingInterval');
});

it('rejects unsupported polling targets', function (Closure $component): void {
    expect(static fn () => Panel::make('admin')->pages([
        Page::make('sales')->content([$component()]),
    ])->register())->toThrow(LogicException::class);
})->with([
    'unkeyed target' => [static fn (): Component => Text::make('Unkeyed')->poll('1s')],
    'editable descendant' => [static fn (): Component => Section::make('Editor')->key('editor')->poll('1s')->schema([TextInput::make('title')])],
    'direct form' => [static fn (): Component => Form::make('editor')->submitDirectly()->schema([Text::make('Preview')->key('preview')->poll('1s')])],
    'individual display item' => [static fn (): Component => RepeatableEntry::make('items')->schema([Text::make('Preview')->key('preview')->poll('1s')])],
]);

it('validates fixed `poll()` intervals at registration', function (string $interval, ?int $milliseconds): void {
    $register = static fn () => Panel::make('admin')->pages([Page::make('sales')->content([
        Text::make('Revenue')->key('total')->poll($interval),
    ])])->register();

    if ($milliseconds === null) {
        expect($register)->toThrow(LogicException::class);

        return;
    }

    $register();
    $this->get('/admin/sales', ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.page.schema.0.pollingInterval', $milliseconds);
})->with([
    ['1ms', 1], ['2147483647ms', 2147483647], ['1m', 60000],
    ['0ms', null], ['2147483648ms', null], ['0.5s', null], ['10', null],
]);

it('checks read-only restrictions in nested dynamic display projections', function (): void {
    $items = RepeatableEntry::make('items')->state([[]])->schema(static fn (): array => [
        RepeatableEntry::make('nested')->state([[]])->schema(static fn (): array => [
            Text::make('Upload')->upload(Upload::make('documents')),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('sales')->content([
        Section::make('Summary')->key('summary')->poll('1s')->schema([$items]),
    ])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/sales'))->toThrow(LogicException::class, 'read-only');
});

it('rejects polling from a dynamic schema inside a direct-submit form', function (): void {
    Panel::make('admin')->pages([Page::make('sales')->content([
        Form::make('editor')->submitDirectly()->schema([
            Section::make()->schema(static fn (): array => [Text::make('Preview')->key('preview')->poll('1s')]),
        ]),
    ])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/sales'))->toThrow(LogicException::class, 'ordinary form');
});

it('retains polling metadata for locally revealed content but refuses hidden refreshes', function (): void {
    Panel::make('admin')->pages([Page::make('sales')->content([
        Form::make('filters')->schema([
            TextInput::make('period')->default('hidden'),
            Section::make()->hidden(Expression::state('period')->is('hidden'))->schema([
                Text::make('Preview')->key('preview')->poll('1s'),
            ]),
        ]),
        Text::make('Private')->key('private')->poll('1s')->hidden(),
    ])])->register();

    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.pollingInterval', 1000)
        ->assertJsonMissingPath('props.page.schema.1.pollingInterval');
    $this->postJson('/admin/sales', ['component' => 'filters.preview', 'method' => 'filament:refresh', 'state' => ['period' => 'hidden']])->assertNotFound();
    $this->postJson('/admin/sales', ['component' => 'filters.preview', 'method' => 'filament:refresh', 'state' => ['period' => 'shown']])->assertOk();
});

it('refreshes a read-only component in a page-owned modal', function (): void {
    Panel::make('admin')->pages([Page::make('sales')->content([
        Action::make('open')->modal(Modal::make()->schema([
            Text::make('Revenue')->key('total')->poll('1s'),
        ])),
    ])])->register();

    $this->postJson('/admin/sales', [
        'component' => 'open', 'method' => 'readSurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'total', 'method' => 'filament:refresh', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('result.result.props.content', 'Revenue')
        ->assertJsonPath('result.result.pollingInterval', 1000);
});

it('resolves a batch once and keeps failures separate from neighboring results', function (): void {
    $resolutions = 0;
    Panel::make('admin')->pages([Page::make('sales')->content([
        Section::make()->schema(static function () use (&$resolutions): array {
            $resolutions++;

            return [
                Text::make('Revenue')->key('total')->poll('1s'),
                Text::make(static fn (): never => abort(403))->key('denied')->poll('1s'),
                Text::make(static fn (): never => throw new RuntimeException('Service unavailable'))->key('broken')->poll('1s'),
                Text::make('Orders')->key('orders')->poll('1s'),
            ];
        }),
    ])])->register();
    $this->postJson('/admin/sales', [
        'component' => 'total', 'method' => 'filament:refresh',
        'arguments' => ['components' => ['total', 'denied', 'broken', 'orders']],
    ])->assertOk()
        ->assertJsonPath('result.0.component', 'total')->assertJsonPath('result.0.status', 200)->assertJsonPath('result.0.result.props.content', 'Revenue')
        ->assertJsonPath('result.1.component', 'denied')->assertJsonPath('result.1.status', 403)->assertJsonPath('result.1.result', null)
        ->assertJsonPath('result.2.component', 'broken')->assertJsonPath('result.2.status', 500)->assertJsonPath('result.2.result', null)
        ->assertJsonPath('result.3.component', 'orders')->assertJsonPath('result.3.status', 200)->assertJsonPath('result.3.result.props.content', 'Orders');
    expect($resolutions)->toBe(1);
});

it('preserves native reporting when a batch exception renders as an access refusal', function (): void {
    $reports = 0;
    /** @var Handler $handler */
    $handler = app(ExceptionHandler::class);
    $handler->reportable(static function (RuntimeException $exception) use (&$reports): bool {
        $reports++;

        return false;
    });
    $handler->renderable(static fn (RuntimeException $exception) => response()->json(['message' => 'Unavailable'], 403));
    Panel::make('admin')->pages([Page::make('sales')->content([
        Text::make(static fn (): never => throw new RuntimeException('Private failure'))->key('total')->poll('1s'),
        Text::make('Orders')->key('orders')->poll('1s'),
    ])])->register();

    $this->postJson('/admin/sales', ['component' => 'total', 'method' => 'filament:refresh'])->assertForbidden();
    expect($reports)->toBe(1);

    $this->postJson('/admin/sales', [
        'component' => 'total', 'method' => 'filament:refresh', 'arguments' => ['components' => ['total', 'orders']],
    ])->assertOk()->assertJsonPath('result.0.status', 403)->assertJsonPath('result.0.result', null)
        ->assertJsonPath('result.1.result.props.content', 'Orders');
    expect($reports)->toBe(2);
});

it('rejects malformed or unbounded batches before refreshing any target', function (mixed $components): void {
    $reads = 0;
    Panel::make('admin')->pages([Page::make('sales')->content([
        Text::make(static function () use (&$reads): string {
            $reads++;

            return 'Revenue';
        })->key('total')->poll('1s'),
    ])])->register();
    $this->postJson('/admin/sales', [
        'component' => 'total', 'method' => 'filament:refresh', 'arguments' => ['components' => $components],
    ])->assertUnprocessable();
    expect($reads)->toBe(0);
})->with([
    'not a list' => [(object) ['total' => 'total']],
    'empty' => [[]],
    'duplicates' => [['total', 'total']],
    'wrong anchor' => [['other', 'total']],
    'invalid key' => [['total', 1]],
    'oversized key' => [['total', str_repeat('x', 1025)]],
    'too many' => [array_merge(['total'], array_map(static fn (int $index): string => "item{$index}", range(1, 50)))],
]);
