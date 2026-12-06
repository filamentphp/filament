use std::future::Future;

use serde::Serialize;

use super::{Component, Inner, SchemaUsing};
use crate::Context;
use crate::forms::{AfterStateUpdated, Prop, non_empty};

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    key: Option<String>,
    state_path: Option<String>,
    heading: String,
    description: Option<String>,
    schema: Vec<Component>,
    schema_using: Option<SchemaUsing>,
    after_state_updated: Option<AfterStateUpdated>,
    hidden: Prop<bool>,
    disabled: Prop<bool>,
}

impl Section {
    /// Creates a section with this heading.
    #[must_use]
    pub fn make(heading: impl Into<String>) -> Self {
        Self {
            key: None,
            state_path: None,
            heading: heading.into(),
            description: None,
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

    /// Sets the text shown under the heading. An empty description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<String>) -> Self {
        self.description = non_empty(description.into());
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
}

impl Section {
    /// Works out the components inside the section from the [`Context`] each time the form
    /// renders, submits or runs a method, as [`Component::schema_using`] does. The values it
    /// reads come from the browser, so decide what the user may change from
    /// [`Context::request`], never from the form's values alone.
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

#[derive(Serialize)]
struct SectionProps {
    heading: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    description: Option<String>,
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        let mut component = Component::new(
            "section",
            SectionProps {
                heading: section.heading,
                description: section.description,
            },
        )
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
        } = std::sync::Arc::make_mut(&mut component.0)
        {
            *schema_using = section.schema_using;
            *after_state_updated = section.after_state_updated;
        }

        component
    }
}
