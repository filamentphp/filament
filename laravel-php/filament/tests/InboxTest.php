<?php

use Filament\Actions\Action;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Attributes\CurrentUser;

it('rechecks shared inbox work and actions on each page and write', function (): void {
    $call = (object) ['open' => true];
    $source = static function (#[CurrentUser] GenericUser $user, Inbox $component) use ($call): array {
        if (! $call->open || ! $user->canView) {
            return [];
        }

        return [InboxItem::make('call')->title('Call Acme')->assignedToGroup('sales', 'Sales', true)->actions([
            Action::make('open')->url('/' . $component->getKey()),
            Action::make('complete')->authorize($user->canComplete)->action(static function () use ($call): void {
                $call->open = false;
            }),
        ])];
    };
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([Inbox::make()->key('summary')->sources([$source])]),
        Page::make('inbox')->content([Inbox::make()->sources([$source])]),
    ])->register();

    $member = new GenericUser(['id' => 1, 'canView' => true, 'canComplete' => false]);
    $manager = new GenericUser(['id' => 2, 'canView' => true, 'canComplete' => true]);
    $complete = ['component' => 'inbox.call.complete', 'method' => 'action'];
    $this->actingAs($member)->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.schema.0.schema.0.props.title', 'Call Acme')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.url', '/summary');
    $this->postJson('/admin/dashboard', ['component' => 'summary.call.complete', 'method' => 'action'])->assertNotFound();
    $member->canView = false;
    $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertDontSee('Call Acme');
    $this->postJson('/admin/inbox', $complete)->assertNotFound();
    $member->canView = true;
    $this->actingAs($manager)->postJson('/admin/inbox', $complete)->assertOk();
    $this->postJson('/admin/inbox', $complete)->assertNotFound();
    $this->actingAs($member)->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Call Acme');
});

it('rejects ambiguous inbox action targets across sources', function (): void {
    $this->withoutExceptionHandling();
    $source = static fn (): array => [InboxItem::make('call')];
    Panel::make('admin')->pages([Page::make('inbox')->content([Inbox::make()->sources([$source, $source])])])->register();
    $this->get('/admin/inbox', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Inbox items need distinct');
