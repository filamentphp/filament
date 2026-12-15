use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::str;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::{
    BoxFuture, CallbackFuture, DEFAULT_MAX_ITEMS_FOR_PROCESSING, Field, FieldBase, Limit,
    ResolvedField, join,
};
use crate::actions::Action;
use crate::props::{Prop, Props};
use crate::schemas::{
    Component, ComponentSchema, CustomComponent, Method, Responsive, TableColumn,
};
use crate::{Alignment, Context, Schema};

/// The operations that have customizable repeater buttons.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
#[non_exhaustive]
pub enum RepeaterAction {
    /// Appends an item.
    Add,
    /// Moves an item toward the start.
    MoveUp,
    /// Moves an item toward the end.
    MoveDown,
    /// Copies an item.
    Duplicate,
    /// Removes an item.
    Delete,
    /// Inserts an item after this one.
    AddBetween,
}

impl RepeaterAction {
    fn name(self) -> &'static str {
        match self {
            Self::Add => "add",
            Self::AddBetween => "addBetween",
            Self::MoveUp => "moveUp",
            Self::MoveDown => "moveDown",
            Self::Duplicate => "duplicate",
            Self::Delete => "delete",
        }
    }
}

#[derive(Clone)]
struct Customize(Arc<dyn Fn(Context, Action) -> CallbackFuture<Component> + Send + Sync>);

impl fmt::Debug for Customize {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Customize").finish_non_exhaustive()
    }
}

macro_rules! action_builder {
    ($name:ident, $operation:ident) => {
        #[doc = concat!("Replaces the callback customizing the `", stringify!($operation), "` button. Return the action or another component.")]
        #[must_use]
        pub fn $name<C, F, Fut>(mut self, configure: F) -> Self
        where C: Into<Component>, F: Fn(Context, Action) -> Fut + Send + Sync + 'static,
            Fut: Future<Output=laravel::Result<C>> + Send + 'static,
        {
            self.actions.insert(RepeaterAction::$operation, Customize(Arc::new(move |context, action| {
                let future = configure(context, action);
                Box::pin(async move { future.await.map(Into::into) })
            })));
            self
        }
    };
}

/// A list of items that each hold the same fields, which the user adds, deletes, duplicates and
/// reorders, unless [`Repeater::addable`], [`Repeater::deletable`], [`Repeater::duplicable`] or
/// [`Repeater::reorderable`] prevent it. Their fields stay editable either way.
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
    table: Prop<Vec<TableColumn>>,
    add_action_label: Prop<String>,
    add_between_action_label: Prop<String>,
    add_action_alignment: Prop<Alignment>,
    addable: Prop<bool>,
    add_between: Prop<bool>,
    deletable: Prop<bool>,
    duplicable: Prop<bool>,
    reorderable: Prop<bool>,
    record_identity: bool,
    /// The name of the one field each item holds, while [`Repeater::simple`] sets it.
    simple_item: Option<String>,
}

field_builders!(Repeater);

/// The method names of a repeater, which change its items.
const ADD: &str = "add";
const DELETE: &str = "delete";
const DUPLICATE: &str = "duplicate";
const REORDER: &str = "reorder";

impl Repeater {
    /// Creates a repeater for the form value `name`. Until [`Repeater::label`] sets one, its
    /// label comes from the name.
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("repeater", name),
            schema: Prop::fixed(Schema::default()),
            actions: BTreeMap::new(),
            table: Prop::fixed(Vec::new()),
            add_action_label: Prop::fixed(String::new()),
            add_between_action_label: Prop::fixed(String::new()),
            add_action_alignment: Prop::fixed(Alignment::Start),
            addable: Prop::fixed(true),
            add_between: Prop::fixed(false),
            deletable: Prop::fixed(true),
            duplicable: Prop::fixed(true),
            reorderable: Prop::fixed(true),
            record_identity: false,
            simple_item: None,
        }
    }

    action_builder!(modify_add_action_using, Add);
    action_builder!(modify_add_between_action_using, AddBetween);
    action_builder!(modify_move_up_action_using, MoveUp);
    action_builder!(modify_move_down_action_using, MoveDown);
    action_builder!(modify_duplicate_action_using, Duplicate);
    action_builder!(modify_delete_action_using, Delete);

    /// Restores one default button without evaluating its previous callback.
    #[must_use]
    pub fn reset_action(mut self, action: RepeaterAction) -> Self {
        self.actions.remove(&action);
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
        self.field.item_columns = Some(columns.into().checked());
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
    /// An empty list clears the table.
    #[must_use]
    pub fn table(mut self, columns: impl Into<Prop<Vec<TableColumn>>>) -> Self {
        self.table = columns.into();
        if self.has_table() {
            self.simple_item = None;
        }
        self
    }

    fn has_table(&self) -> bool {
        !self.table.value().is_some_and(Vec::is_empty)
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
        self.schema = Prop::fixed(Schema::new([field]));
        self
    }

    /// Sets the label of the button that adds an item, which is "Add to" and the repeater's
    /// label until it's set to text that isn't empty: text, a closure that works it out from the
    /// [`Context`] each time the form renders, such as from how many items there are, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn add_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.add_action_label = label.into();
        self
    }

    /// Sets where the add button sits under the items, [`Alignment::Start`] until it's set: an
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

    /// Sets the label of the buttons that add an item between two others, which is "Insert
    /// between" until it's set to text that isn't empty: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn add_between_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.add_between_action_label = label.into();
        self
    }

    /// Sets whether the user can delete an item, `true` until it's set: a `bool`, a closure, or
    /// an [`Expression`](crate::expression::Expression) that the browser follows. It's worked out
    /// for each item, inside it, so `context.get("status")` reads the item's `status`. The
    /// server checks it again for a `delete` request, not when submitting the list.
    #[must_use]
    pub fn deletable(mut self, deletable: impl Into<Prop<bool>>) -> Self {
        self.deletable = deletable.into();
        self
    }

    /// Sets whether the user can duplicate an item, `true` until it's set, for each item as
    /// [`Repeater::deletable`] is. A repeater with [`Repeater::record_identity`] never
    /// duplicates.
    #[must_use]
    pub fn duplicable(mut self, duplicable: impl Into<Prop<bool>>) -> Self {
        self.duplicable = duplicable.into();
        self
    }

    /// Sets whether the user can reorder the items, `true` until it's set: a `bool`, a closure,
    /// or an [`Expression`](crate::expression::Expression) that the browser follows. The server
    /// checks it again for a `reorder` request, not when submitting the list.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = reorderable.into();
        self
    }

    /// Stores each item's position, starting at 1, in an integer column of the related model,
    /// such as `Comment::position`, when a [`relationship()`](Self::relationship) saves, and
    /// loads the items in that order. It makes the items [`reorderable()`](Self::reorderable).
    /// No field is needed for the column.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn order_column(mut self, column: impl Into<crate::persistence::OrderColumn>) -> Self {
        self.field.order_column(column);
        self.reorderable(true)
    }

    /// Carries each item's untrusted `_record` selector for an owned collection mapping.
    /// This does not load or save records by itself. Record copying is disabled.
    #[must_use]
    pub fn record_identity(mut self, enabled: bool) -> Self {
        self.record_identity = enabled;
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
            && self.add_action_label.is_local()
            && self.add_between_action_label.is_local()
            && self.add_action_alignment.is_local()
    }

    fn supports_local_item_controls(&self) -> bool {
        self.actions.is_empty()
            && self.addable.is_local()
            && self.add_between.is_local()
            && self.deletable.is_local()
            && self.duplicable.is_local()
            && self.reorderable.is_local()
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        let fallback = if self.field.label.is_expression() {
            String::new()
        } else {
            format!("Add to {}", field.validation_label())
        };
        let label = self.add_action_label.clone().or_if_blank(fallback);

        let add_between_action_label = self
            .add_between_action_label
            .clone()
            .or_if_blank("Insert between");

        Box::pin(async move {
            let mut props = Props::new();
            if let Some(headers) = self.table.headers(context).await? {
                props = props.insert("table", headers);
            }
            props
                .insert("simple", self.simple_item.is_some())
                .prop("addActionLabel", &label, context)
                .await?
                .prop("addable", &self.addable, context)
                .await?
                .prop("reorderable", &self.reorderable, context)
                .await?
                .prop("addBetween", &self.add_between, context)
                .await?
                .prop("addBetweenActionLabel", &add_between_action_label, context)
                .await?
                .prop("addActionAlignment", &self.add_action_alignment, context)
                .await
        })
    }

    /// Whether the item can be deleted and duplicated, each only when it's not always allowed.
    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let props = unless_allowed(Props::new(), "deletable", &self.deletable, context).await?;
            if self.item_identity().is_some() {
                return Ok(props.insert("duplicable", false));
            }
            unless_allowed(props, "duplicable", &self.duplicable, context).await
        })
    }

    /// The methods that change the repeater's items, which the browser sends in turn with the
    /// form's other changes: `add` with `{}`, or `{ "after": key }` to add the item after that
    /// one, `delete` and `duplicate` with `{ "item": key }`, and `reorder` with
    /// `{ "items": [keys] }`. An item that's gone, such as one deleted in another request,
    /// changes nothing, `reorder` puts the items it names first, in that order, and the others
    /// after them, as they were, and `add` and `duplicate` change nothing once the repeater
    /// holds its most items. Each checks the setting that allows it again, for the state the
    /// request holds, and changes nothing when it doesn't.
    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::from([
            (ADD.to_owned(), self.add()),
            (DELETE.to_owned(), self.delete()),
            (DUPLICATE.to_owned(), self.duplicate()),
            (REORDER.to_owned(), self.reorder()),
        ])
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.schema)
    }

    fn slots(&self, context: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        self.actions
            .iter()
            .filter(|(operation, _)| (**operation == RepeaterAction::Add) == item.is_none())
            .map(|(operation, configure)| {
                self.action_slot(context, *operation, configure.clone(), item)
            })
            .collect()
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
        let mut problems = Vec::new();
        if self.field.has_order_column() && !self.field.has_relationship() {
            problems.push("it has order_column() without relationship()".to_owned());
        }
        if self.simple_item.is_some() && self.item_identity().is_some() {
            problems.push(
                "it has simple() with relationship() or record_identity(), which need items that are objects"
                    .to_owned(),
            );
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
                            let label = ResolvedField::lcfirst_preserving_acronyms(
                                &label.resolve(&field).await?,
                            );
                            add.or_if_blank(format!("Add to {label}"))
                                .scoped(&field)
                                .await?
                        }
                        RepeaterAction::AddBetween => {
                            between.or_if_blank("Insert between").scoped(&field).await?
                        }
                        RepeaterAction::MoveUp => "Move up".into(),
                        RepeaterAction::MoveDown => "Move down".into(),
                        RepeaterAction::Duplicate => "Duplicate".into(),
                        RepeaterAction::Delete => "Delete".into(),
                    };
                    let mut action = Action::new("button")
                        .label(label)
                        .disabled(disabled)
                        .repeater_action(method, operation.name());
                    if !matches!(operation, RepeaterAction::Add | RepeaterAction::AddBetween) {
                        action = action.link();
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
        let scope = context.scope();
        let path = self.path();
        let identity = self.item_identity().map(ToOwned::to_owned);
        let method = match operation {
            RepeaterAction::Add | RepeaterAction::AddBetween => self.add(),
            RepeaterAction::MoveUp | RepeaterAction::MoveDown => self.reorder(),
            RepeaterAction::Duplicate => self.duplicate(),
            RepeaterAction::Delete => self.delete(),
        };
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
                        return Err(changed_item());
                    }
                    match operation {
                        RepeaterAction::AddBetween => {
                            parameters.insert("after".to_owned(), Value::String(item));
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

        Method::write(move |context: Context, Add { after }: Add| {
            let path = path(&context);
            let (max_items_for_processing, addable, add_between) = (
                max_items_for_processing.clone(),
                addable.clone(),
                add_between.clone(),
            );
            async move {
                let mut items = items(&context, &path);

                if !addable.resolve(&context).await?
                    || after.is_some() && !add_between.resolve(&context).await?
                    || items.len() >= max_items_for_processing.resolve(&context).await?
                {
                    return Ok(Value::Null);
                }

                let key = new_key(&items);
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
        let identity = self.item_identity().map(ToOwned::to_owned);
        let (path, name, deletable) =
            (self.path(), self.field.name.clone(), self.deletable.clone());

        Method::write(move |context: Context, Item { item, arguments }: Item| {
            let identity = identity.clone();
            let path = path(&context);
            let (name, deletable) = (name.clone(), deletable.clone());
            async move {
                let mut items = items(&context, &path);

                let Some((position, current)) = indexed_item(&items, &item) else {
                    return Ok(Value::Null);
                };
                if let Some(identity) = identity
                    && arguments.get("identity").is_some_and(|expected| {
                        expected != current.get(&identity).unwrap_or(&Value::Null)
                    })
                {
                    return Err(changed_item());
                }
                if !deletable
                    .resolve(&inside(&context, &name, &item, position))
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

    fn duplicate(&self) -> Method {
        let (path, name, max_items_for_processing) =
            (self.path(), self.field.name.clone(), self.limit());
        let duplicable = self.duplicable.clone();
        let copies_records = self.item_identity().is_some();

        Method::write(move |context: Context, Item { item, .. }: Item| {
            let path = path(&context);
            let (name, max_items_for_processing, duplicable) = (
                name.clone(),
                max_items_for_processing.clone(),
                duplicable.clone(),
            );
            async move {
                if copies_records {
                    return Err(laravel::abort(403));
                }
                let items = items(&context, &path);
                let Some((position, current)) = indexed_item(&items, &item) else {
                    return Ok(Value::Null);
                };

                if items.len() >= max_items_for_processing.resolve(&context).await?
                    || !duplicable
                        .resolve(&inside(&context, &name, &item, position))
                        .await?
                {
                    return Ok(Value::Null);
                }

                let key = new_key(&items);

                let copy = current.clone();
                if let Some(duplicated) = insert_after(items, &item, &key, copy) {
                    context.state().set(&path, Value::Object(duplicated));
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

        let (path, reorderable) = (self.path(), self.reorderable.clone());

        Method::write(move |context: Context, Items { items: order }: Items| {
            let path = path(&context);
            let reorderable = reorderable.clone();
            async move {
                if !reorderable.resolve(&context).await? {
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

/// The arguments of `delete` and `duplicate`.
#[derive(Deserialize)]
struct Item {
    item: String,
    #[serde(flatten)]
    arguments: Map<String, Value>,
}

fn changed_item() -> laravel::Error {
    InvalidInput::new()
        .with(
            "arguments",
            "The item has changed. Open the confirmation again.",
        )
        .into()
}

fn indexed_item<'a>(items: &'a Map<String, Value>, item: &str) -> Option<(usize, &'a Value)> {
    items
        .iter()
        .enumerate()
        .find_map(|(index, (key, value))| (key == item).then_some((index, value)))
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

/// Adds the prop `name` with `setting` unless it's always `true`, which the browser assumes
/// when the prop is left out.
async fn unless_allowed(
    props: Props,
    name: &str,
    setting: &Prop<bool>,
    context: &Context,
) -> laravel::Result<Props> {
    if setting.value() == Some(&true) {
        return Ok(props);
    }

    props.prop(name, setting, context).await
}

/// The items of the repeater at `path`, by key, in order.
fn items(context: &Context, path: &str) -> Map<String, Value> {
    match context.state().get(path) {
        Value::Object(items) => items,
        _ => Map::new(),
    }
}

/// A key for a new item that none of `items` has: eight random lowercase letters and digits.
fn new_key(items: &Map<String, Value>) -> String {
    loop {
        let key = str::random(8).to_lowercase();

        if !items.contains_key(&key) {
            return key;
        }
    }
}
