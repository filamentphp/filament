---
title: Embedding schemas
---

## Embedding a resource table

To show a [resource's table](../tables/overview) in another part of your application, request `GET /admin/_schemas/resources/projects` for the `projects` resource on the `admin` panel. Pass the JSON response to the [React schema renderer](../../../ui/docs/02-pages-and-schemas.md#embedding-an-interactive-schema). Users can sort, filter and change pages without opening the resource.

**Registering a resource with a configured table and a default list makes that table available to signed-in users who can access the panel and resource**, even without a list page. Place access restrictions on the resource query, since named lists and custom page content aren't included.

Filament uses the same caller as the resource's pages. Without resource pages, it uses the panel's authenticated user. On a public panel without resource pages, supply the caller through a [verified request extension](../resources/overview#reading-records-with-a-verified-membership). If the caller is missing, Filament returns `403`.

On a [tenant panel](../panels/tenancy), include the tenant in the panel URL as usual. Each request checks access and resolves the tenant again. Send component reads to the returned `methodsUrl` without changing its query string.

To prevent automatic embedding, use `embeddable(false)` on the resource's table:

```rust
use filament::resources::Resource;
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .table(|table| table
        .columns([TextColumn::new(Project::name)])
        .embeddable(false))
```

<DynamicSetting language="rust" methods="embeddable()" expressions="server" />

## Registering a custom schema

Use `embeddable_schemas()` to make a named schema available through the panel's middleware. **On a public panel, guests can access custom schemas.** This example accepts `GET /admin/_schemas/directory?team=north`:

```rust
use filament::{Context, Panel, Schema};
use filament::schemas::Text;
use laravel::validation::Rule;

#[laravel::query]
struct Directory {
    team: String,
}

Panel::new("admin")
    .embeddable_schemas([
        Schema::new([Text::new(|context: Context| async move {
            let query = context.request().query::<Directory>().await?;
            Ok(format!("Team: {}", query.team))
        })])
            .name("directory")
            .inputs([("team", [Rule::required(), Rule::one_of(["north", "south"])])]),
    ])
```

`inputs()` accepts Laravel validation rules for query parameters. Filament accepts one value per declared parameter and validates the query again on every call. Read inputs with `query()` and authorize any parent record against the current user and tenant each time. Keep private values out of URLs.

## Embedding a schema outside a panel

If your application doesn't register a panel, use `with_services(filament::register_translations)` to load Filament's [translations](../panels/localization).

Call `register()` on a named schema in your application's web routes. This registers `GET` and `POST` at `/_schemas/directory`. Add your own middleware to restrict access:

```rust
use filament::{Context, Schema};
use filament::forms::{Form, Select, SelectOption, SelectOptions, TextInput};
use laravel::Application;
use laravel::auth::Authenticate;

fn cities(context: &Context) -> Vec<&'static str> {
    match context.get_string("country").as_deref() {
        Some("fr") => vec!["Paris", "Lyon"],
        Some("it") => vec!["Rome", "Milan"],
        _ => Vec::new(),
    }
}

Application::configure()
    .with_services(filament::register_translations)
    .with_routing(|routing, _| {
        routing.web(|route| {
            route.middleware(Authenticate).group(|route| {
                let filters = Form::new("filters")
                    .submit_action(false)
                    .schema((
                        TextInput::new("country"),
                        Select::new("city")
                            .searchable(true)
                            .options(SelectOptions::remote(|context, search| async move {
                                let Some(search) = search else { return Ok(Vec::new()) };
                                Ok(cities(&context).into_iter()
                                    .filter(|city| city.to_lowercase().contains(&search.to_lowercase()))
                                    .map(|city| SelectOption::new(city, city))
                                    .collect())
                            }))
                            .get_option_labels_using(|context: Context, values: Vec<String>| async move {
                                Ok(cities(&context).into_iter()
                                    .filter(|city| values.iter().any(|value| value == city))
                                    .map(|city| SelectOption::new(city, city))
                                    .collect())
                            }),
                    ));

                Schema::new([filters])
                    .name("directory")
                    .register(route);
            });
        });
    })
```

The [select](../forms/select#returning-custom-search-results) searches with the country entered in the same copy of the form. Treat field values as untrusted and scope both callbacks to the records the user may see.

Field edits stay local, even for live fields. Changing the country won't run update hooks. The next search sends the current country with it.

Embedded schemas support lazy loading and [custom component methods](custom-components) that read data. Keep rendering and read callbacks free of side effects. Reopening a schema fetches it again without replaying an action or submission. Actions, uploads, submissions and writing methods aren't available.
