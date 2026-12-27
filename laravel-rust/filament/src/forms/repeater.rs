use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::{Map, Value, json};

use super::item_actions::{
    ADD, ButtonLabel, CLONE, DELETE, HasItemActions, ItemActions, ItemPermissions, REORDER,
    RepeaterAction, action_builder,
};
use super::item_count::ItemCount;
use super::{BoxFuture, Field, FieldBase, ResolvedField};
use crate::actions::Action;
use crate::expression::Expression;
use crate::props::{Prop, Props};
use crate::schemas::{
    Component, ComponentSchema, CustomComponent, Inner, Method, Responsive, TableColumn,
};
use crate::{Alignment, Attributes, Context, Schema};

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
    item_actions: ItemActions,
    extra_item_actions: Prop<Vec<Action>>,
    table: Prop<Vec<TableColumn>>,
    /// Whether [`Repeater::table_from_schema`] builds the columns from the item schema.
    table_from_schema: bool,
    default_items: Prop<usize>,
    item_count: ItemCount,
    add_action_label: Prop<String>,
    add_between_action_label: Prop<String>,
    add_action_alignment: Prop<Alignment>,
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

impl Repeater {
    /// Creates a repeater for the form value `name`, which starts with one empty item. Until
    /// [`Repeater::label`] sets one, its label comes from the name.
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("repeater", name),
            schema: Prop::fixed(Schema::default()),
            item_actions: ItemActions::default(),
            extra_item_actions: Prop::fixed(Vec::new()),
            table: Prop::fixed(Vec::new()),
            table_from_schema: false,
            default_items: Prop::fixed(1),
            item_count: ItemCount::default(),
            add_action_label: Prop::fixed(String::new()),
            add_between_action_label: Prop::fixed(String::new()),
            add_action_alignment: Prop::fixed(Alignment::Center),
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
        self.item_actions.addable = addable.into();
        self
    }

    /// Sets whether the user can add an item between two others, `false` until it's set: a
    /// `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows. It needs [`Repeater::addable`] too.
    #[must_use]
    pub fn add_between(mut self, add_between: impl Into<Prop<bool>>) -> Self {
        self.item_actions.add_between = add_between.into();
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
        self.item_actions.deletable = deletable.into();
        self.with_item_permissions()
    }

    /// Sets whether the user can clone an item, `false` until it's set, for each item as
    /// [`Repeater::deletable`] is. A copy starts without record selectors, so saving a
    /// relationship creates new records for it and its children.
    #[must_use]
    pub fn cloneable(mut self, cloneable: impl Into<Prop<bool>>) -> Self {
        self.item_actions.cloneable = cloneable.into();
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
        !self.item_actions.has_customized()
            && self.extra_item_actions.value().is_some_and(Vec::is_empty)
            && self.item_actions.addable.is_local()
            && self.item_actions.add_between.is_local()
            && self.item_actions.deletable.is_local()
            && self.item_actions.cloneable.is_local()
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
            .or_translated_if_blank(RepeaterAction::AddBetween.label());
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
                .insert(
                    "cloneable",
                    self.item_actions.cloneable.value() != Some(&false),
                )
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
                ("addable", &self.item_actions.addable),
                ("addBetween", &self.item_actions.add_between),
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
            if self.item_actions.deletable.value() != Some(&true) {
                props = props
                    .prop("deletable", &self.item_actions.deletable, context)
                    .await?;
            }
            if self.item_actions.cloneable.value().is_none() {
                props = props
                    .prop("cloneable", &self.item_actions.cloneable, context)
                    .await?;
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
        let mut slots = self.action_slots(context, item);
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
        problems.extend(self.item_actions.problems());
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
    crate::localization::replace(
        "filament-forms::components.repeater.actions.add.label",
        &[("label", ResolvedField::lcfirst_preserving_acronyms(label))],
    )
}

impl HasItemActions for Repeater {
    fn item_actions(&self) -> &ItemActions {
        &self.item_actions
    }

    fn item_permissions(&self) -> ItemPermissions {
        ItemPermissions {
            deletable: self.item_actions.deletable.clone(),
            reorderable: self.reorderable_setting(),
        }
    }

    fn button_label(&self, operation: RepeaterAction) -> ButtonLabel {
        let label = self.field.label.clone();
        let add = self.add_action_label.clone();
        let between = self.add_between_action_label.clone();
        Arc::new(move |field: Context| {
            let (label, add, between) = (label.clone(), add.clone(), between.clone());
            Box::pin(async move {
                match operation {
                    RepeaterAction::Add => {
                        let label = add_label(&label.resolve(&field).await?);
                        add.or_if_blank(label).scoped(&field).await
                    }
                    RepeaterAction::AddBetween => {
                        between
                            .or_translated_if_blank(operation.label())
                            .scoped(&field)
                            .await
                    }
                    _ => Ok(Prop::translated(operation.label())),
                }
            })
        })
    }

    fn max_items(&self) -> Prop<Option<u32>> {
        self.item_count.max.clone()
    }
}
