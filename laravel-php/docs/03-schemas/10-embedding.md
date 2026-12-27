---
title: Embedding schemas
---

## Embedding a resource table

To show a [resource's table](../tables/overview) in another part of your application, request `GET /admin/_schemas/resources/projects` for the `projects` resource on the `admin` panel. Pass the JSON response to the [React schema renderer](../../../ui/docs/02-pages-and-schemas.md#embedding-an-interactive-schema). Users can sort, filter and change pages without opening the resource.

**Registering a resource with a configured table and a default list makes that table available to signed-in users who can access the panel and resource**, even without a list page. Filament uses `getTable()` directly. Place access restrictions on the resource query, since a list page's custom content and query changes don't apply.

On a [tenant panel](../panels/tenancy), include the tenant in the panel URL as usual. Each request checks access and resolves the tenant again.

To prevent automatic embedding, use `embeddable(false)` on the resource's table:

```php
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProjectResource extends Resource
{
    public function configureTable(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')])
            ->embeddable(false);
    }
}
```

<DynamicSetting language="php" methods="embeddable()" expressions="none" />

## Registering a custom schema

Use `embeddableSchemas()` to make a named schema available through the panel's middleware. **On a public panel, guests can access custom schemas.** This example accepts `GET /admin/_schemas/directory?team=north`:

```php
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

Panel::make('admin')
    ->embeddableSchemas([
        Schema::make('directory')
            ->inputs(['team' => ['required', 'in:north,south']])
            ->components([
                Text::make(static fn (Request $request): string => 'Team: ' . $request->query('team')),
            ]),
    ])
    ->register();
```

`inputs()` accepts Laravel validation rules for query parameters. Filament accepts one value per declared parameter and validates the query again on every call. Read inputs with `query()` and authorize any parent record against the current user and tenant each time. Keep private values out of URLs.

## Embedding a schema outside a panel

Call `register()` on a named schema in a service provider's `boot()` method. This registers `GET` and `POST` at `/_schemas/directory` with the `web` middleware. Add your own middleware to restrict access:

```php
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(static function (): void {
    $cities = ['fr' => ['paris' => 'Paris'], 'it' => ['rome' => 'Rome']];

    Schema::make('directory')
        ->components([
            Form::make('filters')
                ->submitAction(false)
                ->schema([
                    TextInput::make('country'),
                    Select::make('city')
                        ->searchable()
                        ->options(static fn (Context $context, ?string $search): array => $search === null ? [] : array_filter(
                            $cities[$context->get('country')] ?? [],
                            static fn (string $city): bool => stripos($city, $search) !== false,
                        ))
                        ->getOptionLabelsUsing(static fn (Context $context, array $values): array => array_intersect_key(
                            $cities[$context->get('country')] ?? [],
                            array_flip($values),
                        )),
                ]),
        ])
        ->register();
});
```

The [select](../forms/select#returning-custom-search-results) searches with the country entered in the same copy of the form. Treat field values as untrusted and scope both callbacks to the records the user may see.

Field edits stay local, even for live fields. Changing the country won't run update hooks. The next search sends the current country with it.

Embedded schemas support lazy loading and [custom component methods](custom-components) that read data. Keep rendering and read callbacks free of side effects. Reopening a schema fetches it again without replaying an action or submission. Actions, uploads, submissions and writing methods aren't available.
