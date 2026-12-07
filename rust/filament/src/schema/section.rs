use std::future::Future;
use std::sync::Arc;

use serde::Serialize;

use super::{Component, Inner, SchemaUsing};
use crate::Context;
use crate::forms::{AfterStateUpdated, Prop, non_empty};

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    key: Option<String>,
    state_path: Option<String>,
    heading: Prop<String>,
    description: Prop<Option<String>>,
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
            description: Prop::fixed(None),
            schema: Vec::new(),
            schema_using: None,
            after_state_updated: None,
            hidden: Prop::fixed(false),
            disabled: Prop::fixed(false),
        }
    }

    /// Hides the section and everything inside it, as [`Component::hidden`] does.
    #[must_use]
    pub fn hidden(mut self) -> Self {
        self.hidden = Prop::fixed(true);
        self
    }

    /// Hides the section and everything inside it when `hidden` returns `true`, as
    /// [`Component::hidden_using`] does.
    #[must_use]
    pub fn hidden_using<F, Fut>(mut self, hidden: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.hidden = Prop::using(hidden);
        self
    }

    /// Shows the section only when `visible` returns `true`, as [`Component::visible_using`]
    /// does.
    #[must_use]
    pub fn visible_using<F, Fut>(mut self, visible: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.hidden = Prop::using(move |context| {
            let visible = visible(context);
            async move { visible.await.map(|visible| !visible) }
        });
        self
    }

    /// Disables every field inside the section, as [`Component::disabled`] does.
    #[must_use]
    pub fn disabled(mut self) -> Self {
        self.disabled = Prop::fixed(true);
        self
    }

    /// Disables every field inside the section when `disabled` returns `true`, as
    /// [`Component::disabled_using`] does.
    #[must_use]
    pub fn disabled_using<F, Fut>(mut self, disabled: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.disabled = Prop::using(disabled);
        self
    }

    /// Works out the heading from the [`Context`] each time the section renders, such as from
    /// another field's value.
    #[must_use]
    pub fn heading_using<F, Fut>(mut self, heading: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.heading = Prop::using(heading);
        self
    }

    /// Sets the text shown under the heading. An empty description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<String>) -> Self {
        self.description = Prop::fixed(non_empty(description.into()));
        self
    }

    /// Works out the text shown under the heading from the [`Context`] each time the section
    /// renders. An empty description is left out.
    #[must_use]
    pub fn description_using<F, Fut>(mut self, description: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.description = Prop::using_map(description, non_empty);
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
                        description: description.clone(),
                    },
                )
            } else {
                let (heading, description) = (section.heading, section.description);

                Component::render_using("section", move |context: Context| {
                    let (heading, description) = (heading.clone(), description.clone());

                    async move {
                        Ok(SectionProps {
                            heading: heading.resolve(&context).await?,
                            description: description.resolve(&context).await?,
                        })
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
    #[serde(skip_serializing_if = "Option::is_none")]
    description: Option<String>,
}
