use std::sync::Arc;

use laravel::str::Str;

use super::text::Content;
use super::{Component, ComponentSchema, CustomComponent, TextContent};
use crate::Context;
use crate::props::{Prop, Props};

/// A group of tab panels. Use `Tabs::default()` for a group without a label.
#[derive(Clone, Debug)]
pub struct Tabs {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Tabs);

impl Tabs {
    /// Sets the tabs, or a closure returning them from the current context.
    #[must_use]
    pub fn tabs<Kind>(self, tabs: impl Into<ComponentSchema<Kind>>) -> Self {
        self.schema(tabs)
    }

    /// Sets the initial tab's position, counting from 1.
    #[must_use]
    pub fn active_tab(mut self, position: impl Into<Prop<usize>>) -> Self {
        self.settings.active_tab = position.into();
        self
    }

    /// Stores the selected tab's key in the `tab` query parameter.
    #[must_use]
    pub fn persist_tab_in_query_string(self) -> Self {
        self.persist_tab_in_query_string_key("tab")
    }

    /// Stores the selected tab's key in this query parameter. A closure may return `None` to disable it.
    #[must_use]
    pub fn persist_tab_in_query_string_key(mut self, key: impl Into<Prop<Option<String>>>) -> Self {
        self.settings.query_string_key = key.into();
        self.settings.query_string_history = false;
        self
    }

    /// Adds a browser history entry when changing the query parameter instead of replacing it.
    #[must_use]
    pub fn persist_tab_in_query_string_history(mut self, history: bool) -> Self {
        self.settings.query_string_history = history;
        self
    }

    /// Stops storing the selected tab in the query string.
    #[must_use]
    pub fn without_tab_in_query_string(mut self) -> Self {
        self.settings.query_string_key = Prop::fixed(None);
        self.settings.query_string_history = false;
        self
    }

    /// Remembers the selected tab in local storage using the group's unique [`id()`](Self::id).
    #[must_use]
    pub fn persist_tab(mut self, persist: impl Into<Prop<bool>>) -> Self {
        self.settings.persist_tab = persist.into();
        self
    }

    /// Places the tabs beside their content instead of above it.
    #[must_use]
    pub fn vertical(mut self, vertical: impl Into<Prop<bool>>) -> Self {
        self.settings.vertical = vertical.into();
        self
    }

    /// Draws a card around the group. Defaults to true.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.settings.contained = contained.into();
        self
    }

    /// Scrolls overflowing horizontal tabs. Pass `false` to show a menu instead.
    #[must_use]
    pub fn scrollable(mut self, scrollable: impl Into<Prop<bool>>) -> Self {
        self.settings.scrollable = scrollable.into();
        self
    }

    /// Opens a tab when it receives focus instead of waiting for Enter or Space.
    #[must_use]
    pub fn activate_tab_on_focus(mut self, activate: impl Into<Prop<bool>>) -> Self {
        self.settings.activate_tab_on_focus = activate.into();
        self
    }
}

impl Default for Tabs {
    fn default() -> Self {
        Self {
            component: CustomComponent::new("tabs", ()),
            settings: Settings {
                label: Label::default(),
                active_tab: 1.into(),
                query_string_key: Prop::fixed(None),
                query_string_history: false,
                persist_tab: false.into(),
                vertical: false.into(),
                contained: true.into(),
                scrollable: true.into(),
                activate_tab_on_focus: false.into(),
            },
        }
    }
}

impl From<Tabs> for Component {
    fn from(tabs: Tabs) -> Self {
        let Tabs {
            mut component,
            settings,
        } = tabs;
        settings.label.infer_key(&mut component);
        let settings = Arc::new(settings);
        component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move { settings.props(&context).await }
            })
            .into()
    }
}

#[derive(Clone, Debug)]
struct Settings {
    label: Label,
    active_tab: Prop<usize>,
    query_string_key: Prop<Option<String>>,
    query_string_history: bool,
    persist_tab: Prop<bool>,
    vertical: Prop<bool>,
    contained: Prop<bool>,
    scrollable: Prop<bool>,
    activate_tab_on_focus: Prop<bool>,
}

impl Settings {
    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = self.label.props(context).await?;
        if self.active_tab.value() != Some(&1) {
            props = props.prop("activeTab", &self.active_tab, context).await?;
        }
        if self.query_string_key.value() != Some(&None) {
            props = props
                .prop("tabQueryStringKey", &self.query_string_key, context)
                .await?;
            if self.query_string_history {
                props = props.insert("tabQueryStringHistory", true);
            }
        }
        for (name, setting, default) in [
            ("persistTab", &self.persist_tab, false),
            ("vertical", &self.vertical, false),
            ("contained", &self.contained, true),
            ("scrollable", &self.scrollable, true),
            ("activateTabOnFocus", &self.activate_tab_on_focus, false),
        ] {
            if setting.value() != Some(&default) {
                props = props.prop(name, setting, context).await?;
            }
        }
        Ok(props)
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct Label {
    pub(super) content: Option<Content>,
    pub(super) hidden: Option<Prop<bool>>,
}

impl Label {
    pub(super) fn infer_key(&self, component: &mut CustomComponent) {
        if component.get_key().is_none()
            && let Some(Content::Plain(label)) = &self.content
            && let Some(label) = label.value()
        {
            let slug = label.ascii().slug();
            if !slug.is_empty() {
                let kind = component.get_kind();
                component.key = Some(match component.nested_state_path() {
                    Some(path) if !path.trim().is_empty() => format!("{slug}::{path}::{kind}"),
                    _ => format!("{slug}::{kind}"),
                });
            }
        }
    }

    pub(super) async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = match &self.content {
            Some(label) => label.render(Props::new(), "label", context).await?,
            None => Props::new().insert("label", ()),
        };
        if let Some(hidden) = &self.hidden {
            props = props.prop("hiddenLabel", hidden, context).await?;
        }
        Ok(props)
    }
}

macro_rules! label_builders {
    ($owner:ident) => {
        impl $owner {
            /// Creates the component with plain text, HTML, a closure or a string expression for its label.
            #[must_use]
            pub fn new<Kind>(label: impl Into<TextContent<Kind>>) -> Self {
                Self::default().label(label)
            }

            /// Replaces the label. Only a fixed plain label can supply the component's key.
            #[must_use]
            pub fn label<Kind>(mut self, label: impl Into<TextContent<Kind>>) -> Self {
                self.settings.label.content = Some(label.into().0);
                self
            }

            /// Removes the label.
            #[must_use]
            pub fn without_label(mut self) -> Self {
                self.settings.label.content = None;
                self
            }

            /// Hides the label visually without removing its accessible name.
            #[must_use]
            pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
                let hidden = hidden.into();
                self.settings.label.hidden = (hidden.value() != Some(&false)).then_some(hidden);
                self
            }
        }
    };
}
pub(super) use label_builders;

label_builders!(Tabs);
