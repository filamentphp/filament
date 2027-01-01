use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::str;
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::{CallbackFuture, DEFAULT_MAX_ITEMS_FOR_PROCESSING, Field, Limit, join};
use crate::actions::Action;
use crate::props::Prop;
use crate::schemas::{Button, Component, CustomComponent, InvalidArguments, Method};
use crate::{Color, Context};

/// The names of the methods that change a field's items.
pub(super) const ADD: &str = "add";
pub(super) const DELETE: &str = "delete";
pub(super) const CLONE: &str = "clone";
pub(super) const REORDER: &str = "reorder";

/// The repeater's buttons. The repeater's own come first, then each item's, in the order they
/// appear on it.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
pub(crate) enum RepeaterAction {
    /// Appends an item.
    Add,
    /// Collapses every item, in the browser.
    CollapseAll,
    /// Expands every item, in the browser.
    ExpandAll,
    /// Moves an item to where the user drags it.
    Reorder,
    /// Moves an item toward the start.
    MoveUp,
    /// Moves an item toward the end.
    MoveDown,
    /// Copies an item.
    Clone,
    /// Removes an item.
    Delete,
    /// Collapses an item, in the browser.
    Collapse,
    /// Expands an item, in the browser.
    Expand,
    /// Inserts an item after this one.
    AddBetween,
    /// Edits an item in a modal.
    Edit,
}

impl RepeaterAction {
    pub(super) fn name(self) -> &'static str {
        match self {
            Self::Add => "add",
            Self::CollapseAll => "collapseAll",
            Self::ExpandAll => "expandAll",
            Self::Reorder => "reorder",
            Self::MoveUp => "moveUp",
            Self::MoveDown => "moveDown",
            Self::Clone => "clone",
            Self::Delete => "delete",
            Self::Collapse => "collapse",
            Self::Expand => "expand",
            Self::AddBetween => "addBetween",
            Self::Edit => "edit",
        }
    }

    /// The button's default label, except the add button's, which follows the repeater's.
    pub(super) fn label(self) -> &'static str {
        match self {
            Self::Add => "filament-forms::components.repeater.actions.add.label",
            Self::CollapseAll => "filament-forms::components.repeater.actions.collapse_all.label",
            Self::ExpandAll => "filament-forms::components.repeater.actions.expand_all.label",
            Self::Reorder => "filament-forms::components.repeater.actions.reorder.label",
            Self::MoveUp => "filament-forms::components.repeater.actions.move_up.label",
            Self::MoveDown => "filament-forms::components.repeater.actions.move_down.label",
            Self::Clone => "filament-forms::components.repeater.actions.clone.label",
            Self::Delete => "filament-forms::components.repeater.actions.delete.label",
            Self::Collapse => "filament-forms::components.repeater.actions.collapse.label",
            Self::Expand => "filament-forms::components.repeater.actions.expand.label",
            Self::AddBetween => "filament-forms::components.repeater.actions.add_between.label",
            Self::Edit => "filament-forms::components.builder.actions.edit.label",
        }
    }

    /// The method that customizes the button and the setting that hides it.
    fn methods(self) -> (&'static str, &'static str) {
        match self {
            Self::Add => ("add_action", "addable(false)"),
            Self::CollapseAll => ("collapse_all_action", "collapsible(false)"),
            Self::ExpandAll => ("expand_all_action", "collapsible(false)"),
            Self::Reorder => ("reorder_action", "reorderable(false)"),
            Self::MoveUp => ("move_up_action", "reorderable_with_buttons(false)"),
            Self::MoveDown => ("move_down_action", "reorderable_with_buttons(false)"),
            Self::Clone => ("clone_action", "cloneable(false)"),
            Self::Delete => ("delete_action", "deletable(false)"),
            Self::Collapse => ("collapse_action", "collapsible(false)"),
            Self::Expand => ("expand_action", "collapsible(false)"),
            Self::AddBetween => ("add_between_action", "add_between(false)"),
            Self::Edit => ("edit_action", "block_previews(false)"),
        }
    }

    /// Whether the button belongs to each item rather than the repeater.
    fn is_item(self) -> bool {
        !matches!(self, Self::Add | Self::CollapseAll | Self::ExpandAll)
    }

    /// Whether the browser handles the button without calling the server.
    fn runs_in_browser(self) -> bool {
        matches!(
            self,
            Self::Collapse | Self::Expand | Self::CollapseAll | Self::ExpandAll
        )
    }
}

#[derive(Clone)]
pub(super) struct Customize(
    Arc<dyn Fn(Context, Action) -> CallbackFuture<Component> + Send + Sync>,
);

impl Customize {
    pub(super) fn apply(&self, context: Context, action: Action) -> CallbackFuture<Component> {
        (self.0)(context, action)
    }
}

impl fmt::Debug for Customize {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Customize").finish_non_exhaustive()
    }
}

/// A customization of a default button of a repeater or key-value field, passed to methods such
/// as [`Repeater::delete_action`](crate::forms::Repeater::delete_action).
///
/// Pass a closure that receives the default [`Action`] and returns it, such as
/// `|action: Action| action.label("Remove")`. When the customization reads the form or
/// replaces the button, pass an async closure that also receives the [`Context`], such as
/// `|context: Context, action: Action| async move { Ok(action.label(…)) }`, and returns the
/// action or another component. `true` restores the default button. `Kind` is inferred.
pub struct RepeaterActionCustomizer<Kind>(ActionCustomization, PhantomData<fn() -> Kind>);

/// What a [`RepeaterActionCustomizer`] does to its default button.
#[derive(Clone, Debug)]
pub(super) enum ActionCustomization {
    /// Restores the default button.
    Default,
    /// Removes the button, which startup rejects in favour of the setting that hides it.
    Removed,
    Customized(Customize),
}

impl<Kind> RepeaterActionCustomizer<Kind> {
    pub(super) fn into_customization(self) -> ActionCustomization {
        self.0
    }
}

impl<Kind> fmt::Debug for RepeaterActionCustomizer<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}

impl From<bool> for RepeaterActionCustomizer<bool> {
    fn from(default: bool) -> Self {
        Self(
            if default {
                ActionCustomization::Default
            } else {
                ActionCustomization::Removed
            },
            PhantomData,
        )
    }
}

impl<F: Fn(Action) -> Action + Send + Sync + 'static> From<F> for RepeaterActionCustomizer<Action> {
    fn from(customize: F) -> Self {
        Self(
            ActionCustomization::Customized(Customize(Arc::new(move |_, action| {
                let component = Component::from(customize(action));
                Box::pin(async move { Ok(component) })
            }))),
            PhantomData,
        )
    }
}

impl<F, Fut, C> From<F> for RepeaterActionCustomizer<(Context, Action)>
where
    F: Fn(Context, Action) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<C>> + Send + 'static,
    C: Into<Component>,
{
    fn from(customize: F) -> Self {
        Self(
            ActionCustomization::Customized(Customize(Arc::new(move |context, action| {
                let future = customize(context, action);
                Box::pin(async move { future.await.map(Into::into) })
            }))),
            PhantomData,
        )
    }
}

macro_rules! action_builder {
    ($name:ident, $operation:ident, $button:literal $(, $owner:ident)?) => {
        #[doc = concat!("Customizes the ", $button, " button with a closure that receives the default action and returns it, or an async closure that also receives the [`Context`] and returns the action or another component. Calling it again replaces an earlier customization, and `true` restores the default button.")]
        #[must_use]
        pub fn $name<Kind>(
            mut self,
            customize: impl Into<$crate::forms::RepeaterActionCustomizer<Kind>>,
        ) -> Self {
            self.$($owner.)?item_actions.customize(
                $crate::forms::item_actions::RepeaterAction::$operation,
                customize.into(),
            );
            self
        }
    };
}
pub(super) use action_builder;

/// The customized buttons of a field with items, and the settings that allow each operation.
#[derive(Clone, Debug)]
pub(super) struct ItemActions {
    customized: BTreeMap<RepeaterAction, Customize>,
    /// Buttons given `false`, which startup rejects.
    removed: Vec<RepeaterAction>,
    pub(super) addable: Prop<bool>,
    pub(super) add_between: Prop<bool>,
    pub(super) deletable: Prop<bool>,
    pub(super) cloneable: Prop<bool>,
}

impl Default for ItemActions {
    fn default() -> Self {
        Self {
            customized: BTreeMap::new(),
            removed: Vec::new(),
            addable: Prop::fixed(true),
            add_between: Prop::fixed(false),
            deletable: Prop::fixed(true),
            cloneable: Prop::fixed(false),
        }
    }
}

impl ItemActions {
    pub(super) fn customize<Kind>(
        &mut self,
        operation: RepeaterAction,
        customizer: RepeaterActionCustomizer<Kind>,
    ) {
        self.customized.remove(&operation);
        self.removed.retain(|removed| *removed != operation);
        match customizer.0 {
            ActionCustomization::Default => {}
            ActionCustomization::Removed => self.removed.push(operation),
            ActionCustomization::Customized(customize) => {
                self.customized.insert(operation, customize);
            }
        }
    }

    pub(super) fn has_customized(&self) -> bool {
        !self.customized.is_empty()
    }

    /// Reports the buttons given `false`.
    pub(super) fn problems(&self) -> Vec<String> {
        self.removed
            .iter()
            .map(|action| {
                let (method, setting) = action.methods();
                format!(
                    "its {method}() is false, which can't remove the button; use {setting} to hide it, or true to restore the default"
                )
            })
            .collect()
    }
}

/// Works out a button's label beside the field, for a button that renders inside a slot.
pub(super) type ButtonLabel = Arc<dyn Fn(Context) -> CallbackFuture<Prop<String>> + Send + Sync>;
pub(super) type PrepareButton =
    Arc<dyn Fn(Context, Action) -> CallbackFuture<Action> + Send + Sync>;

/// The buttons and methods that change the items of a field with an item schema.
pub(super) trait HasItemActions: Field {
    fn item_actions(&self) -> &ItemActions;

    fn item_permissions(&self) -> ItemPermissions;

    fn button_label(&self, operation: RepeaterAction) -> ButtonLabel;

    /// Operations that always use a slot rather than the local button.
    fn server_buttons(&self) -> &'static [RepeaterAction] {
        &[]
    }

    fn prepare_button(
        &self,
        _: &Context,
        _: RepeaterAction,
        _: Option<String>,
    ) -> Option<PrepareButton> {
        None
    }

    fn item_guard(&self, _: RepeaterAction) -> Option<Prop<bool>> {
        None
    }

    fn extra_actions(&self, _: &Context) -> Option<Prop<Vec<Action>>> {
        None
    }

    /// Whether deleting the last item leaves an empty one.
    fn keeps_item(&self) -> bool {
        false
    }

    /// The most items a valid value holds, at which nothing more can be added.
    fn max_items(&self) -> Prop<Option<u32>> {
        Prop::fixed(None)
    }

    fn action_slots(
        &self,
        context: &Context,
        item: Option<(&str, usize, usize)>,
    ) -> Vec<Component> {
        let mut buttons = self
            .item_actions()
            .customized
            .iter()
            .map(|(operation, configure)| (*operation, Some(configure.clone())))
            .collect::<BTreeMap<_, _>>();
        for operation in self.server_buttons() {
            buttons.entry(*operation).or_default();
        }
        let mut slots: Vec<_> = buttons
            .into_iter()
            .filter(|(operation, _)| operation.is_item() == item.is_some())
            .map(|(operation, configure)| self.action_slot(context, operation, configure, item))
            .collect();
        if item.is_some()
            && let Some(actions) = self.extra_actions(context)
            && !actions.value().is_some_and(Vec::is_empty)
        {
            slots.push(
                CustomComponent::new("slot", json!({"slot":"extraItemActions"}))
                    .key("@extraItemActions")
                    .with_item_context()
                    .schema(move |context: Context| {
                        let actions = actions.clone();
                        async move {
                            Ok(actions
                                .resolve(&context)
                                .await?
                                .into_iter()
                                .map(|action| action.link().into())
                                .collect::<Vec<Component>>())
                        }
                    })
                    .into(),
            );
        }
        slots
    }

    fn action_slot(
        &self,
        context: &Context,
        operation: RepeaterAction,
        configure: Option<Customize>,
        item: Option<(&str, usize, usize)>,
    ) -> Component {
        let slot = format!("{}Button", operation.name());
        let scope = context.scope();
        let disabled = item.is_some_and(|(_, position, count)| match operation {
            RepeaterAction::MoveUp => position == 0,
            RepeaterAction::MoveDown => position + 1 == count,
            _ => false,
        });
        let key = item.map(|(key, _, _)| key.to_owned());
        let prepare = self
            .prepare_button(context, operation, key.clone())
            .unwrap_or_else(|| {
                let method = self.button_method(context, operation, key);
                Arc::new(move |_, action| {
                    let action = action.repeater_action(method.clone(), operation.name());
                    Box::pin(async move { Ok(action) })
                })
            });
        let item_button = item.is_some() && operation != RepeaterAction::AddBetween;
        let label = self.button_label(operation);
        CustomComponent::new("slot", json!({"slot":slot}))
            .key(format!("@{slot}"))
            .with_item_context()
            .schema(move |context: Context| {
                let field = scope(&context);
                let label = Arc::clone(&label);
                let prepare = Arc::clone(&prepare);
                let configure = configure.clone();
                async move {
                    let mut action = Action::new("button").label(label(field.clone()).await?);
                    if !operation.runs_in_browser() {
                        action = action.disabled(disabled);
                    }
                    // Customizations start from the look of the item's built-in buttons, which show
                    // the item's default icon. A trigger they set wins.
                    if item_button {
                        action = action
                            .color(if operation == RepeaterAction::Delete {
                                Color::Danger
                            } else {
                                Color::Gray
                            })
                            .default_trigger(
                                Button::new()
                                    .outlined(operation != RepeaterAction::Reorder)
                                    .hidden_label(true),
                            );
                    }
                    let action = prepare(field, action).await?;
                    Ok(vec![match configure {
                        Some(configure) => configure.0(context, action).await?,
                        None => action.into(),
                    }])
                }
            })
            .into()
    }

    fn button_method(
        &self,
        context: &Context,
        operation: RepeaterAction,
        item: Option<String>,
    ) -> Method {
        let method = match operation {
            // Collapsing happens in the browser, which never calls this handler.
            _ if operation.runs_in_browser() => {
                return Method::write(|_: Context, _: Map<String, Value>| async { Ok(false) });
            }
            RepeaterAction::Add | RepeaterAction::AddBetween => self.add(),
            RepeaterAction::Reorder | RepeaterAction::MoveUp | RepeaterAction::MoveDown => {
                self.reorder()
            }
            RepeaterAction::Clone => self.clone_item(),
            _ => self.delete(),
        };
        let scope = context.scope();
        let path = self.path();
        let identity = self.item_identity().map(ToOwned::to_owned);
        Method::write(move |context: Context, arguments: Map<String, Value>| {
            let field = scope(&context);
            let path = path(&field);
            let (method, item, identity) = (method.clone(), item.clone(), identity.clone());
            async move {
                let before = field.state().snapshot();
                let mut parameters = Map::new();
                if let Some(item) = item {
                    // A form changes the method input to its validated data. Its fields
                    // must never supply or override the opening record selector.
                    let arguments = if context.is_handoff() {
                        context.arguments()
                    } else {
                        &arguments
                    };
                    if let Some(identity) = identity.as_deref()
                        && arguments
                            .get("identity")
                            .is_some_and(|expected| *expected != context.get(identity))
                    {
                        return Err(changed_item(&context));
                    }
                    // The browser can move a block past hidden siblings in one step.
                    let operation =
                        if matches!(operation, RepeaterAction::MoveUp | RepeaterAction::MoveDown)
                            && identity.as_deref() == Some("type")
                            && arguments.contains_key("items")
                        {
                            RepeaterAction::Reorder
                        } else {
                            operation
                        };
                    match operation {
                        RepeaterAction::AddBetween => {
                            parameters.insert("after".to_owned(), Value::String(item));
                        }
                        RepeaterAction::Reorder => {
                            parameters.insert(
                                "items".to_owned(),
                                arguments.get("items").cloned().unwrap_or(Value::Null),
                            );
                        }
                        RepeaterAction::MoveUp | RepeaterAction::MoveDown => {
                            let mut order: Vec<_> = items(&field, &path)
                                .into_iter()
                                .map(|(key, _)| key)
                                .collect();
                            let Some(index) = order.iter().position(|key| *key == item) else {
                                return Ok(false);
                            };
                            let offset = if operation == RepeaterAction::MoveUp {
                                -1
                            } else {
                                1
                            };
                            let Some(target) = index
                                .checked_add_signed(offset)
                                .filter(|target| *target < order.len())
                            else {
                                return Ok(false);
                            };
                            order.swap(index, target);
                            parameters.insert("items".to_owned(), json!(order));
                        }
                        _ => {
                            parameters.insert("item".to_owned(), Value::String(item));
                        }
                    }
                }
                method.call(field.clone(), parameters).await?;
                Ok(!field.state().holds(&before))
            }
        })
    }

    /// The state path of the repeater's items for a method's `context`.
    fn path(&self) -> impl Fn(&Context) -> String + Clone + Send + Sync + 'static {
        let name = self.base().name.clone();
        move |context: &Context| join(&context.container(), &name)
    }

    fn limit(&self) -> Limit {
        self.base()
            .max_items_for_processing
            .clone()
            .unwrap_or(Limit::from(DEFAULT_MAX_ITEMS_FOR_PROCESSING))
    }

    fn add(&self) -> Method {
        #[derive(Deserialize)]
        struct Add {
            after: Option<String>,
        }

        let (path, max_items_for_processing) = (self.path(), self.limit());
        let (addable, add_between) = (
            self.item_actions().addable.clone(),
            self.item_actions().add_between.clone(),
        );
        let max_items = self.max_items();

        Method::write(move |context: Context, Add { after }: Add| {
            let path = path(&context);
            let (max_items_for_processing, addable, add_between, max_items) = (
                max_items_for_processing.clone(),
                addable.clone(),
                add_between.clone(),
                max_items.clone(),
            );
            async move {
                let mut items = items(&context, &path);

                if !addable.resolve(&context).await?
                    || after.is_some() && !add_between.resolve(&context).await?
                    || items.len() >= max_items_for_processing.resolve(&context).await?
                    || at_most(&max_items, &context, items.len()).await?
                {
                    return Ok(Value::Null);
                }

                let key = new_key(|key| items.contains_key(key));
                let added = if let Some(after) = &after {
                    insert_after(items, after, &key, Value::Object(Map::new()))
                } else {
                    items.insert(key, Value::Object(Map::new()));
                    Some(items)
                };

                if let Some(added) = added {
                    context.state().set(&path, Value::Object(added));
                }

                Ok(Value::Null)
            }
        })
    }

    fn delete(&self) -> Method {
        let (path, name, permissions) = (
            self.path(),
            self.base().name.clone(),
            self.item_permissions(),
        );
        let keeps_item = self.keeps_item();
        let guard = self.item_guard(RepeaterAction::Delete);

        Method::write(move |context: Context, arguments: Item| {
            let path = path(&context);
            let guard = guard.clone();
            let (name, permissions) = (name.clone(), permissions.clone());
            async move {
                let mut items = items(&context, &path);

                let Some((position, _)) = arguments.find(&context, &path, &items)? else {
                    return Ok(Value::Null);
                };
                let item = arguments.item;
                let inside = inside(&context, &name, &item, position);
                if !permissions.can_delete_item(&inside).await? || !allowed(guard, &inside).await? {
                    return Ok(Value::Null);
                }

                let key = new_key(|key| items.contains_key(key));
                items.shift_remove(&item);
                if keeps_item && items.is_empty() {
                    items.insert(key, Value::Object(Map::new()));
                }
                context.state().set(&path, Value::Object(items));
                Ok(Value::Null)
            }
        })
    }

    fn clone_item(&self) -> Method {
        let (path, name, max_items_for_processing) =
            (self.path(), self.base().name.clone(), self.limit());
        let (cloneable, max_items) = (self.item_actions().cloneable.clone(), self.max_items());
        let forbidden = self.item_identity().is_some() && cloneable.value() == Some(&false);
        let guard = self.item_guard(RepeaterAction::Clone);

        Method::write(move |context: Context, arguments: Item| {
            let path = path(&context);
            let guard = guard.clone();
            let (name, max_items_for_processing, cloneable, max_items) = (
                name.clone(),
                max_items_for_processing.clone(),
                cloneable.clone(),
                max_items.clone(),
            );
            async move {
                if forbidden {
                    return Err(laravel::abort(403));
                }
                let items = items(&context, &path);
                let Some((position, current)) = arguments.find(&context, &path, &items)? else {
                    return Ok(Value::Null);
                };
                let item = arguments.item;

                let inside = inside(&context, &name, &item, position);
                if items.len() >= max_items_for_processing.resolve(&context).await?
                    || at_most(&max_items, &context, items.len()).await?
                    || !cloneable.resolve(&inside).await?
                    || !allowed(guard, &inside).await?
                {
                    return Ok(Value::Null);
                }

                let key = new_key(|key| items.contains_key(key));
                let copy = copy_item(&context, &path, &item, current.clone());
                if let Some(cloned) = insert_after(items, &item, &key, copy) {
                    context.state().set(&path, Value::Object(cloned));
                }

                Ok(Value::Null)
            }
        })
    }

    fn reorder(&self) -> Method {
        #[derive(Deserialize)]
        struct Items {
            items: Vec<String>,
        }

        let (path, permissions) = (self.path(), self.item_permissions());

        Method::write(move |context: Context, Items { items: order }: Items| {
            let path = path(&context);
            let permissions = permissions.clone();
            async move {
                if !permissions.can_reorder_items(&context).await? {
                    return Ok(Value::Null);
                }

                // One pass, since the browser decides how many keys it sends.
                let mut items = items(&context, &path);
                let mut reordered = Map::new();

                for key in order {
                    if let Some(value) = items.get_mut(&key).map(Value::take)
                        && !reordered.contains_key(&key)
                    {
                        reordered.insert(key, value);
                    }
                }

                let rest: Vec<_> = items
                    .into_iter()
                    .filter(|(key, _)| !reordered.contains_key(key))
                    .collect();
                reordered.extend(rest);
                context.state().set(&path, Value::Object(reordered));
                Ok(Value::Null)
            }
        })
    }
}

/// What a repeater's `deletable()` and `reorderable()` allow, which its `delete` and `reorder`
/// methods and saving its relationship evaluate alike.
#[derive(Clone, Debug)]
pub(crate) struct ItemPermissions {
    pub(super) deletable: Prop<bool>,
    pub(super) reorderable: Prop<bool>,
}

impl ItemPermissions {
    /// Whether the item that `item_context` is inside may be deleted.
    pub(crate) async fn can_delete_item(&self, item_context: &Context) -> laravel::Result<bool> {
        self.deletable.resolve(item_context).await
    }

    /// Whether the items of the repeater in `context`'s container may be reordered.
    pub(crate) async fn can_reorder_items(&self, context: &Context) -> laravel::Result<bool> {
        self.reorderable.resolve(context).await
    }
}

async fn allowed(guard: Option<Prop<bool>>, context: &Context) -> laravel::Result<bool> {
    match guard {
        Some(guard) => guard.resolve(context).await,
        None => Ok(true),
    }
}

/// Whether `count` items already reach the `max_items()` setting for `context`.
pub(super) async fn at_most(
    max_items: &Prop<Option<u32>>,
    context: &Context,
    count: usize,
) -> laravel::Result<bool> {
    Ok(max_items
        .resolve(context)
        .await?
        .filter(|max| *max > 0)
        .is_some_and(|max| count >= max as usize))
}

/// The arguments of `delete` and `clone`.
#[derive(Deserialize)]
struct Item {
    item: String,
    #[serde(flatten)]
    arguments: Map<String, Value>,
}

impl Item {
    fn find<'a>(
        &self,
        context: &Context,
        path: &str,
        items: &'a Map<String, Value>,
    ) -> laravel::Result<Option<(usize, &'a Value)>> {
        let Some((position, (_, current))) = items
            .iter()
            .enumerate()
            .find(|(_, (key, _))| **key == self.item)
        else {
            return Ok(None);
        };
        if let Some(Some(identity)) = context.items.get(path)
            && self
                .arguments
                .get("identity")
                .is_some_and(|expected| expected != current.get(identity).unwrap_or(&Value::Null))
        {
            return Err(changed_item(context));
        }
        Ok(Some((position, current)))
    }
}

fn changed_item(context: &Context) -> laravel::Error {
    InvalidArguments("filament-forms::validation.items.stale_confirmation").error(context)
}

fn copy_item(context: &Context, path: &str, item: &str, mut copy: Value) -> Value {
    let identity = context.items.get(path).and_then(Option::as_deref);
    if let Some(identity) = identity.filter(|identity| *identity != "type") {
        copy[identity] = Value::Null;
    }

    // Descendants precede their parents so each lookup still uses the original item keys.
    let prefix = format!("{path}.{item}.");
    for (child, selector) in context.items.iter().rev() {
        if identity.is_none()
            && selector.is_none()
            && !child.match_indices('.').any(|(end, _)| {
                context.items.get(&child[..end]).and_then(Option::as_deref) == Some("type")
            })
        {
            continue;
        }
        let Some(relative) = child.strip_prefix(&prefix) else {
            continue;
        };
        let Some(Value::Object(rows)) = relative
            .split('.')
            .try_fold(&mut copy, |value, segment| value.get_mut(segment))
        else {
            continue;
        };
        let original: HashSet<_> = rows.keys().cloned().collect();
        let mut copies = Map::with_capacity(rows.len());
        for row in rows.values_mut() {
            if let Some(selector) = selector.as_deref().filter(|selector| *selector != "type") {
                row[selector] = Value::Null;
            }
            let key = new_key(|key| original.contains(key) || copies.contains_key(key));
            copies.insert(key, row.take());
        }
        *rows = copies;
    }
    copy
}

/// `items` with `value` under `key` right after the item `after`, or `None` when it's gone.
pub(super) fn insert_after(
    items: Map<String, Value>,
    after: &str,
    key: &str,
    value: Value,
) -> Option<Map<String, Value>> {
    if !items.contains_key(after) {
        return None;
    }

    let mut inserted = Map::new();
    let mut value = Some(value);

    for (existing, current) in items {
        let found = existing == after;
        inserted.insert(existing, current);

        if found && let Some(value) = value.take() {
            inserted.insert(key.to_owned(), value);
        }
    }

    Some(inserted)
}

/// The context inside the item `item` of the repeater `name` in a method's `context`, for its
/// per-item settings, keeping a dotted `name` as one level as rendering does.
fn inside(context: &Context, name: &str, item: &str, position: usize) -> Context {
    let levels: Vec<String> = context
        .container_levels()
        .iter()
        .cloned()
        .chain([name.to_owned(), item.to_owned()])
        .collect();
    let inside = context.at(&levels).with_item(item, position);
    match context.item_scopes.get(item) {
        Some(scope) => inside
            .with_subject(scope.subject.clone())
            .with_entry_scope(&scope.defaults),
        None => inside.with_subject(context.subject.clone()),
    }
}

/// The items of the repeater at `path`, by key, in order.
pub(super) fn items(context: &Context, path: &str) -> Map<String, Value> {
    match context.state().get(path) {
        Value::Object(items) => items,
        _ => Map::new(),
    }
}

/// A fresh item key: eight random lowercase letters and digits.
pub(crate) fn new_key(taken: impl Fn(&str) -> bool) -> String {
    loop {
        let key = str::random(8).to_lowercase();

        if !taken(&key) {
            return key;
        }
    }
}
