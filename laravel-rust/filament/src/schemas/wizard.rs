mod step;

use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::str::Str;
use serde_json::{Map, Value};

use super::text::Content;
use super::{Component, CustomComponent, Inner, Method, Schema, TextContent};
use crate::actions::Action;
use crate::forms::{CallbackFuture, ContentSlot};
use crate::props::{Prop, Props};
use crate::{Color, Context};
pub use step::Step;
pub(super) use step::ValidationHooks;

/// An array or vector of steps, or a callback returning them. `Kind` is inferred.
#[derive(Debug)]
pub struct WizardSteps<Kind>(pub(crate) Prop<Schema>, PhantomData<fn() -> Kind>);

impl<Steps: Into<Vec<Step>>> From<Steps> for WizardSteps<()> {
    fn from(steps: Steps) -> Self {
        Self(Prop::fixed(Schema::new(steps.into())), PhantomData)
    }
}

impl<F, Fut, Steps> From<F> for WizardSteps<(Fut, Steps)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Steps>> + Send + 'static,
    Steps: Into<Vec<Step>>,
{
    fn from(callback: F) -> Self {
        Self(
            Prop::from(move |context| {
                let steps = callback(context);
                async move { Ok(Schema::new(steps.await?.into())) }
            }),
            PhantomData,
        )
    }
}

/// A closure taking the default action, or an async closure taking the context and action.
/// `Kind` is inferred.
#[derive(Debug)]
pub struct WizardActionCustomizer<Kind>(Customize, PhantomData<fn() -> Kind>);

impl<F: Fn(Action) -> Action + Send + Sync + 'static> From<F> for WizardActionCustomizer<Action> {
    fn from(customize: F) -> Self {
        Self(Customize::Fixed(Arc::new(customize)), PhantomData)
    }
}

impl<F, Fut> From<F> for WizardActionCustomizer<(Context, Action)>
where
    F: Fn(Context, Action) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Action>> + Send + 'static,
{
    fn from(customize: F) -> Self {
        Self(
            Customize::Dynamic(Arc::new(move |context, action| {
                Box::pin(customize(context, action))
            })),
            PhantomData,
        )
    }
}

#[derive(Clone)]
enum Customize {
    Fixed(Arc<dyn Fn(Action) -> Action + Send + Sync>),
    Dynamic(Arc<dyn Fn(Context, Action) -> CallbackFuture<Action> + Send + Sync>),
}

impl fmt::Debug for Customize {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Customize").finish_non_exhaustive()
    }
}

/// Groups a form's fields into steps. Next validates one step; only submission saves the form.
#[derive(Clone, Debug)]
pub struct Wizard {
    component: CustomComponent,
    settings: Settings,
    previous: Option<Customize>,
    next: Option<Customize>,
}

crate::__persistence_component_builders!(Wizard);
crate::component_builders!(@layout Wizard);
crate::component_builders!(@state Wizard);

impl Wizard {
    /// Creates a wizard with fixed steps or a callback that resolves them from the form draft.
    #[must_use]
    pub fn new<Kind>(steps: impl Into<WizardSteps<Kind>>) -> Self {
        Self::from_schema(steps.into().0)
    }

    pub(crate) fn from_schema(steps: Prop<Schema>) -> Self {
        let mut component = CustomComponent::new("wizard", ()).with_item_context();
        component.schema = steps;
        Self {
            component,
            settings: Settings {
                label: None,
                start: 1.into(),
                query_key: None,
                skippable: false.into(),
                contained: true.into(),
                hidden_header: false.into(),
                uses_form_actions: false,
            },
            previous: None,
            next: None,
        }
    }

    /// Replaces all steps, including a previous callback.
    #[must_use]
    pub fn steps<Kind>(mut self, steps: impl Into<WizardSteps<Kind>>) -> Self {
        self.component.schema = steps.into().0;
        self
    }

    /// Sets the wizard's child schema, which consists only of steps.
    #[must_use]
    pub fn schema<Kind>(self, steps: impl Into<WizardSteps<Kind>>) -> Self {
        self.steps(steps)
    }

    /// Sets the accessible label for the step list. HTML supplies plain text.
    #[must_use]
    pub fn label<Kind>(mut self, label: impl Into<TextContent<Kind>>) -> Self {
        self.settings.label = Some(label.into().0);
        self
    }

    /// Restores the default label.
    #[must_use]
    pub fn without_label(mut self) -> Self {
        self.settings.label = None;
        self
    }

    /// Starts at this one-based position among the visible steps. Defaults to the first.
    #[must_use]
    pub fn start_on_step(mut self, step: impl Into<Prop<usize>>) -> Self {
        self.settings.start = step.into();
        self
    }

    /// Allows free navigation, skipping step validation and hooks but not final validation.
    #[must_use]
    pub fn skippable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.skippable = condition.into();
        self
    }

    /// Remembers the current step in the `step` query parameter.
    #[must_use]
    pub fn persist_step_in_query_string(self) -> Self {
        self.persist_step_in_query_string_key("step")
    }

    /// Remembers the current step in the named query parameter.
    #[must_use]
    pub fn persist_step_in_query_string_key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.settings.query_key = Some(key.into());
        self
    }

    /// Stops remembering the step in the URL.
    #[must_use]
    pub fn without_step_in_query_string(mut self) -> Self {
        self.settings.query_key = None;
        self
    }

    /// Draws the wizard as a card. Defaults to true outside an action.
    #[must_use]
    pub fn contained(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.contained = condition.into();
        self
    }

    /// Hides the list of steps, leaving the navigation buttons.
    #[must_use]
    pub fn hidden_header(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.hidden_header = condition.into();
        self
    }

    /// Customizes the Next action, replacing any earlier customization.
    #[must_use]
    pub fn next_action<Kind>(mut self, customize: impl Into<WizardActionCustomizer<Kind>>) -> Self {
        self.next = Some(customize.into().0);
        self
    }

    /// Restores the default Next action.
    #[must_use]
    pub fn without_next_action(mut self) -> Self {
        self.next = None;
        self
    }

    /// Customizes the Previous action, replacing any earlier customization.
    #[must_use]
    pub fn previous_action<Kind>(
        mut self,
        customize: impl Into<WizardActionCustomizer<Kind>>,
    ) -> Self {
        self.previous = Some(customize.into().0);
        self
    }

    /// Restores the default Previous action.
    #[must_use]
    pub fn without_previous_action(mut self) -> Self {
        self.previous = None;
        self
    }

    /// Sets content such as a submit action on the last step.
    #[must_use]
    pub fn submit_action<Kind>(mut self, action: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("submitAction", action.into().0, false);
        self
    }

    /// Removes the last step's submit content.
    #[must_use]
    pub fn without_submit_action(mut self) -> Self {
        self.component = self.component.without_slot("submitAction");
        self
    }

    /// Sets content such as a cancel action on the first step.
    #[must_use]
    pub fn cancel_action<Kind>(mut self, action: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("cancelAction", action.into().0, false);
        self
    }

    /// Removes the first step's cancel content.
    #[must_use]
    pub fn without_cancel_action(mut self) -> Self {
        self.component = self.component.without_slot("cancelAction");
        self
    }

    pub(crate) fn uses_form_actions(mut self) -> Self {
        self.settings.uses_form_actions = true;
        self
    }
}

impl Default for Wizard {
    fn default() -> Self {
        Self::new([])
    }
}

impl From<Wizard> for Component {
    fn from(wizard: Wizard) -> Self {
        let Wizard {
            mut component,
            settings,
            previous,
            next,
        } = wizard;
        if component.key.is_none() {
            let slug = match &settings.label {
                Some(Content::Plain(label)) => label
                    .value()
                    .map(|text| text.ascii().slug())
                    .filter(|slug| !slug.is_empty()),
                _ => None,
            };
            component.key = Some(component_key(&component, slug.as_deref()));
        }
        let skippable = settings.skippable.clone();
        let advance = Method::write(move |context, arguments| {
            next_step(context, arguments, skippable.clone())
        })
        .settle_updates(true);
        for (name, action, customize) in [
            (
                "previousAction",
                Action::new("previous")
                    .label(Prop::translated(
                        "filament-schemas::components.wizard.actions.previous_step.label",
                    ))
                    .color(Color::Gray),
                previous,
            ),
            (
                "nextAction",
                Action::new("next")
                    .label(Prop::translated(
                        "filament-schemas::components.wizard.actions.next_step.label",
                    ))
                    .action(advance),
                next,
            ),
        ] {
            let nested = component
                .nested_state_path()
                .is_some_and(|path| !path.is_empty());
            let schema = match customize {
                None => Prop::fixed(Schema::new([action])),
                Some(Customize::Fixed(customize)) => Prop::fixed(Schema::new([customize(action)])),
                Some(Customize::Dynamic(customize)) => Prop::from(move |context: Context| {
                    let context = if nested {
                        context.in_parent_container()
                    } else {
                        context
                    };
                    let action = customize(context, action.clone());
                    async move { Ok(Schema::new([action.await?])) }
                }),
            };
            let mut slot = CustomComponent::content_slot(name, schema)
                .state_path("")
                .with_item_context();
            slot.field_restriction = Some("wizard navigation actions");
            component.slots.push(slot.into());
        }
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
    label: Option<Content>,
    start: Prop<usize>,
    query_key: Option<Prop<String>>,
    skippable: Prop<bool>,
    contained: Prop<bool>,
    hidden_header: Prop<bool>,
    uses_form_actions: bool,
}

impl Settings {
    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new();
        if let Some(label) = &self.label {
            props = label_prop(props, label, context).await?;
        }
        if self.start.value() != Some(&1) {
            props = props.prop("startStep", &self.start, context).await?;
        }
        if let Some(key) = &self.query_key {
            props = props.prop("stepQueryStringKey", key, context).await?;
        }
        for (name, value, default) in [
            ("skippable", &self.skippable, false),
            ("contained", &self.contained, true),
            ("hiddenHeader", &self.hidden_header, false),
        ] {
            if value.value() != Some(&default) {
                props = props.prop(name, value, context).await?;
            }
        }
        if self.uses_form_actions {
            props = props.insert("usesFormActions", true);
        }
        Ok(props)
    }
}

async fn label_prop(props: Props, label: &Content, context: &Context) -> laravel::Result<Props> {
    match label {
        Content::Plain(label) => props.prop("label", label, context).await,
        Content::Html(label) => {
            props
                .prop_map("label", label, context, |html| html.plain().to_owned())
                .await
        }
    }
}

fn component_key(component: &CustomComponent, slug: Option<&str>) -> String {
    let path = component
        .nested_state_path()
        .filter(|path| !path.is_empty());
    [slug, path, Some(component.kind.as_str())]
        .into_iter()
        .flatten()
        .collect::<Vec<_>>()
        .join("::")
}

async fn next_step(
    context: Context,
    arguments: Map<String, Value>,
    skippable: Prop<bool>,
) -> laravel::Result<bool> {
    let Some(form) = &context.writing_form else {
        return Ok(false);
    };
    let tree = &form.tree;
    let Some(wizard) = form
        .index
        .and_then(|index| tree.entries[index].parent)
        .and_then(|slot| tree.entries[slot].parent)
    else {
        return Ok(false);
    };
    let mut steps = Vec::new();
    for &index in &tree.entries[wizard].children {
        let entry = &tree.entries[index];
        if let Some(component) = &entry.component
            && let Inner::Node(node) = &*component.0
            && let Some(hooks) = &node.step
            && !tree
                .hidden_disabled(index, &context, context.state())
                .await?
                .0
        {
            steps.push((index, hooks));
        }
    }
    let Some(current) = arguments
        .get("currentStepIndex")
        .and_then(Value::as_u64)
        .and_then(|index| usize::try_from(index).ok())
    else {
        return Ok(false);
    };
    if current >= steps.len().saturating_sub(1) {
        return Ok(false);
    }
    let (index, hooks) = steps[current];
    let Some(key) = tree.entries[index].key.as_deref() else {
        return Ok(false);
    };
    if arguments.get("currentStepKey").and_then(Value::as_str) != Some(key) {
        return Ok(false);
    }
    if skippable.resolve(&tree.at(&context, wizard)).await? {
        return Ok(true);
    }
    let here = tree.at(&context, index);
    if let Some(before) = &hooks.before {
        before(here.clone()).await?;
    }
    here.validate_schema(key).await?;
    if let Some(after) = &hooks.after {
        after(here).await?;
    }
    Ok(true)
}
