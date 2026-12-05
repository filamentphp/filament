use std::collections::{BTreeMap, BTreeSet};

use serde::Serialize;
use serde_json::{Map, Value};

use crate::Context;
use crate::forms::{Form, FormState};
use crate::schema::{Component, Inner, Method, Node, Scope, render_all};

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

/// A component of a page that has methods, with its address, such as `settings.city`, and the
/// form around it, if any.
struct Callable<'a> {
    address: String,
    /// The component's own key, or `None` for a custom component without one.
    key: Option<&'a str>,
    kind: &'a str,
    is_field: bool,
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
                                is_field: false,
                                form,
                                methods: methods.clone(),
                            });
                        }
                        collect(schema, form, found);
                    }
                    Inner::Form(inner) => collect(&inner.schema, Some(inner), found),
                    Inner::Field(field) if field.has_methods() => found.push(Callable {
                        address: address(field.name()),
                        key: Some(field.name()),
                        kind: "field",
                        is_field: true,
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

            if !callable.is_field {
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

    /// Runs the method `method` of the component at `address`, with the values the browser sent
    /// for the form around it, if any. It returns the method's result and the values it changed
    /// in that form. `None` means the page has no such component or method.
    pub(crate) async fn call(
        &self,
        context: Context,
        address: &str,
        method: &str,
        arguments: Map<String, Value>,
        input: &Map<String, Value>,
    ) -> laravel::Result<Option<(Value, Map<String, Value>)>> {
        let Some(callable) = self
            .callables()
            .into_iter()
            .find(|callable| callable.address == address)
        else {
            return Ok(None);
        };
        let Some(method) = callable.methods.get(method) else {
            return Ok(None);
        };
        let state = match callable.form {
            Some(form) => form.submitted_state(&context, input).await?,
            None => FormState::default(),
        };

        let context = context.with_state(state.snapshot());
        let result = method.call(context.clone(), arguments).await?;
        let changes = match callable.form {
            Some(form) => form.changed_state(&state, context.state()),
            None => Map::new(),
        };

        Ok(Some((result, changes)))
    }
}
