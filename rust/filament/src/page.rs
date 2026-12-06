use std::collections::{BTreeMap, BTreeSet};

use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::{AfterStateUpdated, Field, Form, FormState};
use crate::panel::MethodRequest;
use crate::schema::{Component, Inner, Method, Node, Scope, render_all, render_keys};

/// A page of a panel, served at the panel's path followed by its slug, such as `/admin/settings`.
#[derive(Clone, Debug)]
pub struct Page {
    slug: String,
    title: String,
    schema: Vec<Component>,
}

/// The `page` prop of a panel page.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct PageProps {
    title: String,
    methods_url: String,
    schema: Vec<Node>,
}

/// What a request renders again of a form. Everything in the request that changes the form
/// asks for the whole form, or only some keys, and the requests combine: one that asks for the
/// whole form wins, and otherwise the keys add up.
enum Render {
    Nothing,
    Keys(Vec<String>),
    Form,
}

impl Render {
    /// This render combined with a request for `keys`, or the whole form for `None`.
    fn and(self, keys: Option<Vec<String>>) -> Self {
        match (self, keys) {
            (Render::Form, _) | (_, None) => Render::Form,
            (Render::Nothing, Some(keys)) => Render::Keys(keys),
            (Render::Keys(mut all), Some(keys)) => {
                for key in keys {
                    if !all.contains(&key) {
                        all.push(key);
                    }
                }
                Render::Keys(all)
            }
        }
    }
}

/// A component of a page that has methods, with its address, such as `settings.city`, and the
/// form around it, if any.
struct Callable<'a> {
    address: String,
    /// The component's own key, or `None` for a custom component without one.
    key: Option<&'a str>,
    kind: &'a str,
    field: Option<&'a Field>,
    form: Option<&'a Form>,
    methods: BTreeMap<String, Method>,
}

impl Page {
    /// Creates a page with this slug, which is also its title until [`Page::title`] sets one.
    #[must_use]
    pub fn make(slug: impl Into<String>) -> Self {
        let slug = slug.into();

        Self {
            title: slug.clone(),
            slug,
            schema: Vec::new(),
        }
    }

    /// Sets the title shown at the top of the page and in the panel's navigation.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = title.into();
        self
    }

    /// Sets the components that make up the page's content. Components of different types need
    /// `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
        self
    }

    pub(crate) fn slug(&self) -> &str {
        &self.slug
    }

    pub(crate) fn title_text(&self) -> &str {
        &self.title
    }

    pub(crate) fn forms(&self) -> Vec<&Form> {
        self.schema.iter().flat_map(Component::forms).collect()
    }

    pub(crate) async fn props(&self, url: &str, context: &Context) -> laravel::Result<PageProps> {
        let scope = Scope {
            context,
            url,
            state: None,
        };

        Ok(PageProps {
            title: self.title.clone(),
            methods_url: format!("{url}/methods"),
            schema: render_all(&self.schema, &scope).await?,
        })
    }

    /// The page's components that have methods, in definition order.
    fn callables(&self) -> Vec<Callable<'_>> {
        fn collect<'a>(components: &'a [Component], form: Option<&'a Form>, found: &mut Vec<Callable<'a>>) {
            let address = |key: &str| match form {
                Some(form) => format!("{}.{key}", form.key),
                None => key.to_owned(),
            };

            for component in components {
                match &component.0 {
                    Inner::Node {
                        kind,
                        key,
                        schema,
                        methods,
                        ..
                    } => {
                        if !methods.is_empty() {
                            found.push(Callable {
                                address: address(key.as_deref().unwrap_or_default()),
                                key: key.as_deref().filter(|key| !key.is_empty()),
                                kind,
                                field: None,
                                form,
                                methods: methods.clone(),
                            });
                        }
                        collect(schema, form, found);
                    }
                    Inner::Form(inner) => collect(&inner.schema, Some(inner), found),
                    Inner::Field(field) if !field.methods().is_empty() => found.push(Callable {
                        address: address(field.name()),
                        key: Some(field.name()),
                        kind: "field",
                        field: Some(field),
                        form,
                        methods: field.methods(),
                    }),
                    Inner::Field(_) => {}
                }
            }
        }

        let mut found = Vec::new();
        collect(&self.schema, None, &mut found);
        found
    }

    /// What's wrong with the addresses of the page's components that have methods: one without
    /// a key, and two at one address. Fields with the same name have their own problem.
    pub(crate) fn method_problems(&self) -> Vec<String> {
        let callables = self.callables();
        let mut counts = BTreeMap::<&str, usize>::new();
        let mut custom = BTreeSet::new();

        for callable in &callables {
            *counts.entry(callable.address.as_str()).or_default() += 1;

            if callable.field.is_none() {
                custom.insert(callable.address.as_str());
            }
        }

        callables
            .iter()
            .filter_map(|callable| {
                if callable.key.is_none() {
                    Some(format!(
                        "a \"{}\" component has methods, so it needs key(), which addresses them",
                        callable.kind
                    ))
                } else if counts[callable.address.as_str()] > 1 && custom.contains(callable.address.as_str()) {
                    Some(format!(
                        "more than one component has the address \"{}\"",
                        callable.address
                    ))
                } else {
                    None
                }
            })
            .collect()
    }

    /// Runs a component's method for `request`, with the values the browser sent for the form
    /// around it, if any, and returns the response. `url` is the page's.
    ///
    /// A component's own methods, such as a select's `search`, only read: they get the form's
    /// values, their changes to them are dropped, and the response holds only their `result`.
    ///
    /// `afterStateUpdated` sends the user's changes: the `after_state_updated()` hooks of the
    /// fields in `request.updated` run in order, each seeing the values the ones before it set,
    /// and the response holds the `state` they changed and the form rendered again, as its
    /// `schema`, or as `nodes` by key when every changed field renders partially. Hooks of fields
    /// that are disabled or hidden, or that aren't in the form, are skipped.
    ///
    /// `None` means the page has no such component or method, or a method other than
    /// `afterStateUpdated` of a hidden field.
    pub(crate) async fn call(
        &self,
        context: Context,
        url: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let Some(callable) = self
            .callables()
            .into_iter()
            .find(|callable| callable.address == request.component)
        else {
            return Ok(None);
        };
        let Some(function) = callable.methods.get(&request.method) else {
            return Ok(None);
        };
        let state = match callable.form {
            Some(form) => {
                form.submitted_state(&context, &request.state.unwrap_or_default())
                    .await?
            }
            None => FormState::default(),
        };
        let updates_state = request.method == AfterStateUpdated::METHOD;

        // A hidden field can't be used, but its change still reaches the server, whose hook
        // `run_hooks()` skips, as it does for a disabled one.
        if let Some(field) = callable.field.filter(|_| !updates_state)
            && field.resolve(&context, &state).await?.hidden
        {
            return Ok(None);
        }

        let called = context.with_state(state.snapshot());

        // Reading methods may run alongside the form's other requests, so their changes to
        // the state would conflict with the ones those requests make.
        let (true, Some(form)) = (updates_state, callable.form) else {
            let result = function.call(called, request.arguments.unwrap_or_default()).await?;
            return Ok(Some(json!({ "result": result })));
        };
        let updated = request.updated.unwrap_or_default();

        form.run_hooks(&called, &updated, &request.old.unwrap_or_default())
            .await?;

        let mut response = json!({ "result": null });
        let changes = form.changed_state(&context, &state, called.state()).await?;

        // Each changed field asks for its form, or only some keys, to render again.
        let fields = form.fields();
        let mut render = Render::Nothing;

        for name in &updated {
            if let Some(field) = fields.iter().find(|field| field.name() == name) {
                render = render.and(field.partial_render().keys(field.name()));
            }
        }

        if !matches!(render, Render::Nothing) {
            let rendered = FormState::new(state.snapshot());

            for (name, value) in &changes {
                rendered.set(name.clone(), value.clone());
            }

            let scope = Scope {
                context: &context,
                url,
                state: Some(&rendered),
            };

            match render {
                Render::Keys(keys) => {
                    response["nodes"] = Value::Object(render_keys(&form.schema, &keys, &scope).await?);
                }
                _ => {
                    response["schema"] = serde_json::to_value(render_all(&form.schema, &scope).await?)
                        .map_err(|error| laravel::Error::msg(format!("The form doesn't serialize to JSON: {error}")))?;
                }
            }
        }

        if !changes.is_empty() {
            response["state"] = Value::Object(changes);
        }

        Ok(Some(response))
    }
}
