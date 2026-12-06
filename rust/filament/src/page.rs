use std::collections::{BTreeMap, BTreeSet};

use serde::Serialize;
use serde_json::{Value, json};

use crate::Context;
use crate::forms::{AfterStateUpdated, Field, Form, FormState, join};
use crate::panel::MethodRequest;
use crate::schema::{Component, Inner, Method, Node, Scope, assign, render_all, render_keys};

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

/// A component of a page that has methods, with its full key, such as `settings.city`, and the
/// form around it, if any. A form is the form around itself, with its `submit` method.
struct Callable<'a> {
    /// The full key, or `None` for a custom component without a key.
    absolute_key: Option<&'a str>,
    kind: &'a str,
    field: Option<&'a Field>,
    form: Option<&'a Form>,
    /// Whether the component is the form itself.
    is_form: bool,
    methods: BTreeMap<String, Method>,
}

/// The name of a form's method that submits it.
const SUBMIT: &str = "submit";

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
        assign(&mut self.schema, "", "");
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
            for component in components {
                match &component.0 {
                    Inner::Node {
                        kind,
                        absolute_key,
                        schema,
                        methods,
                        ..
                    } => {
                        if !methods.is_empty() {
                            found.push(Callable {
                                absolute_key: absolute_key.as_deref(),
                                kind,
                                field: None,
                                form,
                                is_form: false,
                                methods: methods.clone(),
                            });
                        }
                        collect(schema, form, found);
                    }
                    Inner::Form(inner) => {
                        found.push(Callable {
                            absolute_key: Some(inner.absolute_key.as_str()).filter(|key| !key.is_empty()),
                            kind: "form",
                            field: None,
                            form: Some(inner),
                            is_form: true,
                            methods: BTreeMap::from([
                                (AfterStateUpdated::METHOD.to_owned(), AfterStateUpdated::method()),
                                (SUBMIT.to_owned(), AfterStateUpdated::method()),
                            ]),
                        });
                        collect(&inner.schema, Some(inner), found);
                    }
                    Inner::Field(field) if !field.methods().is_empty() => found.push(Callable {
                        absolute_key: Some(field.absolute_key()),
                        kind: "field",
                        field: Some(field),
                        form,
                        is_form: false,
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

    /// The full keys of every keyed component of the page, in definition order.
    fn keys(&self) -> Vec<&str> {
        fn collect<'a>(components: &'a [Component], keys: &mut Vec<&'a str>) {
            for component in components {
                match &component.0 {
                    Inner::Node {
                        absolute_key, schema, ..
                    } => {
                        keys.extend(absolute_key.as_deref());
                        collect(schema, keys);
                    }
                    Inner::Form(form) => {
                        if !form.absolute_key.is_empty() {
                            keys.push(&form.absolute_key);
                        }
                        collect(&form.schema, keys);
                    }
                    Inner::Field(field) => keys.push(field.absolute_key()),
                }
            }
        }

        let mut keys = Vec::new();
        collect(&self.schema, &mut keys);
        keys
    }

    /// What's wrong with the keys of the page's components: a component with methods without
    /// one, and two components with the same full key, which a request or a partial render
    /// couldn't tell apart.
    pub(crate) fn method_problems(&self) -> Vec<String> {
        let mut problems: Vec<String> = self
            .callables()
            .iter()
            .filter(|callable| callable.absolute_key.is_none())
            .map(|callable| {
                format!(
                    "a \"{}\" component has methods, so it needs key(), which addresses them",
                    callable.kind
                )
            })
            .collect();
        let mut seen = BTreeSet::new();
        let mut repeated: Vec<&str> = Vec::new();

        for key in self.keys() {
            // The keys inside a repeated component repeat with it, so it's reported alone.
            let inside_repeated = repeated.iter().any(|parent| {
                key.strip_prefix(parent)
                    .is_some_and(|rest| rest.is_empty() || rest.starts_with('.'))
            });

            if !seen.insert(key) && !inside_repeated {
                repeated.push(key);
                problems.push(format!(
                    "more than one component has the key \"{key}\", so give one of them another key()"
                ));
            }
        }

        problems
    }

    /// Runs a component's method for `request`, with the values the browser sent for the form
    /// around it, if any, and returns the response. `url` is the page's.
    ///
    /// A component's own methods, such as a select's `search`, only read: they get the form's
    /// values, their changes to them are dropped, and the response holds only their `result`.
    ///
    /// A form's `afterStateUpdated` and `submit` send the user's changes: the
    /// `after_state_updated()` hooks of the fields in `request.updated` run in order, each
    /// seeing the values the ones before it set. Hooks of fields that are disabled or hidden, or
    /// that aren't in the form, are skipped. The response holds the `state` they changed, by
    /// state path. `afterStateUpdated` then renders the form again, as its `schema`, or as
    /// `nodes` by full key when every changed field renders partially. `submit` validates the
    /// values and returns `errors` by state path, rendering the form when hooks ran, or runs the
    /// form's submit handler and returns `saved` with the form's values and schema as they load
    /// again.
    ///
    /// `None` means the page has no such component or method, or the component is a hidden
    /// field.
    pub(crate) async fn call(
        &self,
        context: Context,
        url: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let Some(callable) = self
            .callables()
            .into_iter()
            .find(|callable| callable.absolute_key == Some(request.component.as_str()))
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
        let writes = callable.is_form;

        // A hidden field can't be used. Its change still reaches the server through the form,
        // whose `run_hooks()` skips its hook, as it does a disabled one's.
        if let Some(field) = callable.field
            && field.resolve(&context, &state).await?.hidden
        {
            return Ok(None);
        }

        let called = context.with_state(state.snapshot());

        // Reading methods may run alongside the form's other requests, so their changes to
        // the state would conflict with the ones those requests make.
        let (true, Some(form)) = (writes, callable.form) else {
            let result = function.call(called, request.arguments.unwrap_or_default()).await?;
            return Ok(Some(json!({ "result": result })));
        };
        let updated = request.updated.unwrap_or_default();

        form.run_hooks(&called, &updated, &request.old.unwrap_or_default())
            .await?;

        let mut response = json!({ "result": null });
        let changes = form.changed_state(&context, &state, called.state()).await?;

        if !changes.is_empty() {
            response["state"] = Value::Object(changes.clone());
        }

        if request.method == SUBMIT {
            // Disabled fields keep their values whatever the hooks set.
            let submitted = form.submitted_state(&context, &form.flat(called.state())).await?;

            if let Some(errors) = form.handle_submit(&context, &submitted).await? {
                response["errors"] = Value::Object(errors);
            } else {
                let saved = form.initial_state(&context).await?;
                let scope = Scope {
                    context: &context,
                    url,
                    state: Some(&saved),
                };

                response["saved"] = json!({
                    "state": form.flat(&saved),
                    "schema": render_all(&form.schema, &scope).await?,
                });

                return Ok(Some(response));
            }
        }

        // Each changed field asks for its form, or only some keys, to render again.
        let fields = form.fields();
        let mut render = Render::Nothing;

        for name in &updated {
            for field in fields.iter().filter(|field| field.state_path() == name) {
                let keys = field.partial_render().keys(field.relative_key(&form.absolute_key));
                render = render.and(keys.map(|keys| keys.iter().map(|key| join(&form.absolute_key, key)).collect()));
            }
        }

        if !matches!(render, Render::Nothing) {
            let rendered = FormState::new(state.snapshot());

            for (name, value) in &changes {
                rendered.set(name, value.clone());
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

        Ok(Some(response))
    }
}
