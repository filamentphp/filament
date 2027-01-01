---
title: Pages
---

## Introduction

A page has its own URL on a [panel](overview) and appears in the navigation by default. Filament renders your [schema](../schemas/overview) with its shared `filament/Page` frontend page, so you don't need to write a React page.

## Defining a page class

Create `app/Filament/Pages/Dashboard.php` and extend `Page`. In `configureContent()`, add components to the schema Filament supplies and return it:

```php
namespace App\Filament\Pages;

use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class Dashboard extends Page
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Welcome')
                    ->schema([
                        Text::make('Choose a page from the navigation to get started.'),
                    ]),
            ]);
    }
}
```

Register the class in `pages()`. Filament infers the slug `dashboard` from `Dashboard`, so the page is available at `/admin/dashboard`:

```php
use App\Filament\Pages\Dashboard;
use Filament\Panel;

Panel::make('admin')
    ->pages([Dashboard::class])
    ->register();
```

Filament resolves page classes through Laravel's container. To customize a page for one panel, you may pass an instance such as `Dashboard::make()->navigationLabel('Home')`.

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Defining a page inline

You may pass `Page::make()` alongside page classes. Use `content()` to supply an array of components or a `Schema` with a [custom layout](../schemas/layouts#grid-system):

```php
use App\Filament\Pages\Dashboard;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Text;

Panel::make('admin')
    ->pages([
        Dashboard::class,
        Page::make('help')
            ->content([
                Text::make('Contact your workspace administrator for help.'),
            ]),
    ])
    ->register();
```

On a page class, `configureContent()` receives the schema you pass to `content()`. Calling `components()` replaces its components. To keep them, include `...$schema->getComponents()` in the array.

## Using a simple page

Use `SimplePage` to fill the screen without the panel navigation or page header. Add it alongside other pages in `pages()`:

```php
use App\Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\SimpleHeader;
use Filament\SimplePage;
use Filament\Width;

Panel::make('admin')
    ->pages([
        Dashboard::class,
        SimplePage::make('welcome')
            ->content([
                Center::make()
                    ->maxWidth(Width::Medium)
                    ->schema([
                        SimpleHeader::make('Welcome to your workspace'),
                    ]),
            ]),
    ])
    ->register();
```

Simple pages use the same middleware, access checks, forms and actions as other pages. To link to a simple page from the panel navigation, call `registerNavigation()` on it.

The title sets the browser title. Instead of `heading()` and `subheading()`, use a [simple header](../schemas/layouts#adding-a-simple-header) and its child schema to place the heading and subheading.

You may also extend `SimplePage` and override `configureContent()` just as you would on `Page`. Register [authentication pages](authentication) through `login()` and the other authentication methods instead of `pages()`.

## Submitting a form directly

Use `submitDirectly()` on a form to send its fields only when the user submits it. Filament validates and transforms the fields, then saves the record using [model persistence](../forms/persistence) or calls `submitUsing()` before redirecting to the same page with its query string:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;

Page::make('project-preferences')
    ->content([
        Form::make('preferences')
            ->submitDirectly()
            ->schema([
                TextInput::make('project_name')
                    ->required(),
            ])
            ->submitUsing(static function (array $data): void {
                session()->put('project_name', $data['project_name']);
            }),
    ]);
```

You may place multiple direct and ordinary forms on the same page. If validation fails, Filament returns the errors without flashing the directly submitted values to the session.

If the response is lost or the redirect fails, the submission may already have completed. Filament asks the user to check the result and blocks that form until the page reloads.

By default, Inertia sends only the first error per field after the redirect. To [show every validation message](../forms/validation#showing-every-validation-message) on a direct form, enable `showAllValidationMessages()` on the field and set `protected $withAllErrors = true;` in your `HandleInertiaRequests` middleware.

Only page forms support direct submission. Use ordinary forms in mounted surfaces such as modals.

Direct forms don't support [conflict protection](../forms/persistence#resolving-concurrent-edits), live updates, component methods or submit action arguments. Use fixed options for selects. Use an ordinary form for components with uploads and fields with item schemas, such as repeaters.

## Customizing the page title

The title shows in the browser tab and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". Override `getTitle()` on your page class or use `title()` on an instance:

```php
use Filament\Page;

Page::make('settings')
    ->title('Site settings');
```

Choose a title that identifies the page even if you set a different heading. When a user navigates within a panel, Filament announces the new page's title to screen readers and focuses the main content unless the page has already set focus.

## Customizing the page URL

The slug is the first argument of `make()`. A page class defaults to its class name in kebab case, so `SiteSettings` becomes `site-settings`. To change it, override `getSlug()`:

```php
use Filament\Page;

class Settings extends Page
{
    public function getSlug(): string
    {
        return 'site-settings';
    }
}
```

## Customizing the page heading

On pages with a panel header, the heading defaults to the title. Override `getHeading()` on your page class or use `heading()` on an instance:

```php
use Filament\Page;

Page::make('dashboard')
    ->heading('Welcome back');
```

### Adding a page subheading

To add text below the heading, override `getSubheading()` on your page class or use `subheading()` on an instance:

```php
use Filament\Page;

Page::make('dashboard')
    ->subheading('Here is what changed since your last visit.');
```

### Using components in the heading

You may pass a schema to `heading()` or `subheading()`. When you replace the visible heading, Filament uses the page title for the browser tab and a visually hidden level-one heading:

```php
use Filament\Page;
use Filament\Schemas\Components\Text;

Page::make('checkout')
    ->title('Checkout')
    ->heading([
        'Checkout',
        Text::make('Draft')
            ->badge(),
    ])
    ->subheading(['Save your payment and delivery details separately.']);
```

Use component callbacks for values that change with the request. Keep the level-one heading for Filament and use level two for sections inside the page.

## Customizing the page header

To place actions beside the heading, override `getHeaderActions()` on your page class or use `headerActions()` on an instance:

```php
use Filament\Actions\Action;
use Filament\Page;

Page::make('dashboard')
    ->headerActions([
        Action::make('reports')
            ->url('/admin/reports'),
    ]);
```

To replace the breadcrumbs, heading, subheading and actions together, override `configureHeader()` or pass a schema to `header()`. An empty schema restores the default header. [Simple pages](#using-a-simple-page) use their own header in the content instead.

### Submitting a form from the page header

Pass the form's key to `submit()`. On narrow screens, header actions move below the heading. Use `Schema::end()` to keep them at the end of the row.

Both **Save address** buttons run pending field updates, validate the address and focus the first error. While the address is saving, Filament disables both buttons and leaves the payment draft untouched:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Schema;

Page::make('checkout')
    ->headerActions(Schema::end([
        Action::make('saveAddress')
            ->label('Save address')
            ->submit('address'),
    ]))
    ->content([
        Form::make('payment')
            ->schema([
                TextInput::make('cardholder'),
            ])
            ->submitActionLabel('Save payment')
            ->submitUsing(static function (array $data): void {
                session()->put('checkout.payment', $data);
            }),
        Form::make('address')
            ->schema([
                TextInput::make('street')
                    ->required(),
            ])
            ->submitActionLabel('Save address')
            ->submitUsing(static function (array $data): void {
                session()->put('checkout.address', $data);
            }),
    ]);
```

To keep only the header button, use `submitAction(false)` on the form. The header accepts other components alongside actions, including [custom components](../schemas/custom-components).

## Filtering the page's data

You may add a filters form to a page, such as a dashboard, to filter the data displayed across its [stats](../schemas/stats), [charts](../schemas/charts) and other components. Override `configureFiltersForm()` and add fields to the schema, then read the applied values in a component callback using `$context->getPageFilters()`:

```php
use App\Models\Project;
use Filament\Context;
use Filament\Forms\Components\DatePicker;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Stat;
use Illuminate\Database\Eloquent\Builder;

class Dashboard extends Page
{
    public function configureFiltersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('startDate'),
                DatePicker::make('endDate'),
            ]);
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema
            ->components([
                Stat::make('Projects', static function (Context $context): int {
                    $filters = $context->getPageFilters();

                    return $context->newQuery(Project::class)
                        ->when($filters['startDate'] ?? null, static fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
                        ->when($filters['endDate'] ?? null, static fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
                        ->count();
                }),
            ]);
    }
}
```

On an inline page, pass the fields to `filtersForm()`. The form appears above the content and applies each change as the user makes it. Filament validates the filters on every request, so `getPageFilters()` returns only valid values. While a value is invalid, the field shows its error and the content keeps the last valid filters.

**Reset** restores each field's default value. Defaults that don't pass validation fill the form without being applied. Filter fields can use browser expressions to depend on each other's values, but they can't search the server or run server callbacks against draft values.

When the filters change, Filament refreshes each component that read them, including in `visible()` or a `schema()` callback. A stat or chart infers its [key](../schemas/overview#setting-component-keys) from its label or heading when its data comes from a callback. Use `key()` if the label is dynamic, HTML or repeated, and on any other read-only component that reads the filters. A component that reads them without a key throws a `LogicException` when the page renders.

Filament validates the values, but you're still responsible for limiting each query to records the current user may access.

### Applying filters with a button

Use `deferFilters()` to apply the filters only when the user clicks **Apply**:

```php
use Filament\Page;

Page::make('dashboard')
    ->deferFilters();
```

<DynamicSetting language="php" methods="deferFilters()" expressions="none" />

### Opening the filters in a dialog

Use `filtersLayout()` with `FiltersLayout::Modal` to open the filters from a button in the page header. The dialog applies the filters when the user clicks **Apply**, and **Cancel** discards their changes. `FiltersLayout::Dropdown` opens them in a dropdown from the same button:

```php
use Filament\Page;
use Filament\Tables\Enums\FiltersLayout;

Page::make('dashboard')
    ->filtersLayout(FiltersLayout::Modal);
```

Use `filtersTriggerAction()` to customize the button that opens the filters. You may also use the action's [modal](../actions/modals) to change the dialog, which opens as a slide-over by default:

```php
use Filament\Actions\Action;
use Filament\Page;
use Filament\Schemas\Components\Modal;
use Filament\Tables\Enums\FiltersLayout;

Page::make('dashboard')
    ->filtersLayout(FiltersLayout::Modal)
    ->filtersTriggerAction(
        static fn (Action $action): Action => $action
            ->label('Date range')
            ->modal(Modal::make()->slideOver(false)),
    );
```

The page supplies the filter fields and footer actions, so you can't add custom modal content or extra footer actions here.

### Changing the number of filter columns

Above the content, the filters display in 2 columns on medium screens, 3 on large screens and 4 on wider screens. Dropdowns and dialogs use one column. Pass a number or a breakpoint map to `filtersFormColumns()` to change this:

```php
use Filament\Page;

Page::make('dashboard')
    ->filtersFormColumns(['md' => 2]);
```

### Persisting filters in the user's session

Filament keeps the applied filters in the user's session, separately for each page, user and [tenant](tenancy). If the form changes so that stored values no longer pass validation, Filament forgets them and applies the defaults. Use `persistFiltersInSession(false)` to start from the defaults on each visit:

```php
use Filament\Page;

Page::make('dashboard')
    ->persistFiltersInSession(false);
```

<DynamicSetting language="php" methods="persistFiltersInSession()" expressions="none" />

Filters never appear in the page URL.

## Adding a page footer

Override `configureFooter()` or use `footer()` to place a schema below the page content. You can use the same actions and dialogs here as in the header:

```php
use Filament\Actions\Action;
use Filament\Page;
use Filament\Schema;

Page::make('checkout')
    ->footer(Schema::end([
        Action::make('orders')
            ->requiresConfirmation()
            ->url('/admin/orders'),
    ]));
```

From a custom React component, use [`openAction('footer.orders')`](../../../ui/docs/actions-and-modals#opening-an-action-by-its-key) to open this confirmation dialog.

## Customizing breadcrumbs

Resource pages show the resource's plural label followed by **List**, **Create**, **Edit** or the custom page title. [View pages](../resources/viewing-records) and [custom record pages](../resources/custom-pages#using-a-resource-record) show the record title, if configured, before their own label. Filament links the resource label to its index if the user can access it. Use `breadcrumb()` on the resource or page to change its label.

Standalone pages have no breadcrumbs by default. Set `breadcrumb()` for a single label, or override `getBreadcrumbs()` or use `breadcrumbs()` for a full trail. Use URLs as keys for links:

```php
use Filament\Page;

Page::make('checkout')
    ->breadcrumbs([
        '/admin/orders' => 'Orders',
        'Checkout',
    ]);
```

Use `breadcrumbs([])` to hide the trail and `breadcrumbs(null)` to restore the defaults.

<DynamicSetting language="php" methods="breadcrumbs()" expressions="none" />
