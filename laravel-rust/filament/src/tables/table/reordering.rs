use std::collections::{BTreeMap, BTreeSet};

use laravel::OrAbort;
use laravel::auth::Access;
#[cfg(feature = "database")]
use laravel::{
    db,
    model::{Field, Model},
};
use laravel_core::crypt::hmac;
use serde::Deserialize;
#[cfg(feature = "database")]
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{Arguments, Direction, PaginationMode, Record, Table};
use crate::actions::Action;
use crate::forms::CallbackFuture;
#[cfg(feature = "database")]
use crate::models::TenantOwnership;
#[cfg(feature = "database")]
use crate::panel::tenancy::Verified;
#[cfg(feature = "database")]
use crate::persistence::{model::uses_model_connection, save_record_order};
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::filters::BaseFilter;
use crate::resources::{AttributeName, IntoDefaultSort, ResolvedList, Rule, invalid_selection};
#[cfg(feature = "database")]
use crate::resources::{ListQuery, Resource, attribute_value};
use crate::schemas::Node;
use crate::{Color, Context, Schema, localization, tree};

type Hook = Box<dyn Fn(Context, Vec<String>) -> CallbackFuture<()> + Send + Sync>;
type Trigger = Box<dyn Fn(&Context, Action, bool) -> Action + Send + Sync>;

pub(super) struct ReorderingSettings<A> {
    pub(super) column: Option<Rule<A, Option<AttributeName>>>,
    direction: Rule<A, Direction>,
    condition: Prop<bool>,
    authorization: Prop<Access>,
    paginated: Prop<bool>,
    trigger: Option<Trigger>,
    pub(super) save: Option<Box<Action>>,
    before: Option<Hook>,
    after: Option<Hook>,
}

impl<A> Default for ReorderingSettings<A> {
    fn default() -> Self {
        Self {
            column: None,
            direction: Direction::Asc.into(),
            condition: true.into(),
            authorization: true.into(),
            paginated: false.into(),
            trigger: None,
            save: None,
            before: None,
            after: None,
        }
    }
}

impl<A> ReorderingSettings<A> {
    pub(super) async fn resolve(
        &self,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<()> {
        arguments.reorder = None;
        arguments.position_attributes.clear();
        if arguments.controls_only || (!arguments.rendering && arguments.movement.is_none()) {
            return Ok(());
        }
        if let Some(column) = self.column.as_ref().and_then(|rule| (rule.0)(access))
            && !column.name.trim().is_empty()
            && !context
                .record_action_parent
                .as_ref()
                .is_some_and(|parent| parent.disabled)
            && context.viewer_key().await?.is_some()
            && self.condition.resolve(context).await?
        {
            if let Some(action) = &self.save
                && !action.is_authorized(context).await?
            {
                if arguments.requires_reordering() {
                    return Err(laravel::abort(403));
                }
                return Ok(());
            }
            arguments.reorder = Some(Reordering {
                column,
                direction: (self.direction.0)(access),
                paginated: self.paginated.resolve(context).await?,
                #[cfg(feature = "database")]
                saving: arguments.movement.is_some(),
                #[cfg(feature = "database")]
                database_column: column.name,
            });
            arguments.check_reorder_access(self.authorization.resolve(context).await?)?;
        }
        if arguments.requires_reordering() && arguments.reorder.is_none() {
            return Err(laravel::abort(403));
        }
        Ok(())
    }

    pub(super) async fn trigger(
        &self,
        context: &Context,
        active: bool,
    ) -> laravel::Result<Option<Node>> {
        let (label, icon) = if active {
            (
                "filament-tables::table.actions.disable_reordering.label",
                "tables::actions.disable-reordering",
            )
        } else {
            (
                "filament-tables::table.actions.enable_reordering.label",
                "tables::actions.enable-reordering",
            )
        };
        let mut action = Action::new("reorderRecords")
            .label(localization::get(label))
            .icon_button()
            .icon(icon)
            .color(Color::Gray);
        if let Some(modify) = &self.trigger {
            action = modify(context, action, active);
        }
        let tree = tree::root(&Schema::new([action]), context).await?;
        let mut nodes = tree
            .render_all(&tree.roots, context, context.state())
            .await?;
        Ok(nodes.pop().filter(|node| !node.hidden))
    }

    pub(super) async fn save<Fut>(
        &self,
        context: &Context,
        window: &OrderedWindow,
        persist: impl FnOnce() -> Fut,
    ) -> laravel::Result<()>
    where
        Fut: Future<Output = laravel::Result<()>>,
    {
        if let Some(before) = &self.before {
            before(context.clone(), window.order.clone()).await?;
        }
        if let Some(action) = &self.save {
            action
                .run_shared(
                    context,
                    Map::from_iter([
                        ("order".to_owned(), json!(window.order)),
                        ("positions".to_owned(), json!(window.positions)),
                    ]),
                )
                .await?;
        } else {
            persist().await?;
        }
        if let Some(after) = &self.after {
            after(context.clone(), window.order.clone()).await?;
        }
        Ok(())
    }
}

impl<A> Table<A> {
    /// Enables reordering by an integer field, model column or caller-dependent choice.
    #[must_use]
    pub fn reorderable<Kind>(mut self, column: impl IntoDefaultSort<A, Kind>) -> Self {
        self.reordering.column = Some(column.into_default_sort());
        self.reordering.direction = Direction::Asc.into();
        self
    }

    /// Removes reordering.
    #[must_use]
    pub fn without_reordering(mut self) -> Self {
        self.reordering.column = None;
        self
    }

    /// Restricts when reordering is enabled.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or context callback.
    #[must_use]
    pub fn reorderable_condition(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.reordering.condition = condition.into();
        assert!(
            !self.reordering.condition.is_expression(),
            "reordering does not support form expressions"
        );
        self
    }

    /// Orders by descending positions instead of ascending ones when set to `Direction::Desc`.
    #[must_use]
    pub fn reorderable_direction(mut self, direction: impl Into<Rule<A, Direction>>) -> Self {
        self.reordering.direction = direction.into();
        self
    }

    /// Checks a permission in addition to the resource's reorder policy.
    #[must_use]
    pub fn authorize_reorder(mut self, decision: impl Into<Prop<Access>>) -> Self {
        self.reordering.authorization = decision.into();
        self
    }

    /// Limits moves to the current page instead of showing all matching records.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or context callback.
    #[must_use]
    pub fn paginated_while_reordering(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.reordering.paginated = condition.into();
        assert!(
            !self.reordering.paginated.is_expression(),
            "pagination does not support form expressions"
        );
        self
    }

    /// Customizes the trigger for starting or finishing reordering.
    #[must_use]
    pub fn reorder_records_trigger_action(
        mut self,
        modify: impl Fn(&Context, Action, bool) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.reordering.trigger = Some(Box::new(modify));
        self
    }

    /// Restores the default trigger.
    #[must_use]
    pub fn without_reorder_records_trigger_action(mut self) -> Self {
        self.reordering.trigger = None;
        self
    }

    /// Saves through a registered action bound with `for_user()`. Its input receives `order` and `positions`.
    #[must_use]
    pub fn reorder_records_using(mut self, action: Action) -> Self {
        self.reordering.save = Some(Box::new(action));
        self
    }

    /// Restores the default model update.
    #[must_use]
    pub fn without_reorder_records_using(mut self) -> Self {
        self.reordering.save = None;
        self
    }

    /// Runs with the new order of keys before saving an authorized move.
    #[must_use]
    pub fn before_reordering<Fut>(
        mut self,
        hook: impl Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.reordering.before = Some(Box::new(move |context, order| {
            Box::pin(hook(context, order))
        }));
        self
    }

    /// Removes the before hook.
    #[must_use]
    pub fn without_before_reordering(mut self) -> Self {
        self.reordering.before = None;
        self
    }

    /// Runs after saving, before a model query's transaction commits.
    #[must_use]
    pub fn after_reordering<Fut>(
        mut self,
        hook: impl Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.reordering.after = Some(Box::new(move |context, order| {
            Box::pin(hook(context, order))
        }));
        self
    }

    /// Removes the after hook.
    #[must_use]
    pub fn without_after_reordering(mut self) -> Self {
        self.reordering.after = None;
        self
    }

    pub(super) async fn reorder_table(
        &self,
        context: &Context,
        input: Map<String, Value>,
    ) -> laravel::Result<()>
    where
        A: Send + Sync + 'static,
    {
        if input.contains_key("key")
            || input.contains_key("selection")
            || input.get("reordering") != Some(&Value::Bool(true))
        {
            return Err(laravel::abort(422));
        }
        let input = Value::Object(input);
        let mut arguments: Arguments =
            serde_json::from_value(input.clone()).map_err(|_| laravel::abort(422))?;
        arguments.movement = Some(serde_json::from_value(input).map_err(|_| laravel::abort(422))?);
        arguments.direction()?;
        let mut save = async || {
            let caller = self.caller(context).await?;
            self.select(context, &caller, &mut arguments).await?;
            Ok(())
        };
        #[cfg(feature = "database")]
        if self.query.is_some() {
            let connection = self
                .model_connection
                .map_or_else(db::default_connection, db::connection)?;
            return connection.transaction(async |_| save().await).await;
        }
        save().await
    }

    pub(super) async fn capture(
        &self,
        context: &Context,
        arguments: &mut Arguments,
        list: &ResolvedList<A>,
        rows: Vec<(String, Option<String>)>,
        slots: Vec<Value>,
    ) -> laravel::Result<Option<OrderedWindow>> {
        let reorder = arguments.active_reordering().expect("reorder mode");
        #[cfg(feature = "database")]
        let scope = (
            &arguments.tab,
            self.component.resource_reads.as_ref(),
            Verified::current().map(|tenant| tenant.identity),
        );
        #[cfg(not(feature = "database"))]
        let scope = ();
        let partial = reorder.paginated
            || !list.values.is_empty()
            || list.search.search.is_some()
            || !list.search.column_searches.is_empty();
        #[cfg(feature = "database")]
        let partial = partial
            || scope.0.is_some()
            || scope.1.first().is_some_and(|(_, name)| name.is_some())
            // A ternary filter's blank query hides records without a value.
            || list.filters.iter().any(|filter| {
                matches!(filter, BaseFilter::Ternary(ternary) if ternary.query(None).is_some())
            });
        let binding = serde_json::to_vec(&(
            "filament.tableReordering",
            context.panel_id(),
            context.viewer_key().await?.or_abort(403)?,
            context.request().uri().path(),
            context.surface_path.as_ref(),
            context.component_key.as_deref(),
            context.container(),
            scope,
            (
                reorder.column.name,
                reorder.direction == Direction::Desc,
                reorder.paginated,
                arguments.page,
                list.size,
            ),
            list.values.iter().collect::<BTreeMap<_, _>>(),
            &list.search.search,
            &list.search.column_searches,
            &rows,
            &slots,
        ))?;
        let encrypter = context.request().encrypter()?;
        let Some(movement) = &arguments.movement else {
            arguments.reorder_token = Some(hmac::sign(encrypter.key(), [binding]));
            return Ok(None);
        };
        let keys = rows.iter().map(|(key, _)| key).collect::<BTreeSet<_>>();
        if !hmac::verify(encrypter.key(), [binding], &movement.reorder_token)
            || keys.len() != rows.len()
            || keys.iter().any(|key| key.is_empty())
        {
            return Err(laravel::abort(409));
        }
        let mut order: Vec<_> = rows.into_iter().map(|(key, _)| key).collect();
        let from = order
            .iter()
            .position(|key| *key == movement.moved_key)
            .or_abort(409)?;
        let to = usize::try_from(movement.to_index)
            .ok()
            .filter(|index| *index < order.len())
            .or_abort(409)?;
        if from == to {
            return Ok(None);
        }
        let moved = order.remove(from);
        order.insert(to, moved);
        if !partial {
            let mut positions = (1..=i64::try_from(order.len())?).collect::<Vec<_>>();
            if reorder.direction == Direction::Desc {
                positions.reverse();
            }
            return Ok(Some(OrderedWindow { order, positions }));
        }
        let positions = slots
            .iter()
            .map(|slot| position(slot).or_abort(422))
            .collect::<laravel::Result<Vec<_>>>()?;
        if positions.iter().collect::<BTreeSet<_>>().len() != positions.len() {
            return Err(laravel::abort(422));
        }
        Ok(Some(OrderedWindow { order, positions }))
    }

    #[cfg(feature = "database")]
    pub(super) async fn reorder_models<M: Model + Serialize>(
        &self,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
        resource: Option<&Resource<M, A>>,
        query: &ListQuery<M, A>,
        models: &[M],
    ) -> laravel::Result<()> {
        let reorder = arguments.active_reordering().expect("reorder mode");
        let column = reorder.field::<M>()?;
        let mut rows = Vec::with_capacity(models.len());
        let mut slots = Vec::with_capacity(models.len());
        for model in models {
            let version = resource
                .map(|resource| resource.read_identifier(access, model))
                .transpose()?
                .flatten();
            rows.push((M::META.key.get(model).to_string(), version));
            slots.push(attribute_value((column.value)(model))?);
        }
        let window = self
            .capture(context, arguments, &query.list, rows, slots)
            .await?;
        if arguments.movement.is_none() {
            return Ok(());
        }
        if models.iter().any(|model| !uses_model_connection(model)) {
            return Err(laravel::Error::msg(
                "reordering requires the model's configured connection",
            ));
        }
        if let Some(resource) = resource {
            // Shared resource reads don't broaden the panel's writable tenant scope.
            if let Some(owner) = TenantOwnership::<M>::for_model(context)?
                && resource
                    .tenant_ownership()?
                    .is_none_or(|scope| scope.column != owner.column)
            {
                let keys = models.iter().map(|model| M::META.key.get(model).clone());
                if owner.new_query().find_many(keys).await?.len() != models.len() {
                    return Err(laravel::abort(403));
                }
            }
            for model in models {
                resource.authorize_view(access, model).await?;
                resource.authorize_edit(access, model).await?;
            }
        }
        arguments.authorize_positions(models).await?;
        let Some(window) = window else {
            return Ok(());
        };
        // Report a changed page before checking whether its new positions are usable.
        if query.tied_boundary {
            return Err(laravel::abort(422));
        }
        self.reordering
            .save(context, &window, || {
                save_record_order(
                    context,
                    &query.query,
                    models,
                    column,
                    &window.order,
                    &window.positions,
                )
            })
            .await
    }
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
pub(super) struct Movement {
    moved_key: String,
    to_index: i64,
    reorder_token: String,
}

pub(super) struct OrderedWindow {
    order: Vec<String>,
    positions: Vec<i64>,
}

impl OrderedWindow {
    pub(super) fn check_neighbor(
        &self,
        neighbor: Option<&Record<String>>,
        field: &str,
    ) -> laravel::Result<()> {
        let slot = neighbor
            .and_then(|record| record.attributes.get(field))
            .and_then(position)
            .or_abort(422)?;
        if self.positions.contains(&slot) {
            return Err(laravel::abort(422));
        }
        Ok(())
    }
}

#[derive(Clone, Copy, Debug)]
pub(crate) struct Reordering {
    pub(super) column: AttributeName,
    pub(crate) direction: Direction,
    pub(crate) paginated: bool,
    #[cfg(feature = "database")]
    pub(crate) saving: bool,
    #[cfg(feature = "database")]
    pub(crate) database_column: &'static str,
}

#[cfg(feature = "database")]
impl Reordering {
    pub(super) fn resolve_column<M: Model, A>(
        &mut self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<()> {
        self.column.resolve::<M>()?;
        if let Some((table, name)) = self.column.name.split_once('.')
            && table == M::META.table
        {
            self.column.name = name;
        }
        self.database_column = self.field::<M>()?.name;
        if self.saving {
            let panel = TenantOwnership::<M>::for_model(context)?;
            let resource = resource
                .map(Resource::tenant_ownership)
                .transpose()?
                .flatten();
            if panel
                .iter()
                .chain(&resource)
                .any(|owner| owner.column.eq_ignore_ascii_case(self.database_column))
            {
                return Err(laravel::abort(403));
            }
        }
        Ok(())
    }

    fn field<M: Model>(&self) -> laravel::Result<&'static Field<M>> {
        M::META
            .columns
            .iter()
            .find(|column| {
                column.field == self.column.name
                    && !column.name.eq_ignore_ascii_case(M::META.key.name())
            })
            .ok_or_else(|| laravel::Error::msg("reorder by a position field on the model"))
    }

    pub(crate) async fn locked_records<M: Model>(
        &self,
        query: &db::Builder<M>,
        page: u64,
        size: u64,
    ) -> laravel::Result<(Vec<M>, bool)> {
        let query = query.clone().lock_for_update();
        if !self.paginated {
            return Ok((query.get().await?, false));
        }
        // Include one neighbor on either side: a repeated slot may straddle a page boundary.
        let offset = (page - 1).saturating_mul(size);
        let start = usize::from(offset != 0);
        let mut models = query
            .offset(offset.saturating_sub(1))
            .limit(size + 1 + start as u64)
            .get()
            .await?;
        let column = self.field::<M>()?;
        let end = start + usize::try_from(size)?;
        let mut tied_boundary = false;
        for boundary in [start, end] {
            if boundary > 0
                && boundary < models.len()
                && attribute_value((column.value)(&models[boundary - 1]))?
                    == attribute_value((column.value)(&models[boundary]))?
            {
                tied_boundary = true;
                break;
            }
        }
        models.truncate(end);
        if start != 0 && !models.is_empty() {
            models.remove(0);
        }
        Ok((models, tied_boundary))
    }
}

impl Arguments {
    pub(super) async fn check_position_view<A>(&mut self, table: &Table<A>) -> laravel::Result<()> {
        let Some(reorder) = self.reorder else {
            return Ok(());
        };
        self.position_attributes.extend(
            table
                .columns
                .iter()
                .filter(|column| column.cell.name.name == reorder.column.name)
                .filter_map(|column| column.cell.attribute_case.clone()),
        );
        for attribute in &self.position_attributes {
            let decision = attribute.view_authorization_response(None::<&()>).await?;
            if !decision.allowed() {
                return self.check_reorder_access(decision);
            }
        }
        Ok(())
    }

    pub(super) async fn authorize_positions<M: Clone + Send + Sync + 'static>(
        &self,
        records: &[M],
    ) -> laravel::Result<()> {
        for attribute in &self.position_attributes {
            for record in records {
                attribute
                    .view_authorization_response(Some(record))
                    .await?
                    .authorize()?;
                attribute
                    .update_authorization_response(Some(record))
                    .await?
                    .authorize()?;
            }
        }
        Ok(())
    }

    pub(super) fn active_reordering(&self) -> Option<Reordering> {
        self.reorder.filter(|_| self.reordering)
    }

    fn requires_reordering(&self) -> bool {
        self.movement.is_some() || (self.reordering && self.edit.is_some())
    }

    pub(super) fn check_reorder_access(&mut self, decision: Access) -> laravel::Result<()> {
        if self.requires_reordering() {
            decision.authorize()?;
        } else if !decision.allowed() {
            self.reorder = None;
        }
        Ok(())
    }

    pub(super) fn reorder_mode(&self, mode: PaginationMode) -> laravel::Result<PaginationMode> {
        if let Some(reorder) = self.active_reordering() {
            if !reorder.paginated && self.page != 1 {
                return Err(invalid_selection("page"));
            }
            if mode == PaginationMode::Cursor {
                return Ok(PaginationMode::Simple);
            }
        }
        Ok(mode)
    }
}

fn position(slot: &Value) -> Option<i64> {
    slot.as_i64().or_else(|| {
        let text = slot.as_str()?;
        let number = text.parse::<i64>().ok()?;
        (number.to_string() == text).then_some(number)
    })
}
