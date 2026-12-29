use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::str::Str;

use super::{component_key, label_prop};
use crate::Context;
use crate::forms::CallbackFuture;
use crate::props::{Prop, Props, non_empty};
use crate::schemas::text::Content;
use crate::schemas::{Component, CustomComponent, TextContent};

/// One step of a [`Wizard`](super::Wizard). Its fields belong to the enclosing form.
#[derive(Clone, Debug)]
pub struct Step {
    component: CustomComponent,
    title: String,
    label: Option<Content>,
    hidden_label: Prop<bool>,
    description: Prop<String>,
    icon: Prop<String>,
    completed_icon: Prop<String>,
    hooks: ValidationHooks,
}

crate::component_builders!(Step);

impl Step {
    /// Creates a step whose initial label also supplies its default key.
    #[must_use]
    pub fn new(label: impl Into<String>) -> Self {
        Self {
            component: CustomComponent::new("wizard-step", ()).with_item_context(),
            title: label.into(),
            label: None,
            hidden_label: false.into(),
            description: "".into(),
            icon: "".into(),
            completed_icon: "".into(),
            hooks: ValidationHooks::default(),
        }
    }

    /// Changes the label without changing the step's key. HTML supplies plain text.
    #[must_use]
    pub fn label<Kind>(mut self, label: impl Into<TextContent<Kind>>) -> Self {
        self.label = Some(label.into().0);
        self
    }

    /// Restores the initial label.
    #[must_use]
    pub fn without_label(mut self) -> Self {
        self.label = None;
        self
    }

    /// Visually hides the step label.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden_label = hidden.into();
        self
    }

    /// Sets a short description. Empty text clears it.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        self.description = description.into();
        self
    }

    /// Replaces the step number with an icon. An empty name restores the number.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.icon = icon.into();
        self
    }

    /// Changes the icon shown after this step. An empty name restores the check mark.
    #[must_use]
    pub fn completed_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.completed_icon = icon.into();
        self
    }

    /// Runs before Next validates this step. Return `Err(context.halt())` to stay here.
    #[must_use]
    pub fn before_validation<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.before = Some(Arc::new(move |context| Box::pin(hook(context))));
        self
    }

    /// Removes the before-validation hook.
    #[must_use]
    pub fn without_before_validation(mut self) -> Self {
        self.hooks.before = None;
        self
    }

    /// Runs after this step passes validation on Next, before advancing.
    #[must_use]
    pub fn after_validation<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.after = Some(Arc::new(move |context| Box::pin(hook(context))));
        self
    }

    /// Removes the after-validation hook.
    #[must_use]
    pub fn without_after_validation(mut self) -> Self {
        self.hooks.after = None;
        self
    }
}

impl From<Step> for Component {
    fn from(step: Step) -> Self {
        let Step {
            mut component,
            title,
            label,
            hidden_label,
            description,
            icon,
            completed_icon,
            hooks,
        } = step;
        if component.key.is_none() {
            component.key = Some(component_key(&component, Some(&title.ascii().slug())));
        }
        component.step = Some(Box::new(hooks));
        let label = label.unwrap_or_else(|| Content::Plain(title.into()));
        component
            .props(move |context: Context| {
                let label = label.clone();
                let hidden_label = hidden_label.clone();
                let text = [
                    ("description", description.clone()),
                    ("icon", icon.clone()),
                    ("completedIcon", completed_icon.clone()),
                ];
                async move {
                    let mut props = label_prop(Props::new(), &label, &context).await?;
                    if hidden_label.value() != Some(&false) {
                        props = props.prop("hiddenLabel", &hidden_label, &context).await?;
                    }
                    for (name, value) in text {
                        if value.value().is_none_or(|text| !text.is_empty()) {
                            props = props.prop_map(name, &value, &context, non_empty).await?;
                        }
                    }
                    Ok(props)
                }
            })
            .into()
    }
}

type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

#[derive(Clone, Default)]
pub(in crate::schemas) struct ValidationHooks {
    pub(super) before: Option<Hook>,
    pub(super) after: Option<Hook>,
}

impl fmt::Debug for ValidationHooks {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ValidationHooks")
            .finish_non_exhaustive()
    }
}
