<?php

use Acme\Billing\Models\Invoice;

it('adds invoices in the admin panel\'s currency without replacing its own pages', function (): void {
    $page = $this->get('/admin/invoices')->assertOk()->viewData('page')['props'];
    expect(data_get($page, 'panel.navigation.0.items.*.label'))->toContain('Dashboard', 'Projects', 'Invoices')
        ->and(data_get($page, 'page.schema.0.props.records.0.cells.*.props.state'))->toBe(['Contoso', '45.50', 'GBP']);

    $this->postJson('/admin/invoices', ['component' => 'headerActions.create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()
        ->assertJsonPath('result.schema.0.schema.1.type', 'acme-amount-input')
        ->assertJsonPath('result.schema.0.schema.1.props.currency', 'GBP');

    $create = static fn (string $amount): array => ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => [
        'surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'form', 'method' => 'submit', 'state' => ['customer' => 'Northwind', 'amount' => $amount], 'arguments' => (object) []],
    ]];
    $this->postJson('/admin/invoices', $create('12.5x'))->assertOk()->assertJsonPath('result.errors.amount', 'The amount field format is invalid.');
    $this->postJson('/admin/invoices', $create('1200.5'))->assertOk()->assertJsonPath('result.actionSuccess.redirectUrl', '/admin/invoices');

    expect(Invoice::where('customer', 'Northwind')->sole()->only('amount', 'currency'))->toBe(['amount' => 120050, 'currency' => 'GBP']);
});

it('leaves the other panels without invoices', function (): void {
    $this->get('/app/dashboard')->assertOk();
    $this->get('/app/invoices')->assertNotFound();
    $this->get('/workspace/north/inbox')->assertOk();
    $this->get('/workspace/north/invoices')->assertNotFound();
});
