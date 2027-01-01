<?php

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Route;

it('sends buttons that open URLs, dispatch events and run page actions', function (): void {
    Route::middleware('web')->get('/ship', static function () {
        Notification::make()
            ->title('Order shipped')
            ->actions([
                Action::make('view')
                    ->button()
                    ->url('/admin/orders/5', shouldOpenInNewTab: true)
                    ->markAsRead(),
                Action::make('unship')
                    ->color('gray')
                    ->page('/admin/orders/5')
                    ->close(),
                Action::make('track')
                    ->close()
                    ->dispatch('trackOrder', ['order' => 5]),
                Action::make('secret')
                    ->url('/admin/secret')
                    ->hidden(),
                Action::make('audit')
                    ->url('/admin/audit')
                    ->authorize(false),
            ])
            ->send();

        return redirect('/admin/reports');
    });
    Panel::make('admin')->pages([Page::make('reports')])->register();

    $this->get('/ship');
    $this->get('/admin/reports', ['X-Inertia' => 'true'])
        ->assertJsonPath('flash.filamentNotifications.0.actions', [
            ['name' => 'view', 'label' => 'View', 'disabled' => false, 'trigger' => 'button', 'size' => 'sm', 'url' => '/admin/orders/5', 'markAsRead' => true, 'openUrlInNewTab' => true],
            ['name' => 'unship', 'label' => 'Unship', 'color' => 'gray', 'disabled' => false, 'trigger' => 'link', 'size' => 'sm', 'page' => ['url' => '/admin/orders/5', 'action' => 'unship'], 'close' => true],
            ['name' => 'track', 'label' => 'Track', 'disabled' => false, 'trigger' => 'link', 'size' => 'sm', 'dispatch' => ['event' => 'trackOrder', 'data' => ['order' => 5]], 'close' => true],
        ]);
});

it('stores the same buttons with database notifications', function (): void {
    Panel::make('admin')->pages([Page::make('reports')])->register();

    $content = Notification::make()
        ->title('New order')
        ->actions(static fn (): array => [Action::make('view')->url('/admin/orders/5')])
        ->getDatabaseMessage(panel: 'admin')['content'];

    expect($content['actions'])->toBe([
        ['name' => 'view', 'label' => 'View', 'disabled' => false, 'trigger' => 'link', 'size' => 'sm', 'url' => '/admin/orders/5'],
    ]);
});

it('refuses buttons that would carry code or open a modal', function (Action $action, string $message): void {
    expect(fn (): array => Notification::make()->title('Saved')->actions([$action])->toArray())
        ->toThrow(LogicException::class, $message);
})->with([
    'an inline handler' => [fn (): Action => Action::make('undo')->action(static fn (): null => null), "can't run its own handler or open a modal"],
    'a confirmation' => [fn (): Action => Action::make('undo')->page('/admin/posts')->requiresConfirmation(), "can't run its own handler or open a modal"],
    'a form' => [fn (): Action => Action::make('undo')->schema([]), "can't run its own handler or open a modal"],
    'a browser expression' => [fn (): Action => Action::make('undo')->url(Expression::when(Expression::state('archived')->is(true), then: '/admin/archive', otherwise: '/admin/posts')), "can't use expressions"],
]);

it('refuses duplicate names and contradictory read states', function (): void {
    expect(fn (): array => Notification::make()->title('Saved')->actions([Action::make('view'), Action::make('view')])->toArray())
        ->toThrow(LogicException::class, 'more than one button named [view]')
        ->and(fn (): array => Notification::make()->title('Saved')->actions([Action::make('view')->markAsRead()->markAsUnread(static fn (): bool => true)])->toArray())
        ->toThrow(LogicException::class, 'both read and unread');
});

it('keeps notification-only settings out of schemas', function (Action $action): void {
    Schema::validate([$action]);
})->with([
    'a page action' => fn (): Action => Action::make('undo')->page('/admin/posts'),
    'an event' => fn (): Action => Action::make('undo')->dispatch('undone'),
    'marking as read' => fn (): Action => Action::make('undo')->url('/admin')->markAsRead(),
    'closing after a URL' => fn (): Action => Action::make('undo')->url('/admin')->close(),
])->throws(LogicException::class, 'notification');

it('runs a page action from a notification button with the page\'s own access checks', function (): void {
    $runs = [];
    $allowed = true;

    Panel::make('admin')->pages([Page::make('orders')
        ->headerActions([
            Action::make('unship')
                ->visible(static function () use (&$allowed): bool {
                    return $allowed;
                })
                ->action(static function () use (&$runs): string {
                    $runs[] = 'unship';

                    return 'Unshipped';
                })
                ->successNotificationTitle('Order unshipped')
                ->successRedirectUrl('/admin/orders?unshipped=1'),
            Action::make('cancel')
                ->requiresConfirmation()
                ->action(static fn (): null => null),
        ])
        ->content([
            Section::make('Archive')->schema([
                Action::make('archive')
                    ->hiddenTrigger()
                    ->action(static function () use (&$runs): null {
                        $runs[] = 'archive';

                        return null;
                    }),
            ]),
        ]),
    ])->register();

    $this->postJson('/admin/orders', ['component' => 'unship', 'method' => 'filament:notificationAction'])
        ->assertOk()
        ->assertJsonPath('result', 'Unshipped')
        ->assertJsonPath('feedback', ['successNotificationTitle' => 'Order unshipped', 'successRedirectUrl' => '/admin/orders?unshipped=1']);
    $this->postJson('/admin/orders', ['component' => 'headerActions.unship', 'method' => 'filament:notificationAction'])->assertOk();

    // The button only names the action. The page decides who may run it now.
    $allowed = false;
    $this->postJson('/admin/orders', ['component' => 'unship', 'method' => 'filament:notificationAction'])->assertNotFound();

    $this->postJson('/admin/orders', ['component' => 'cancel', 'method' => 'filament:notificationAction'])->assertNotFound();
    $this->postJson('/admin/orders', ['component' => 'missing', 'method' => 'filament:notificationAction'])->assertNotFound();
    $this->postJson('/admin/orders', ['component' => 'archive', 'method' => 'filament:notificationAction'])->assertOk();

    expect($runs)->toBe(['unship', 'unship', 'archive']);

    $this->get('/admin/orders', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.schema.0.schema.0.props.hiddenTrigger', true);
});

it('refuses an action name that more than one action on the page uses', function (): void {
    Panel::make('admin')->pages([Page::make('orders')
        ->headerActions([Action::make('refresh')->action(static fn (): null => null)])
        ->content([Section::make('Totals')->key('totals')->schema([Action::make('refresh')->action(static fn (): null => null)])]),
    ])->register();

    $this->postJson('/admin/orders', ['component' => 'refresh', 'method' => 'filament:notificationAction'])->assertNotFound();
    $this->postJson('/admin/orders', ['component' => 'headerActions.refresh', 'method' => 'filament:notificationAction'])->assertOk();
});
