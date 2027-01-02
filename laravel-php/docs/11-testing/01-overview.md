---
title: Testing pages and forms
---

## Opening a page

Use `page()` in a Laravel feature test. Pass the test case and the page URL, including the panel and [tenant](../panels/tenancy). The examples use Pest and assume you've created a member of the `north` organization.

```php
use App\Models\User;

use function Filament\Testing\page;

it('saves a project', function (): void {
    $member = User::query()->where('email', 'member@example.com')->sole();

    page($this->actingAs($member), '/workspace/north/projects')
        ->assertOk()
        ->fillForm(['name' => 'Launch', 'brief.summary' => 'Open the pier'])
        ->submitForm()
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('projects', ['name' => 'Launch']);
});
```

Filament uses Laravel's HTTP test client, so middleware, access checks and request limits still apply. Use `response` for Laravel assertions on the last request:

```php
use App\Models\User;

use function Filament\Testing\page;

$member = User::query()->where('email', 'member@example.com')->sole();
page($this->actingAs($member), '/workspace/south/projects')->response->assertNotFound();
```

If a request fails with a server error, the test fails at that step with the exception's message.

## Filling a form

The remaining examples run inside a test where you've already signed in with `$this->actingAs($member)`. Use dotted paths for nested fields. `fillForm()` runs live updates as you fill editable fields. You can't fill hidden, disabled or read-only fields, file uploads or entire repeaters directly.

You can pass a closure that receives the current state. For example, to rename an existing project called `Launch`:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->assertSchemaExists('project')
    ->fillForm(static fn (array $state): array => ['name' => $state['name'] . ' II'])
    ->assertSchemaStateSet(['name' => 'Launch II']);
```

If the page has multiple forms, specify the key, for example `fillForm(['name' => 'Launch'], 'project')` and `submitForm('project')`.

## Testing validation and redirects

Pass field names or exact validation messages to `assertHasFormErrors()`. Omit the list to check for any errors, or use `assertHasNoFormErrors()` to check for none:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->fillForm(['name' => '', 'brief.summary' => 'Open the pier'])
    ->submitForm()
    ->assertHasFormErrors(['name'])
    ->assertHasFormErrors(['name' => 'The project name field is required.'])
    ->assertHasNoFormErrors(['brief.summary']);
```

For a form that redirects, chain `->assertRedirect('/admin')` after `submitForm()`.

## Testing fields and entries

Use a field's name or a component's `key()` to check its visibility and state. A closure passed to `assertFormFieldExists()`, or to `assertSchemaComponentExists()` as `checkComponentUsing:`, receives the rendered properties. For example:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->assertFormFieldExists('name', static fn (array $props): bool => $props['required'])
    ->assertFormFieldVisible('name')
    ->assertFormFieldEnabled('name')
    ->assertFormFieldDisabled('owner')
    ->assertFormFieldHidden('internal_notes')
    ->assertFormFieldReadOnly('reference')
    ->assertSchemaComponentVisible('details')
    ->assertSchemaComponentStateSet('status', 'Draft');
```

Use `assertSchemaComponentHidden()` for a hidden component. If the server omits it entirely, use `assertSchemaComponentDoesNotExist()` or `assertFormFieldDoesNotExist()` instead.

## Testing repeaters

Use zero-based positions in the current order. Positions shift when you remove an item. The project form starts with one task:

```php
use function Filament\Testing\page;

page($this, '/admin/projects')
    ->addRepeaterItem('tasks')
    ->fillForm(['tasks.1.name' => 'Review'])
    ->removeRepeaterItem('tasks', 0)
    ->assertSchemaStateSet(['tasks.0.name' => 'Review'])
    ->assertFormFieldDoesNotExist('tasks.1.name');
```
