use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::str;
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::item_count::ItemCount;
use super::{
    BoxFuture, CallbackFuture, DEFAULT_MAX_ITEMS_FOR_PROCESSING, Field, FieldBase, Limit,
    ResolvedField, join,
};
use crate::actions::Action;
use crate::expression::Expression;
use crate::props::{Prop, Props};
use crate::schemas::{
    Button, Component, ComponentSchema, CustomComponent, Inner, InvalidArguments, Method,
    Responsive, TableColumn,
};
use crate::{Alignment, Attributes, Color, Context, Schema};

/// An optional repeater label or an expression with string literal branches. `Kind` is inferred.
pub trait IntoRepeaterLabel<Kind> {
    #[doc(hidden)]
    fn into_repeater_label(self) -> Prop<Option<String>>;
}

impl<T: Into<Prop<Option<String>>>> IntoRepeaterLabel<Option<String>> for T {
    fn into_repeater_label(self) -> Prop<Option<String>> {
        self.into()
    }
}

impl IntoRepeaterLabel<String> for Expression<&str> {
    fn into_repeater_label(self) -> Prop<Option<String>> {
        Prop::<String>::from(self).optional()
    }
}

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
}

impl RepeaterAction {
    fn name(self) -> &'static str {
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
        }
    }

    /// The button's default label, except the add button's, which follows the repeater's.
    fn label(self) -> &'static str {
        match self {
            Self::Add => "Add",
            Self::CollapseAll => "Collapse all",
            Self::ExpandAll => "Expand all",
            Self::Reorder => "Move",
            Self::MoveUp => "Move up",
            Self::MoveDown => "Move down",
            Self::Clone => "Clone",
            Self::Delete => "Delete",
            Self::Collapse => "Collapse",
            Self::Expand => "Expand",
            Self::AddBetween => "Insert between",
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
struct Customize(Arc<dyn Fn(Context, Action) -> CallbackFuture<Component> + Send + Sync>);

impl fmt::Debug for Customize {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Customize").finish_non_exhaustive()
    }
}

/// A customization of one of a repeater's default buttons, passed to methods such as
/// [`Repeater::delete_action`].
///
/// Pass a closure that receives the default [`Action`] and returns it, such as
/// `|action: Action| action.label("Remove")`. When the customization reads the form or
/// replaces the button, pass an async closure that also receives the [`Context`], such as
/// `|context: Context, action: Action| async move { Ok(action.label(…)) }`, and returns the
/// action or another component. `true` restores the default button. `Kind` is inferred.
pub struct RepeaterActionCustomizer<Kind>(ActionCustomization, PhantomData<fn() -> Kind>);

/// What a [`RepeaterActionCustomizer`] does to its default button.
#[derive(Debug)]
enum ActionCustomization {
    /// Restores the default button.
    Default,
    /// Removes the button, which startup rejects in favour of the setting that hides it.
    Removed,
    Customized(Customize),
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
    ($name:ident, $operation:ident, $button:literal) => {
        #[doc = concat!("Customizes the ", $button, " button with a closure that receives the default action and returns it, or an async closure that also receives the [`Context`] and returns the action or another component. Calling it again replaces an earlier customization, and `true` restores the default button.")]
        #[must_use]
        pub fn $name<Kind>(mut self, customize: impl Into<RepeaterActionCustomizer<Kind>>) -> Self {
            let operation = RepeaterAction::$operation;
            self.actions.remove(&operation);
            self.removed_actions.retain(|removed| *removed != operation);
            match customize.into().0 {
                ActionCustomization::Default => {}
                ActionCustomization::Removed => self.removed_actions.push(operation),
                ActionCustomization::Customized(customize) => {
                    self.actions.insert(operation, customize);
                }
            }
            self
        }
    };
}

/// A list of items that each hold the same fields, which the user adds, deletes and reorders,
/// unless [`Repeater::addable`], [`Repeater::deletable`] or [`Repeater::reorderable`] prevent
/// it, and clones once [`Repeater::cloneable`] allows it. Their fields stay editable either way.
///
/// Fixed forms can edit items in the browser and defer hooks until the next write. Use
/// [`Self::live`] to send each list change to the server.
///
/// Each item gets a key when the form fills or the user adds it. The key follows
/// the repeater's key and state path: a `name` field in the item `k3f9` of a
/// `members` repeater has the state path `members.k3f9.name`. Callbacks inside an item read its
/// fields with [`Context::get`], such as `context.get("name")`, and the fields beside the
/// repeater with `../../`. The submit handler receives the items as a list in order, without
/// their keys, and [`Form::fill_using`](super::Form::fill_using) fills them from a list.
#[derive(Clone, Debug)]
pub struct Repeater {
    pub(super) field: FieldBase,
    pub(crate) schema: Prop<Schema>,
    actions: BTreeMap<RepeaterAction, Customize>,
    /// Buttons given `false`, which startup rejects.
    removed_actions: Vec<RepeaterAction>,
    extra_item_actions: Prop<Vec<Action>>,
    table: Prop<Vec<TableColumn>>,
    /// Whether [`Repeater::table_from_schema`] builds the columns from the item schema.
    table_from_schema: bool,
    default_items: Prop<usize>,
    item_count: ItemCount,
    add_action_label: Prop<String>,
    add_between_action_label: Prop<String>,
    add_action_alignment: Prop<Alignment>,
    addable: Prop<bool>,
    add_between: Prop<bool>,
    deletable: Prop<bool>,
    cloneable: Prop<bool>,
    /// `None` allows reordering unless a relationship has no order column.
    reorderable: Option<Prop<bool>>,
    reorderable_with_drag_and_drop: Prop<bool>,
    reorderable_with_buttons: Prop<bool>,
    /// `None` makes items collapsible once [`Repeater::collapsed`] is called.
    collapsible: Option<Prop<bool>>,
    collapsed: Prop<bool>,
    collapsed_set: bool,
    item_label: Option<Prop<Option<String>>>,
    item_numbers: Prop<bool>,
    item_headers: Prop<bool>,
    truncate_item_label: Prop<bool>,
    label_between_items: Prop<Option<String>>,
    grid: Responsive<usize>,
    compact: Prop<bool>,
    record_identity: bool,
    /// The name of the one field each item holds, while [`Repeater::simple`] sets it.
    simple_item: Option<String>,
}

field_builders!(Repeater, own_default);

/// The method names of a repeater, which change its items.
const ADD: &str = "add";
const DELETE: &str = "delete";
const CLONE: &str = "clone";
const REORDER: &str = "reorder";

impl Repeater {
    /// Creates a repeater for the form value `name`, which starts with one empty item. Until
    /// [`Repeater::label`] sets one, its label comes from the name.
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("repeater", name),
            schema: Prop::fixed(Schema::default()),
            actions: BTreeMap::new(),
            removed_actions: Vec::new(),
            extra_item_actions: Prop::fixed(Vec::new()),
            table: Prop::fixed(Vec::new()),
            table_from_schema: false,
            default_items: Prop::fixed(1),
            item_count: ItemCount::default(),
            add_action_label: Prop::fixed(String::new()),
            add_between_action_label: Prop::fixed(String::new()),
            add_action_alignment: Prop::fixed(Alignment::Center),
            addable: Prop::fixed(true),
            add_between: Prop::fixed(false),
            deletable: Prop::fixed(true),
            cloneable: Prop::fixed(false),
            reorderable: None,
            reorderable_with_drag_and_drop: Prop::fixed(true),
            reorderable_with_buttons: Prop::fixed(false),
            collapsible: None,
            collapsed: Prop::fixed(false),
            collapsed_set: false,
            item_label: None,
            item_numbers: Prop::fixed(false),
            item_headers: Prop::fixed(true),
            truncate_item_label: Prop::fixed(true),
            label_between_items: Prop::fixed(None),
            grid: Responsive::default(),
            compact: Prop::fixed(false),
            record_identity: false,
            simple_item: None,
        }
    }

    /// Creates a repeater for the form value that `case` describes, with the attribute's label and
    /// rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    action_builder!(add_action, Add, "add");
    action_builder!(add_between_action, AddBetween, "insert between");
    action_builder!(clone_action, Clone, "clone");
    action_builder!(delete_action, Delete, "delete");
    action_builder!(move_up_action, MoveUp, "move up");
    action_builder!(move_down_action, MoveDown, "move down");
    action_builder!(reorder_action, Reorder, "drag to reorder");
    action_builder!(
        collapse_action,
        Collapse,
        "collapse, which runs in the browser and can't open a modal,"
    );
    action_builder!(
        expand_action,
        Expand,
        "expand, which runs in the browser and can't open a modal,"
    );
    action_builder!(
        collapse_all_action,
        CollapseAll,
        "collapse all, which runs in the browser and can't open a modal,"
    );
    action_builder!(
        expand_all_action,
        ExpandAll,
        "expand all, which runs in the browser and can't open a modal,"
    );

    /// Adds actions to each item's buttons, shown as links: a list of actions, or a closure that
    /// works them out from the [`Context`] for each item. They run in the item's scope.
    #[must_use]
    pub fn extra_item_actions(mut self, actions: impl Into<Prop<Vec<Action>>>) -> Self {
        self.extra_item_actions = actions.into();
        self
    }

    /// Sets the items the repeater starts with when the form has no value for it, such as
    /// `json!([{ "name": "Dan" }])`, or a closure that works them out from the [`Context`]. Each
    /// item's fields fill in their own defaults. It replaces [`Self::default_items`].
    #[must_use]
    pub fn default(mut self, items: impl Into<Prop<Value>>) -> Self {
        self.field.default = Some(Box::new(items.into()));
        self
    }

    /// Sets how many empty items the repeater starts with when the form has no value for it,
    /// `1` until it's set: a number, a server-side expression or a closure that works it out
    /// from the [`Context`]. It replaces [`Self::default`].
    #[must_use]
    pub fn default_items(mut self, count: impl Into<Prop<usize>>) -> Self {
        self.field.default = None;
        self.default_items = count.into();
        self
    }

    /// Sets each item's components, fixed or resolved inside that item from its current state.
    /// Components of different types go in a tuple. Callbacks never run during startup checks.
    /// It replaces [`Repeater::simple`].
    #[must_use]
    pub fn schema<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.schema = schema.into().0;
        self.simple_item = None;
        self
    }

    /// Overrides the column counts inside each item, even when [`Self::schema`] is called later
    /// or returns a schema from a callback. Accepts the same values as [`Schema::columns`].
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.field
            .item_columns
            .get_or_insert_default()
            .merge_columns(columns.into());
        self
    }

    /// Places the items in a grid with this many columns, accepting the same values as
    /// [`Schema::columns`]. The items stack until it's set.
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn grid(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.grid = columns.into();
        self
    }

    /// Overrides whether components inside each item, not the items, have space between
    /// them: `false` removes it.
    #[must_use]
    pub fn gap(mut self, gap: bool) -> Self {
        self.field.item_spacing.gap = Some(gap);
        self
    }

    /// Overrides whether the space between components inside each item, not between items,
    /// is halved.
    #[must_use]
    pub fn dense(mut self, dense: bool) -> Self {
        self.field.item_spacing.dense = Some(dense);
        self
    }

    /// Displays the items in a table with one column per immediate child, including
    /// hidden components. A nonempty list or callback replaces [`Self::simple`].
    /// An empty list clears the table. It replaces [`Self::table_from_schema`].
    #[must_use]
    pub fn table(mut self, columns: impl Into<Prop<Vec<TableColumn>>>) -> Self {
        self.table = columns.into();
        self.table_from_schema = false;
        if self.has_table() {
            self.simple_item = None;
        }
        self
    }

    /// Displays the items in a table with one column per field in a fixed [`Self::schema`],
    /// headed by the field's label and its required mark: `mark_as_required()` when the field sets
    /// it, and `required()` otherwise. Startup rejects a schema callback, a component that isn't a
    /// field, and a label or required setting that is a closure or expression; pass
    /// [`TableColumn`]s to [`Self::table`] for those. It replaces [`Self::table`] and
    /// [`Self::simple`].
    #[must_use]
    pub fn table_from_schema(mut self) -> Self {
        self.table = Prop::fixed(Vec::new());
        self.table_from_schema = true;
        self.simple_item = None;
        self
    }

    fn has_table(&self) -> bool {
        self.table_from_schema || !self.table.value().is_some_and(Vec::is_empty)
    }

    /// The columns [`Self::table_from_schema`] builds, or why it can't.
    fn columns_from_schema(&self) -> Result<Vec<TableColumn>, String> {
        let guidance = "pass one TableColumn per component to table() instead";
        let Some(schema) = self.schema.value() else {
            return Err(format!(
                "it has table_from_schema() with a schema() callback; {guidance}"
            ));
        };
        if schema.components.is_empty() {
            return Err(format!(
                "it has table_from_schema() with an empty schema(); {guidance}"
            ));
        }
        schema
            .components
            .iter()
            .map(|component| match &*component.0 {
                Inner::Field(field) => field.base().table_column().ok_or_else(|| {
                    format!(
                        "it has table_from_schema(), but the label or required indicator of field \"{}\" is a closure or expression; {guidance}",
                        field.base().name
                    )
                }),
                Inner::Node(node) => Err(format!(
                    "it has table_from_schema(), which can't build a column from a \"{}\" component; {guidance}",
                    node.kind
                )),
                Inner::Form(_) => Err(format!(
                    "it has table_from_schema(), which can't build a column from a \"form\" component; {guidance}"
                )),
            })
            .collect()
    }

    /// Sets whether a table repeater uses less padding, `false` until it's set: a `bool`, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn compact(mut self, compact: impl Into<Prop<bool>>) -> Self {
        self.compact = compact.into();
        self
    }

    /// Makes each item hold only `field`, shown beside its actions where space allows without its label, so the
    /// repeater's value is a flat list of the field's values, such as a list of email addresses.
    /// The form fills the items from that list and submits them as one. Inside an item, the
    /// value is still under the field's name, so `context.get("email")` reads it and a hook
    /// sets the items as objects, such as `[{ "email": "dan@example.com" }]`. It replaces
    /// [`Repeater::schema`] and clears [`Self::table`].
    #[must_use]
    pub fn simple(mut self, field: impl Field) -> Self {
        self.simple_item = Some(field.base().name.clone());
        self.table = Prop::fixed(Vec::new());
        self.table_from_schema = false;
        self.schema = Prop::fixed(Schema::new([field]));
        self
    }

    /// Sets the fewest items the form accepts, such as `1`, a closure that returns `None` for no
    /// minimum, or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// Without it, there's no minimum. Its message is
    /// `min` in [`validation_messages()`](Self::validation_messages), in which `:min` is
    /// the minimum.
    #[must_use]
    pub fn min_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.min = count.into();
        self
    }

    /// Sets the most items the form accepts, such as `3`, a closure that returns `None` for no
    /// maximum, or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// Without it, there's no maximum. At the
    /// maximum, the add and clone buttons hide and the server refuses to add or clone. Its
    /// message is `max` in [`validation_messages()`](Self::validation_messages), in which
    /// `:max` is the maximum. It doesn't raise [`Self::max_items_for_processing`].
    #[must_use]
    pub fn max_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.max = count.into();
        self
    }

    /// Sets the label of the add button: text, a closure that works it out from the
    /// [`Context`] each time the form renders, such as from how many items there are, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Until it's set,
    /// or while it's blank, it's "Add to" and the repeater's label. A customizer from
    /// [`Self::add_action`] can replace it.
    #[must_use]
    pub fn add_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.add_action_label = label.into();
        self
    }

    /// Sets where the add button sits under the items, [`Alignment::Center`] until it's set: an
    /// `Alignment`, a closure, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows.
    #[must_use]
    pub fn add_action_alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.add_action_alignment = alignment.into();
        self
    }

    /// Sets whether the user can add items, `true` until it's set: a `bool`, a closure that
    /// works it out from the [`Context`] each time, such as from how many items there are, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. The server checks
    /// it again for an `add` request, not when submitting the list.
    #[must_use]
    pub fn addable(mut self, addable: impl Into<Prop<bool>>) -> Self {
        self.addable = addable.into();
        self
    }

    /// Sets whether the user can add an item between two others, `false` until it's set: a
    /// `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows. It needs [`Repeater::addable`] too.
    #[must_use]
    pub fn add_between(mut self, add_between: impl Into<Prop<bool>>) -> Self {
        self.add_between = add_between.into();
        self
    }

    /// Sets the label of the buttons that add an item between two others: text, a closure, or
    /// an [`Expression`](crate::expression::Expression) that the browser follows. Until it's
    /// set, or while it's blank, it's "Insert between". A customizer from
    /// [`Self::add_between_action`] can replace it.
    #[must_use]
    pub fn add_between_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.add_between_action_label = label.into();
        self
    }

    /// Sets whether the user can delete an item, `true` until it's set: a `bool`, a closure, or
    /// an [`Expression`](crate::expression::Expression) that the browser follows. It's worked out
    /// for each item, inside it, so `context.get("status")` reads the item's `status`. The
    /// server checks it again for a `delete` request, and for each saved item a submission
    /// drops when a `relationship()` saves, not otherwise when submitting the list.
    #[must_use]
    pub fn deletable(mut self, deletable: impl Into<Prop<bool>>) -> Self {
        self.deletable = deletable.into();
        self.with_item_permissions()
    }

    /// Sets whether the user can clone an item, `false` until it's set, for each item as
    /// [`Repeater::deletable`] is. A copy starts without record selectors, so saving a
    /// relationship creates new records for it and its children.
    #[must_use]
    pub fn cloneable(mut self, cloneable: impl Into<Prop<bool>>) -> Self {
        self.cloneable = cloneable.into();
        self
    }

    /// Sets whether the user can reorder the items: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Until it's set,
    /// they can, unless the repeater has a `relationship()` without an `order_column()`. The server checks it again for a `reorder`
    /// request, and for the order of saved items when a `relationship()` with an
    /// `order_column()` saves, not otherwise when submitting the list.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = Some(reorderable.into());
        self.with_item_permissions()
    }

    /// Sets whether the user can drag items to reorder them, `true` until it's set: a `bool`, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn reorderable_with_drag_and_drop(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.reorderable_with_drag_and_drop = enabled.into();
        self
    }

    /// Sets whether each item shows move up and move down buttons, `false` until it's set: a
    /// `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows.
    #[must_use]
    pub fn reorderable_with_buttons(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.reorderable_with_buttons = enabled.into();
        self
    }

    /// Sets whether the user can collapse and expand items, which stays in the browser, `false`
    /// until it's set or [`collapsed()`](Self::collapsed) is called: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn collapsible(mut self, collapsible: impl Into<Prop<bool>>) -> Self {
        self.collapsible = Some(collapsible.into());
        self
    }

    /// Sets whether every item starts collapsed when the page loads: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It makes the
    /// items collapsible unless [`collapsible()`](Self::collapsible) is called.
    #[must_use]
    pub fn collapsed(mut self, collapsed: impl Into<Prop<bool>>) -> Self {
        self.collapsed = collapsed.into();
        self.collapsed_set = true;
        self
    }

    /// Sets each item's label in its header: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It's worked out
    /// for each item, inside it, so `context.get("name")` reads the item's `name`. Empty text
    /// or a closure that returns `None` shows no label.
    #[must_use]
    pub fn item_label<Kind>(mut self, label: impl IntoRepeaterLabel<Kind>) -> Self {
        self.item_label = Some(label.into_repeater_label());
        self
    }

    /// Sets whether each item's header shows its position, `false` until it's set: a `bool`, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn item_numbers(mut self, item_numbers: impl Into<Prop<bool>>) -> Self {
        self.item_numbers = item_numbers.into();
        self
    }

    /// Sets whether items have a header for their label and buttons, `true` until it's set: a
    /// `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows.
    #[must_use]
    pub fn item_headers(mut self, item_headers: impl Into<Prop<bool>>) -> Self {
        self.item_headers = item_headers.into();
        self
    }

    /// Sets whether a long item label is cut short on one line, `true` until it's set: a `bool`,
    /// a closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn truncate_item_label(mut self, truncate: impl Into<Prop<bool>>) -> Self {
        self.truncate_item_label = truncate.into();
        self
    }

    /// Sets text shown between items: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Empty text
    /// or a closure that returns `None` shows none, as until it's set.
    #[must_use]
    pub fn label_between_items<Kind>(mut self, label: impl IntoRepeaterLabel<Kind>) -> Self {
        self.label_between_items = label.into_repeater_label();
        self
    }

    /// Stores each item's position, starting at 1, in an integer column of the related model,
    /// such as `Comment::position`, when a [`relationship()`](Self::relationship) saves, and
    /// loads the items in that order. A relationship repeater can only be reordered with one,
    /// unless [`reorderable()`](Self::reorderable) says otherwise. No field is needed for the
    /// column.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn order_column(mut self, column: impl Into<crate::persistence::OrderColumn>) -> Self {
        self.field.order_column(column);
        self.with_item_permissions()
    }

    /// Carries each item's untrusted `_record` selector for an owned collection mapping.
    /// This does not load or save records by itself. Copies start without a selector.
    #[must_use]
    pub fn record_identity(mut self, enabled: bool) -> Self {
        self.record_identity = enabled;
        self
    }

    /// The `reorderable()` setting, or whether the repeater may be reordered without one.
    fn collapsible_setting(&self) -> Prop<bool> {
        self.collapsible
            .clone()
            .unwrap_or_else(|| Prop::fixed(self.collapsed_set))
    }

    fn reorderable_setting(&self) -> Prop<bool> {
        self.reorderable.clone().unwrap_or_else(|| {
            Prop::fixed(!self.field.has_relationship() || self.field.has_order_column())
        })
    }

    fn item_permissions(&self) -> ItemPermissions {
        ItemPermissions {
            deletable: self.deletable.clone(),
            reorderable: self.reorderable_setting(),
        }
    }

    /// Keeps the copy that saving the relationship checks current. Only an `order_column()`
    /// makes saving check the order, and the default `reorderable()` allows it then, so
    /// `relationship()` doesn't need to refresh it.
    #[cfg(feature = "database")]
    fn with_item_permissions(mut self) -> Self {
        self.field.item_permissions = Some(self.item_permissions());
        self
    }

    #[cfg(not(feature = "database"))]
    fn with_item_permissions(self) -> Self {
        self
    }
}

/// What a repeater's `deletable()` and `reorderable()` allow, which its `delete` and `reorder`
/// methods and saving its relationship evaluate alike.
#[derive(Clone, Debug)]
pub(crate) struct ItemPermissions {
    deletable: Prop<bool>,
    reorderable: Prop<bool>,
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

impl Field for Repeater {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn supports_local_items(&self) -> bool {
        self.table.has_fixed_headers()
            && self.field.default.is_none()
            && self.default_items.is_local()
            && self.add_action_label.is_local()
            && self.add_between_action_label.is_local()
            && self.add_action_alignment.is_local()
            && self.item_count.min.is_local()
            && [
                &self.reorderable_with_drag_and_drop,
                &self.reorderable_with_buttons,
                &self.collapsible_setting(),
                &self.collapsed,
                &self.item_numbers,
                &self.item_headers,
                &self.truncate_item_label,
                &self.compact,
            ]
            .iter()
            .all(|setting| setting.is_local())
            && self.label_between_items.is_local()
    }

    fn supports_local_item_controls(&self) -> bool {
        // Any edit can change the collection size or a surviving item's position.
        self.actions.is_empty()
            && self.extra_item_actions.value().is_some_and(Vec::is_empty)
            && self.addable.is_local()
            && self.add_between.is_local()
            && self.deletable.is_local()
            && self.cloneable.is_local()
            && self.reorderable.as_ref().is_none_or(Prop::is_local)
            && self.item_label.as_ref().is_none_or(Prop::is_local)
            && self.item_count.max.is_local()
    }

    fn default_item_count(&self) -> Option<&Prop<usize>> {
        Some(&self.default_items)
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if let Some(error) = field.required_error(value) {
                return Ok(Some(error));
            }
            let count = value.as_object().map_or(0, Map::len);
            self.item_count.error(context, field, count).await
        })
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        // The default never uses the validation attribute, and an expression label leaves it
        // to the browser.
        let fallback = if self.field.label.is_expression() {
            String::new()
        } else {
            add_label(field.label())
        };
        let add_action_label = self.add_action_label.clone().or_if_blank(fallback);
        let add_between_action_label = self
            .add_between_action_label
            .clone()
            .or_if_blank(RepeaterAction::AddBetween.label());
        Box::pin(async move {
            let mut props = Props::new();
            let headers = if self.table_from_schema {
                Prop::fixed(self.columns_from_schema().map_err(laravel::Error::msg)?)
                    .headers(context)
                    .await?
            } else {
                self.table.headers(context).await?
            };
            if let Some(headers) = headers {
                props = props.insert("table", headers);
            }
            if !self.grid.is_default() {
                props = props.insert("grid", &self.grid);
            }
            let props = self
                .item_count
                .props(props.insert("simple", self.simple_item.is_some()), context)
                .await?
                .insert("cloneable", self.cloneable.value() != Some(&false))
                .prop("addActionLabel", &add_action_label, context)
                .await?
                .prop("addBetweenActionLabel", &add_between_action_label, context)
                .await?
                .prop("reorderable", &self.reorderable_setting(), context)
                .await?
                .prop("addActionAlignment", &self.add_action_alignment, context)
                .await?
                .prop_map(
                    "labelBetweenItems",
                    &self.label_between_items,
                    context,
                    |label| label.filter(|label| !label.is_empty()),
                )
                .await?;
            let collapsible = self.collapsible_setting();
            let mut props = props;
            for (name, setting) in [
                ("addable", &self.addable),
                ("addBetween", &self.add_between),
                (
                    "reorderableWithDragAndDrop",
                    &self.reorderable_with_drag_and_drop,
                ),
                ("reorderableWithButtons", &self.reorderable_with_buttons),
                ("collapsible", &collapsible),
                ("collapsed", &self.collapsed),
                ("itemNumbers", &self.item_numbers),
                ("itemHeaders", &self.item_headers),
                ("truncateItemLabel", &self.truncate_item_label),
                ("compact", &self.compact),
            ] {
                props = props.prop(name, setting, context).await?;
            }
            Ok(props)
        })
    }

    /// The item's label, whether it can be deleted unless it always can, and whether it can be
    /// cloned when cloning is on and the repeater's own `cloneable` doesn't cover it.
    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut props = Props::new();
            if self.deletable.value() != Some(&true) {
                props = props.prop("deletable", &self.deletable, context).await?;
            }
            if self.cloneable.value().is_none() {
                props = props.prop("cloneable", &self.cloneable, context).await?;
            }
            if let Some(label) = &self.item_label {
                props = props
                    .prop_map("label", label, context, |label| {
                        label.filter(|label| !label.is_empty())
                    })
                    .await?;
            }
            Ok(props)
        })
    }

    /// The methods that change the repeater's items, which the browser sends in turn with the
    /// form's other changes: `add` with `{}`, or `{ "after": key }` to add the item after that
    /// one, `delete` and `clone` with `{ "item": key }`, and `reorder` with
    /// `{ "items": [keys] }`. An item that's gone, such as one deleted in another request,
    /// changes nothing, `reorder` puts the items it names first, in that order, and the others
    /// after them, as they were, and `add` and `clone` change nothing once the repeater
    /// holds its most items. Each checks the setting that allows it again, for the state the
    /// request holds, and changes nothing when it doesn't.
    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::from([
            (ADD.to_owned(), self.add()),
            (DELETE.to_owned(), self.delete()),
            (CLONE.to_owned(), self.clone_item()),
            (REORDER.to_owned(), self.reorder()),
        ])
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.schema)
    }

    fn slots(&self, context: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        let mut slots: Vec<Component> = self
            .actions
            .iter()
            .filter(|(operation, _)| operation.is_item() == item.is_some())
            .map(|(operation, configure)| {
                self.action_slot(context, *operation, configure.clone(), item)
            })
            .collect();
        if item.is_some() && !self.extra_item_actions.value().is_some_and(Vec::is_empty) {
            let scope = context.scope();
            let actions = self.extra_item_actions.clone();
            slots.push(
                CustomComponent::new("slot", json!({"slot":"extraItemActions"}))
                    .key("@extraItemActions")
                    .with_item_context()
                    .schema(move |context: Context| {
                        let field = scope(&context);
                        let actions = actions.clone();
                        async move {
                            Ok(actions
                                .resolve(&field)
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

    fn item_kind(&self) -> &'static str {
        "repeater-item"
    }

    fn should_render_with_item(&self) -> bool {
        self.has_table()
    }

    fn validate_item_schema(
        &self,
        component_count: usize,
        props: Option<&Map<String, Value>>,
    ) -> laravel::Result<()> {
        self.table.validate_item_schema(component_count, props)
    }

    fn simple_item(&self) -> Option<&str> {
        self.simple_item.as_deref()
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = self.item_count.problems();
        for action in &self.removed_actions {
            let (method, setting) = action.methods();
            problems.push(format!(
                "its {method}() is false, which can't remove the button; use {setting} to hide it, or true to restore the default"
            ));
        }
        if self.field.has_order_column() && !self.field.has_relationship() {
            problems.push("it has order_column() without relationship()".to_owned());
        }
        if self.simple_item.is_some() && self.item_identity().is_some() {
            problems.push(
                "it has simple() with relationship() or record_identity(), which need items that are objects"
                    .to_owned(),
            );
        }
        if self.table_from_schema
            && let Err(problem) = self.columns_from_schema()
        {
            problems.push(problem);
        }

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }

    fn item_identity(&self) -> Option<&str> {
        (self.record_identity || self.field.has_relationship()).then_some("_record")
    }
}

/// The add button's default label for the repeater's `label`, in sentence case.
fn add_label(label: &str) -> String {
    format!(
        "Add to {}",
        ResolvedField::lcfirst_preserving_acronyms(label)
    )
}

/// The repeater's methods, which [`Field::methods`] describes.
impl Repeater {
    fn action_slot(
        &self,
        context: &Context,
        operation: RepeaterAction,
        configure: Customize,
        item: Option<(&str, usize, usize)>,
    ) -> Component {
        let slot = format!("{}Button", operation.name());
        let scope = context.scope();
        let disabled = item.is_some_and(|(_, position, count)| match operation {
            RepeaterAction::MoveUp => position == 0,
            RepeaterAction::MoveDown => position + 1 == count,
            _ => false,
        });
        let method = self.button_method(context, operation, item.map(|(key, _, _)| key.to_owned()));
        let item_button = item.is_some() && operation != RepeaterAction::AddBetween;
        let label = self.field.label.clone();
        let add = self.add_action_label.clone();
        let between = self.add_between_action_label.clone();
        CustomComponent::new("slot", json!({"slot":slot}))
            .key(format!("@{slot}"))
            .with_item_context()
            .schema(move |context: Context| {
                let field = scope(&context);
                let (label, add, between) = (label.clone(), add.clone(), between.clone());
                let method = method.clone();
                let configure = Arc::clone(&configure.0);
                async move {
                    let label = match operation {
                        RepeaterAction::Add => {
                            let label = add_label(&label.resolve(&field).await?);
                            add.or_if_blank(label).scoped(&field).await?
                        }
                        RepeaterAction::AddBetween => {
                            between
                                .or_if_blank(operation.label())
                                .scoped(&field)
                                .await?
                        }
                        _ => operation.label().into(),
                    };
                    let mut action = Action::new("button")
                        .label(label)
                        .repeater_action(method, operation.name());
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
                    Ok(vec![configure(context, action).await?])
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
                    if let Some(identity) = identity
                        && arguments
                            .get("identity")
                            .is_some_and(|expected| *expected != context.get(&identity))
                    {
                        return Err(changed_item(&context));
                    }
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
        let name = self.field.name.clone();
        move |context: &Context| join(&context.container(), &name)
    }

    fn limit(&self) -> Limit {
        self.field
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
        let (addable, add_between) = (self.addable.clone(), self.add_between.clone());
        let max_items = self.item_count.max.clone();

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
            self.field.name.clone(),
            self.item_permissions(),
        );

        Method::write(move |context: Context, arguments: Item| {
            let path = path(&context);
            let (name, permissions) = (name.clone(), permissions.clone());
            async move {
                let mut items = items(&context, &path);

                let Some((position, _)) = arguments.find(&context, &path, &items)? else {
                    return Ok(Value::Null);
                };
                let item = arguments.item;
                if !permissions
                    .can_delete_item(&inside(&context, &name, &item, position))
                    .await?
                {
                    return Ok(Value::Null);
                }

                items.shift_remove(&item);
                context.state().set(&path, Value::Object(items));
                Ok(Value::Null)
            }
        })
    }

    fn clone_item(&self) -> Method {
        let (path, name, max_items_for_processing) =
            (self.path(), self.field.name.clone(), self.limit());
        let (cloneable, max_items) = (self.cloneable.clone(), self.item_count.max.clone());
        let forbidden = self.item_identity().is_some() && cloneable.value() == Some(&false);

        Method::write(move |context: Context, arguments: Item| {
            let path = path(&context);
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

                if items.len() >= max_items_for_processing.resolve(&context).await?
                    || at_most(&max_items, &context, items.len()).await?
                    || !cloneable
                        .resolve(&inside(&context, &name, &item, position))
                        .await?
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

/// Whether `count` items already reach the `max_items()` setting for `context`.
async fn at_most(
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
    InvalidArguments("The item has changed. Open the confirmation again.").error(context)
}

fn copy_item(context: &Context, path: &str, item: &str, mut copy: Value) -> Value {
    let identity = context.items.get(path).and_then(Option::as_deref);
    if let Some(identity) = identity {
        copy[identity] = Value::Null;
    }

    // Descendants precede their parents so each lookup still uses the original item keys.
    let prefix = format!("{path}.{item}.");
    for (child, selector) in context.items.iter().rev() {
        if identity.is_none() && selector.is_none() {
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
            if let Some(selector) = selector {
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
fn insert_after(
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
fn items(context: &Context, path: &str) -> Map<String, Value> {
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
