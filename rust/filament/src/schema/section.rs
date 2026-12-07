use std::future::Future;
use std::sync::Arc;

use serde::Serialize;

use super::{Component, Inner, SchemaUsing};
use crate::Context;
use crate::forms::{AfterStateUpdated, Prop, Props, non_empty};

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    key: Option<String>,
    state_path: Option<String>,
    heading: Prop<String>,
    description: Prop<String>,
    schema: Vec<Component>,
    schema_using: Option<SchemaUsing>,
    after_state_updated: Option<AfterStateUpdated>,
    hidden: Prop<bool>,
    disabled: Prop<bool>,
}

impl Section {
    /// Creates a section with this heading.
    #[must_use]
    pub fn new(heading: impl Into<String>) -> Self {
        Self {
            key: None,
            state_path: None,
            heading: Prop::fixed(heading.into()),
            description: Prop::fixed(String::new()),
            schema: Vec::new(),
            schema_using: None,
            after_state_updated: None,
            hidden: Prop::fixed(false),
            disabled: Prop::fixed(false),
        }
    }

    /// Sets whether the section and everything inside it are hidden, as [`Component::hidden`]
    /// takes it: a `bool`, a closure, or an [`Expr`](crate::expr::Expr) that the browser follows
    /// as the user changes the form, such as `!state("has_company").is_true()`.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden = hidden.into();
        self
    }

    /// Sets whether the section shows, the opposite of [`Section::hidden`].
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.hidden = !visible.into();
        self
    }

    /// Sets whether every field inside the section is disabled, as [`Component::disabled`]
    /// takes it.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.disabled = disabled.into();
        self
    }

    /// Sets the heading: text, a closure that works it out from the [`Context`] each time the
    /// section renders, such as from another field's value, or an [`Expr`](crate::expr::Expr)
    /// that the browser follows.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.heading = heading.into();
        self
    }

    /// Sets the text shown under the heading, as [`Section::heading`] takes it. An empty
    /// description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        self.description = description.into();
        self
    }

    /// Sets the key that addresses the section and nests the keys of the components inside it,
    /// as [`Component::key`] does. A section only needs one to be rendered again on its own.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.key = Some(key.into());
        self
    }

    /// Nests the state of the fields inside the section under `path`, as
    /// [`Component::state_path`] does.
    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = Some(path.into());
        self
    }

    /// Sets the components inside the section. Components of different types need `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
        self
    }

    /// Works out the components inside the section from the [`Context`] each time the form
    /// renders, submits or runs a method, as [`Component::schema_using`] does. The values it
    /// reads come from the browser, so decide what the user may change from
    /// [`Context::request`], never from the form's state alone.
    #[must_use]
    pub fn schema_using<F, Fut, C>(mut self, schema: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<C>>> + Send + 'static,
        C: Into<Component>,
    {
        if let Inner::Node { schema_using, .. } = &*Component::new("section", ()).schema_using(schema).0 {
            self.schema_using.clone_from(schema_using);
        }
        self
    }

    /// Runs `hook` after a field inside the section changes, as
    /// [`Component::after_state_updated`] does.
    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_state_updated = Some(AfterStateUpdated::new(hook));
        self
    }
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        let component =
            if let (Some(heading), Some(description)) = (section.heading.value(), section.description.value()) {
                Component::new(
                    "section",
                    SectionProps {
                        heading: heading.clone(),
                        description: non_empty(description.clone()),
                    },
                )
            } else {
                let (heading, description) = (section.heading, section.description);

                Component::render_using("section", move |context: Context| {
                    let (heading, description) = (heading.clone(), description.clone());

                    async move {
                        Props::new()
                            .prop("heading", &heading, &context)
                            .await?
                            .prop_map("description", &description, &context, non_empty)
                            .await
                    }
                })
            };
        let mut component = component
            .schema(section.schema)
            .with_hidden(section.hidden)
            .with_disabled(section.disabled);

        if let Some(key) = section.key {
            component = component.key(key);
        }

        if let Some(path) = section.state_path {
            component = component.state_path(path);
        }

        if let Inner::Node {
            schema_using,
            after_state_updated,
            ..
        } = Arc::make_mut(&mut component.0)
        {
            *schema_using = section.schema_using;
            *after_state_updated = section.after_state_updated;
        }

        component
    }
}

#[derive(Serialize)]
struct SectionProps {
    heading: String,
    description: Option<String>,
}
