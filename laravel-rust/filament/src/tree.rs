//! A schema resolved for one request: each component with its absolute key, its state path and
//! the components inside it, including those that a `schema()` callback returns and each
//! repeater item's. Rendering, method calls, hooks, validation and the startup checks all walk
//! it, so they agree on where every component is.

use std::any::Any;
use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::iter;
use std::pin::Pin;
use std::sync::{Arc, Mutex, MutexGuard, OnceLock, PoisonError};

use laravel_http::context::{Context as LaravelContext, Internals};
use laravel_http::errors::{ErrorHandler, panic};
use serde_json::{Map, Value, json};

#[cfg(feature = "database")]
use crate::Subject;
use crate::context::{BrowserPaths, ItemScope, ItemSelector, ParentRepeater, PersistenceMode};
#[cfg(feature = "database")]
use crate::forms::SelectionKey;
use crate::forms::{
    AfterStateUpdated, Field, Form, FormState, RESOLVE_LIMIT, ResolvedField, disabled_component,
    get_path, item_keys, join, written_items,
};
use crate::infolists::{EntryScope, LazyLoadedState, LoadedState};
use crate::page::{Frame, PageState, ResourcePage};
use crate::props::{Prop, Props, attributes};
use crate::realtime::{Realtime, Subscription};
use crate::schemas::display_items;
use crate::schemas::{
    Component, CustomComponent, Inner, Layout, Method, MethodMode, Node, NodeProps, SchemaLayout,
    Surface, Surfaces, polling_milliseconds,
};
use crate::subject::{Scope, Subjects};
use crate::support::boxed;
use crate::support::state::{LazyLoadedStateGroup, sha256_hex};
#[cfg(feature = "database")]
use crate::tables::ActionTable;
use crate::tables::TableRequest;
use crate::upload::UploadTarget;
use crate::{Context, Schema, Upload};

/// How a walk finds the components inside others.
#[derive(Clone, Copy)]
pub(crate) enum Mode<'a> {
    /// For the startup checks: `schema()` callbacks don't run, each repeater has one item,
    /// `*`, and forms are entered. Carries the resource's conflict protection default.
    Static(bool),
    /// For a request, with the values of the form being walked. Forms aren't entered, since
    /// each holds its own values.
    Live {
        context: &'a Context,
        state: &'a FormState,
        discover_hidden_schemas: bool,
        schemas_hidden: bool,
    },
}

impl Mode<'_> {
    fn protects_editors(self) -> bool {
        match self {
            Self::Static(protects_editors) => protects_editors,
            Self::Live { context, .. } => context
                .request()
                .extension::<ResourcePage>()
                .is_some_and(|page| page.protects_editors),
        }
    }

    fn inherited_form(self, component: &Component) -> Option<Component> {
        let Inner::Form(form) = &*component.0 else {
            return None;
        };
        if !self.protects_editors() || !form.inherits_conflict_protection() {
            return None;
        }

        // Converting the form into a component again would rebuild its submit action.
        Some(Component(Arc::new(Inner::Form(
            form.clone().protect_against_conflicts(true),
        ))))
    }
}

/// One component of a [`Tree`], or one repeater item.
#[expect(
    clippy::struct_excessive_bools,
    reason = "each flag records an independent fact about the component"
)]
pub(crate) struct Entry {
    pub(crate) subject: Option<Arc<Scope>>,
    pub(crate) defaults: EntryScope,
    item_scopes: Arc<HashMap<String, ItemScope>>,
    /// The component, or `None` for a repeater item.
    pub(crate) component: Option<Component>,
    /// A repeater item's key.
    pub(crate) item: Option<String>,
    item_scope: Option<Arc<(String, usize)>>,
    /// The nearest field with items whose item holds it, unlike `item_scope` for any descendant.
    parent_repeater: Option<Arc<ParentRepeater>>,
    /// The item's schema size before adding action slots, which aren't table cells.
    item_component_count: usize,
    /// The absolute key, or `None` for a component without a key.
    pub(crate) key: Option<String>,
    /// The levels of the absolute key of the keyed components around it, which its relative
    /// keys start from.
    pub(crate) keys: Vec<String>,
    /// The levels of the state path of its container, which its callbacks' relative paths
    /// start from.
    pub(crate) container: Vec<String>,
    /// The state path of a field or a repeater item, or that a component's `state_path()` nests
    /// the components inside it under.
    pub(crate) path: Option<String>,
    /// Where it is among the components, such as `0/2/k3f9/1`, which finds it again in a tree
    /// resolved after the values change.
    pub(crate) location: String,
    pub(crate) parent: Option<usize>,
    pub(crate) children: Vec<usize>,
    /// Retain the resolved schema's settings, but only evaluate them when rendered.
    schema_layout: Layout,
    lazy_schema: Option<Box<Schema>>,
    /// Whether the components inside it come from a `schema()` callback.
    pub(crate) dynamic: bool,
    /// Whether an enclosing schema callback can replace this component.
    pub(crate) from_dynamic_schema: bool,
    /// A restriction inherited by descendants until a new form starts.
    field_restriction: Option<&'static str>,
    #[cfg(feature = "database")]
    table_has_bulk_actions: bool,
    /// For a bulk action, the table whose selection it runs on.
    #[cfg(feature = "database")]
    slot_table: Option<Arc<dyn ActionTable>>,
    /// Whether this collection or one around it could opt into submission while hidden.
    pub(crate) may_submit_when_hidden: bool,
    // Construction lacks settled item paths, so final withholding evaluates
    // visibility separately with its complete expression context.
    hidden_by_closure: Option<((usize, u64), bool)>,
    /// Page state that resolving it read, such as a schema callback reading page filters,
    /// which it follows when it renders.
    page_state_reads: Mutex<Vec<String>>,
    /// Visibility dependencies survive cached flags without including schema or disabled reads.
    visibility_reads: Mutex<Vec<String>>,
}

impl Entry {
    /// An entry for `component`, inside components whose absolute key is `keys`, in the
    /// container at the state path `container`, without a key or a state path of its own.
    fn new(
        component: Option<&Component>,
        keys: &[String],
        container: &[String],
        location: String,
        parent: Option<usize>,
    ) -> Self {
        Self {
            subject: None,
            defaults: EntryScope::default(),
            item_scopes: Arc::default(),
            component: component.cloned(),
            item: None,
            item_scope: None,
            parent_repeater: None,
            item_component_count: 0,
            key: None,
            keys: keys.to_vec(),
            container: container.to_vec(),
            path: None,
            location,
            parent,
            children: Vec::new(),
            schema_layout: Layout::default(),
            lazy_schema: None,
            dynamic: false,
            from_dynamic_schema: false,
            field_restriction: None,
            #[cfg(feature = "database")]
            table_has_bulk_actions: false,
            #[cfg(feature = "database")]
            slot_table: None,
            may_submit_when_hidden: false,
            hidden_by_closure: None,
            page_state_reads: Mutex::default(),
            visibility_reads: Mutex::default(),
        }
    }

    fn remember_page_state_reads(&self, paths: Vec<String>) {
        let mut reads = lock(&self.page_state_reads);
        for path in paths {
            if !reads.contains(&path) {
                reads.push(path);
            }
        }
    }

    fn remember_visibility_reads(&self, paths: Vec<String>) {
        let mut reads = lock(&self.visibility_reads);
        for path in paths {
            if !reads.contains(&path) {
                reads.push(path);
            }
        }
    }

    /// The nearest table must own the slot. A browser key cannot choose a different table.
    fn action_table(entries: &[Self], mut child: usize) -> Option<(usize, &CustomComponent)> {
        while let Some(parent) = entries[child].parent {
            if let Some(Inner::Node(node)) = entries[parent]
                .component
                .as_ref()
                .map(|component| &*component.0)
                && node.table.is_some()
            {
                let placed = entries[child].component.as_ref()?;
                return node
                    .slots
                    .iter()
                    .any(|slot| {
                        Arc::ptr_eq(&slot.0, &placed.0)
                            && matches!(&*slot.0, Inner::Node(slot) if slot.is_table_action_slot())
                    })
                    .then_some((parent, node));
            }
            child = parent;
        }
        None
    }

    fn context(&self, context: &Context) -> Context {
        self.context_in(context, &self.container)
    }

    fn context_in(&self, context: &Context, container: &[String]) -> Context {
        let mut context = context
            .at(container)
            .with_subject(self.subject.clone())
            .with_entry_scope(&self.defaults);
        context.parent_repeater.clone_from(&self.parent_repeater);
        if let Some((key, index)) = self.item_scope.as_deref()
            && (self.upload_policy().is_some()
                || matches!(self.component.as_ref().map(|component| &*component.0), Some(Inner::Node(node)) if node.uses_item_context))
        {
            return context.with_item(key, *index);
        }
        context
    }

    /// Only an owned relationship changes a persistent record's scope. A layout's
    /// callback subject can be unrelated to the record, or explicitly cleared.
    #[cfg(feature = "database")]
    fn owner(&self, entries: &[Entry], context: &Context) -> Option<Arc<Scope>> {
        let mut current = self.parent;
        while let Some(index) = current {
            let entry = &entries[index];
            if entry.item.is_some()
                || matches!(entry.component.as_ref().map(|component| &*component.0), Some(Inner::Node(node)) if node.relationship.is_some())
            {
                return entry.subject.clone();
            }
            current = entry.parent;
        }
        context.subject.clone()
    }

    async fn bind(
        &mut self,
        component: &Component,
        context: &Context,
        values: &FormState,
        inherited: Option<Arc<Scope>>,
    ) -> laravel::Result<()> {
        let (setting, own_key) = match &*component.0 {
            // A reused action or group must not replace the row selected by the table.
            Inner::Node(node) if self.defaults.record_actions && node.is_action => {
                (None, node.key.as_deref().unwrap_or_default())
            }
            Inner::Node(node) => (
                node.subject_binding().or_else(|| {
                    if inherited.is_some() {
                        return None;
                    }
                    node.action.as_ref()?.default_subject.as_ref()
                }),
                node.key.as_deref().unwrap_or_default(),
            ),
            Inner::Field(field) => (field.base().subject.as_ref(), field.key()),
            Inner::Form(_) => (None, ""),
        };
        self.subject = match setting {
            Some(subject) => {
                // Only a direct, permitted relationship may resolve its native subject.
                // Without a parent the normal resolver binds the child type but loads no row.
                #[cfg(feature = "database")]
                let mut projection = None;
                #[cfg(feature = "database")]
                let inherited = if let Inner::Node(node) = &*component.0
                    && let Some(relationship) = &node.relationship
                {
                    let parent = context.with_subject(inherited.clone());
                    let allowed = match parent.view_display() {
                        Some(display) => {
                            projection = display
                                .0
                                .related_projection(&parent, relationship.name)
                                .await?;
                            projection.is_some()
                        }
                        None => context.view_display().is_none(),
                    };
                    if allowed { inherited } else { None }
                } else {
                    inherited
                };
                let context = context
                    .at(&self.container)
                    .with_state(values.snapshot())
                    .with_subject(inherited)
                    .with_entry_scope(&self.defaults);
                self.defaults.subject_path = None;
                let bound = subject
                    .context(
                        &context,
                        &format!("{}/{}/{own_key}", self.keys.join("."), self.location),
                    )
                    .await?;
                #[cfg(feature = "database")]
                if let Some(project) = projection
                    && let Some(record) = bound.subject_instance()
                {
                    let values = project(record.as_ref())?;
                    self.subject = Some(context.view_item(record, Arc::new(values)));
                    return Ok(());
                }
                bound.subject
            }
            None => inherited,
        };
        // For a scoped action, an explicitly bound model supplies only the key.
        if let Inner::Node(node) = &*component.0
            && let Some(subject) = node
                .action
                .as_ref()
                .and_then(|action| action.scoped_subject.as_ref())
            && (setting.is_none() || self.subject.is_some())
            && (!self.defaults.record_actions
                || self
                    .subject
                    .as_deref()
                    .is_some_and(|row| !subject.already_scoped(row)))
        {
            let context = context
                .at(&self.container)
                .with_state(values.snapshot())
                .with_entry_scope(&self.defaults)
                .with_subject(self.subject.take());
            self.subject = subject
                .context(
                    &context,
                    &format!("{}/{}/{own_key}/record", self.keys.join("."), self.location),
                )
                .await?
                .subject;
        }
        Ok(())
    }

    pub(crate) fn field(&self) -> Option<&dyn Field> {
        match &*self.component.as_ref()?.0 {
            Inner::Field(field) => Some(&**field),
            _ => None,
        }
    }

    pub(crate) fn form(&self) -> Option<&Form> {
        match &*self.component.as_ref()?.0 {
            Inner::Form(form) => Some(form),
            _ => None,
        }
    }

    /// The component's `after_state_updated()` hook: a field's, or a layout component's that
    /// runs when a field inside it changes.
    pub(crate) fn hook(&self) -> Option<&AfterStateUpdated> {
        match &*self.component.as_ref()?.0 {
            Inner::Field(field) => field.after_state_updated(),
            Inner::Node(node) => node.after_state_updated.as_ref(),
            Inner::Form(_) => None,
        }
    }

    pub(crate) fn upload_policy(&self) -> Option<&Upload> {
        self.component.as_ref()?.upload_policy()
    }

    pub(crate) fn has_polling_configuration(&self) -> bool {
        matches!(
            self.component.as_ref().map(|component| &*component.0),
            Some(Inner::Node(node)) if node.polling_interval.is_some()
        )
    }

    pub(crate) fn has_lazy_loading_configuration(&self) -> bool {
        self.lazy_schema.is_some()
            || self.lazy_loaded_state().is_some()
            || matches!(
                self.component.as_ref().map(|component| &*component.0),
                Some(Inner::Node(node)) if node.lazy_loaded.is_some()
            )
    }

    /// Whether the component, its child schema or its entry state is deferred. `metadata` is the
    /// entry's [metadata context](LazyLoadedState::metadata), if worked out already.
    async fn lazy_target(
        &self,
        at: &Context,
        state: &FormState,
        metadata: Option<&Context>,
    ) -> laravel::Result<Option<LazyTarget>> {
        if let Some(lazy) = self.lazy_loaded_state() {
            let resolved;
            let metadata = if let Some(metadata) = metadata {
                metadata
            } else {
                resolved = lazy.metadata(&at.with_state(state.snapshot())).await?;
                &resolved
            };
            if lazy.condition.resolve_in(metadata, state).await? {
                return Ok(Some(LazyTarget::State));
            }
        }
        if let Some(Inner::Node(node)) = self.component.as_ref().map(|component| &*component.0)
            && let Some(condition) = &node.lazy_loaded
            && condition.resolve_in(at, state).await?
        {
            return Ok(Some(LazyTarget::Component));
        }
        if self.schema_deferred(at, state).await? {
            return Ok(Some(LazyTarget::Schema));
        }
        Ok(None)
    }

    /// Whether the component's child schema is deferred.
    async fn schema_deferred(&self, at: &Context, state: &FormState) -> laravel::Result<bool> {
        let Some(condition) = self
            .lazy_schema
            .as_deref()
            .and_then(|schema| schema.lazy_loaded.as_ref())
        else {
            return Ok(false);
        };
        if at
            .revealed_schemas
            .as_ref()
            .zip(self.key.as_ref())
            .is_some_and(|(keys, key)| keys.contains(key))
        {
            return Ok(false);
        }
        condition.resolve_in(at, state).await
    }

    fn lazy_loaded_state(&self) -> Option<&Arc<LazyLoadedState>> {
        match self.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) => node.lazy_loaded_state.as_ref(),
            _ => None,
        }
    }

    /// The methods the component's React component calls, by name. A form's own methods
    /// aren't among them: [`Form::call`] handles them by name.
    pub(crate) fn methods(&self) -> BTreeMap<String, Method> {
        match self.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) => node.methods.clone(),
            Some(Inner::Field(field)) => field.methods(),
            Some(Inner::Form(_)) | None => BTreeMap::new(),
        }
    }

    fn surfaces(&self) -> Option<&Surfaces> {
        match &*self.component.as_ref()?.0 {
            Inner::Node(node) => Some(&node.surfaces),
            Inner::Field(field) => Some(&field.base().surfaces),
            Inner::Form(form) => Some(&form.surfaces),
        }
    }

    pub(crate) fn method(&self, name: &str) -> Option<Method> {
        self.surfaces()?
            .method(name)
            .or_else(|| self.methods().remove(name))
    }

    fn field_slots(
        &self,
        field: &dyn Field,
        mode: Mode<'_>,
        item: Option<(&str, usize, usize)>,
    ) -> Vec<Component> {
        match mode {
            Mode::Static(_) => Vec::new(),
            Mode::Live { context, state, .. } => {
                field.slots(&self.context(context).with_state(state.snapshot()), item)
            }
        }
    }

    fn hidden_node(&self) -> Node {
        Node {
            kind: self.kind().to_owned(),
            key: self.key.clone(),
            hidden: true,
            ..Node::default()
        }
    }

    /// The frontend type of the component, which problems name it by.
    pub(crate) fn kind(&self) -> &str {
        match self.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) => &node.kind,
            Some(Inner::Form(_)) => "form",
            Some(Inner::Field(_)) => "field",
            None => "collection-item",
        }
    }
}

/// Whether a component is hidden, and whether it's disabled, by its own settings, and the
/// expressions of those the browser follows, as it receives them.
#[derive(Clone, Debug, Default)]
pub(crate) struct OwnFlags {
    pub(crate) hidden: bool,
    pub(crate) disabled: bool,
    pub(crate) update_denied: bool,
    pub(crate) persisted_selection: Option<Arc<Value>>,
    pub(crate) hidden_when: Option<Value>,
    pub(crate) disabled_when: Option<Value>,
}

/// Whether a component around a component is hidden, and whether one is disabled, and how the
/// browser follows them: `renders_hidden` when one is hidden by a setting the browser can't
/// follow, so it renders hidden; `locked` when one is disabled by such a setting, or the form
/// is; and `disabled_when` the expressions that disable those around it.
#[derive(Clone, Debug, Default)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "each is a separate fact about the components around it"
)]
pub(crate) struct Inherited {
    pub(crate) hidden: bool,
    pub(crate) disabled: bool,
    pub(crate) renders_hidden: bool,
    pub(crate) locked: bool,
    pub(crate) disabled_when: Vec<Value>,
}

impl Inherited {
    pub(crate) fn include(&mut self, flags: OwnFlags) {
        self.hidden |= flags.hidden;
        self.renders_hidden |= flags.hidden && flags.hidden_when.is_none();
        self.disabled |= flags.disabled;

        match flags.disabled_when {
            Some(expression) => self.disabled_when.push(expression),
            None => self.locked |= flags.disabled,
        }
    }

    pub(crate) fn disabled_expression(&self, own: &OwnFlags) -> Option<Value> {
        if self.locked || own.disabled && own.disabled_when.is_none() {
            return None;
        }
        let mut expressions = self.disabled_when.clone();
        expressions.extend(own.disabled_when.clone());
        match expressions.len() {
            0 => None,
            1 => expressions.pop(),
            _ => Some(json!({"any": expressions})),
        }
    }
}

/// A field's settings for one request and state, and how the components around it and its own
/// settings hide and disable it, which rendering it needs.
pub(crate) struct Resolution {
    pub(crate) field: ResolvedField,
    pub(crate) inherited: Inherited,
    pub(crate) own: OwnFlags,
}

/// Whether the user can't change a field that the components around it, `inherited`, and its
/// own settings, `own`, hide and disable as they say, so its value is the server's: while it's
/// disabled, or hidden by a setting the browser can't follow.
pub(crate) fn from_server(inherited: &Inherited, own: &OwnFlags) -> bool {
    inherited.disabled
        || own.disabled
        || inherited.renders_hidden
        || own.hidden && own.hidden_when.is_none()
}

/// Components resolved for one request, in definition order, each before those inside it.
pub(crate) struct Tree {
    pub(crate) entries: Vec<Entry>,
    pub(crate) protects_editors: bool,
    pub(crate) persistent: bool,
    /// The values the components were resolved for.
    pub(crate) values: Arc<Map<String, Value>>,
    /// Whether each field is hidden, and whether it's disabled, by its own settings, for
    /// `values`, once worked out.
    flags: Mutex<HashMap<usize, OwnFlags>>,
    /// How the components around each entry hide and disable it for `values`, once worked out,
    /// before a component around the form disables it.
    inherited: Mutex<HashMap<usize, Inherited>>,
    /// The levels of the absolute key the components are inside, which a key with a leading
    /// `/` starts from.
    pub(crate) root_keys: Vec<String>,
    /// The components at the top, outside the others.
    pub(crate) roots: Vec<usize>,
    /// The state last compared with `values`, how many times it had changed then, and whether
    /// it held them, so a sweep over every field compares the state once. Keeping the state keeps
    /// another from taking its address, which its version includes.
    checked: Mutex<Option<(FormState, u64, bool)>>,
    /// The component with each absolute key.
    by_key: HashMap<String, usize>,
    /// The fields at each state path, in definition order.
    by_path: HashMap<String, Vec<usize>>,
    /// Fields that can derive their values, in definition order.
    pub(crate) derived_fields: Vec<usize>,
    pub(crate) paths: Arc<BrowserPaths>,
    /// Collection paths and their optional item selectors, including withheld collections.
    items: Arc<BTreeMap<String, Option<String>>>,
    /// What each `hidden()` closure returned for `values`, by entry, so working out the
    /// withheld paths doesn't run them again.
    hidden_by_closure: HashMap<usize, bool>,
    /// The tables in the page's own schema, which its components' callbacks can read.
    #[cfg(feature = "database")]
    page_tables: Option<Arc<PageTables>>,
}

/// The tables in the page's own schema, outside forms, modals and other tables.
#[cfg(feature = "database")]
#[derive(Debug)]
pub(crate) struct PageTables(pub(crate) Vec<PageTable>);

#[cfg(feature = "database")]
#[derive(Debug)]
pub(crate) struct PageTable {
    /// The table's absolute key.
    pub(crate) key: String,
    pub(crate) table: Arc<dyn crate::tables::ActionTable>,
    /// The context the table reads its records with.
    pub(crate) context: Context,
    pub(crate) hidden: bool,
    /// The table and the components around it, which can't read it.
    pub(crate) containers: Vec<usize>,
}

/// The page tables a component's callbacks can read.
#[cfg(feature = "database")]
#[derive(Clone, Debug, Default)]
pub(crate) enum PageTableReader {
    /// Outside a page, or on a page without tables.
    #[default]
    None,
    /// Inside a form or a modal.
    Refused,
    /// The component at the index in the page's tree.
    Page(Arc<PageTables>, usize),
}

impl Tree {
    pub(crate) fn definition_key(&self, index: usize) -> Option<String> {
        let mut key = self.entries[index].key.clone()?;
        // Browser item keys don't distinguish definitions. Replace them from the
        // inside out so earlier offsets stay valid.
        for ancestor in self.ancestors(index) {
            let ancestor = &self.entries[ancestor];
            if let (Some(item), Some(path)) = (&ancestor.item, &ancestor.key) {
                key.replace_range(path.len() - item.len()..path.len(), "*");
            }
        }
        Some(key)
    }

    /// The context for the component at `index`, inside its container, which reads the values
    /// of fields with items, and those the browser doesn't get, as expressions do.
    pub(crate) fn at(&self, context: &Context, index: usize) -> Context {
        let entry = &self.entries[index];
        let mut context = self.root(&entry.context(context));
        context.from_dynamic_schema |= entry.from_dynamic_schema;
        context.component_key = match entry.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) if node.kind == "table" => {
                // Preferences belong to the definition, but a cursor belongs to one item.
                context.table_definition_key = self.definition_key(index).map(Arc::from);
                #[cfg(feature = "database")]
                {
                    context.table_has_bulk_actions = entry.table_has_bulk_actions;
                }
                entry.key.as_deref()
            }
            // A timeline link cannot reconstruct a mounted surface or browser item keys.
            #[cfg(feature = "database")]
            Some(Inner::Node(node))
                if node.timeline_sources.is_some()
                    && !context.is_mounted()
                    && entry.item_scope.is_none() =>
            {
                entry.key.as_deref().filter(|key| !key.contains('*'))
            }
            _ => None,
        }
        .map(Arc::from);
        #[cfg(feature = "database")]
        {
            context.slot_table.clone_from(&entry.slot_table);
        }
        if entry
            .surfaces()
            .is_some_and(|surfaces| !surfaces.is_empty())
            && let Some(key) = self.definition_key(index)
        {
            context.surface_owner_key = Some(Arc::from(key));
        }
        if entry.upload_policy().is_some()
            && let (Some(key), Some(component)) = (&entry.key, &entry.component)
        {
            context.upload_target = Some(Arc::new(UploadTarget {
                key: key.clone(),
                component: component.clone(),
                filled_path: self.filled_path(index),
                container: entry.container.len(),
            }));
        }
        if let (Some(item), Some(parent)) = (&entry.item, entry.parent) {
            // The item entry retains its owned record for persistence. Guards use the
            // item schema's subject, just as they do when called by a repeater method.
            context
                .subject
                .clone_from(&self.entries[parent].item_scopes[item].subject);
        }
        context.item_scopes = Arc::clone(&entry.item_scopes);
        let parent = entry
            .parent
            .and_then(|parent| self.entries[parent].component.as_ref())
            .and_then(|component| match &*component.0 {
                Inner::Node(node) => Some(node),
                _ => None,
            });
        // Only the components directly inside a slot get its default triggers.
        context = match parent.and_then(|parent| parent.default_triggers.as_deref()) {
            Some((action, group)) => context.with_default_triggers(action.clone(), group.clone()),
            None => context.without_default_triggers(),
        };
        #[cfg(feature = "database")]
        {
            context.page_table_reader = if context.form_key.is_some() || context.is_mounted() {
                PageTableReader::Refused
            } else if let Some(tables) = &self.page_tables {
                PageTableReader::Page(Arc::clone(tables), index)
            } else {
                PageTableReader::None
            };
        }
        context.in_menu((entry.parent.is_none() && context.in_menu) || self.in_menu(index))
    }

    pub(crate) fn at_method(
        &self,
        context: &Context,
        index: usize,
        table: Option<Map<String, Value>>,
    ) -> Context {
        let mut called = self.at(context, index);
        // A field's table cursors and selection snapshots belong to this field instance.
        if self.entries[index].field().is_some() {
            called.component_key = self.entries[index].key.as_deref().map(Arc::from);
        }
        let owner = Entry::action_table(&self.entries, index);
        #[cfg(feature = "database")]
        if let Some(Inner::Node(node)) = self.entries[index]
            .component
            .as_ref()
            .map(|component| &*component.0)
            && node
                .action
                .as_ref()
                .is_some_and(|action| action.file.is_some())
        {
            // An export in a non-action table slot must not fall back to the model query.
            let on_table = self.ancestors(index).into_iter().any(|ancestor| {
                matches!(self.entries[ancestor].component.as_ref().map(|component| &*component.0),
                    Some(Inner::Node(node)) if node.table.is_some())
            });
            called.file_component = self.entries[index]
                .key
                .as_deref()
                .filter(|_| owner.is_some() || (!on_table && table.is_none()))
                .map(|key| (Arc::from(key), on_table));
        }
        if let Some(input) = table
            && let Some((owner, node)) = owner
            && let Some(table) = &node.table
        {
            called.table = Some(Arc::new(TableRequest {
                table: Arc::clone(table),
                context: self.at(context, owner),
                input,
            }));
        }
        called
    }

    /// Whether the action or action group `index` is drawn in a dropdown menu: its group draws
    /// its actions in a menu, or is itself drawn in one.
    fn in_menu(&self, index: usize) -> bool {
        let Some(parent) = self.entries[index].parent else {
            return false;
        };
        let Some(Inner::Node(node)) = self.entries[parent]
            .component
            .as_ref()
            .map(|component| &*component.0)
        else {
            return false;
        };
        node.action
            .as_ref()
            .and_then(|action| action.menu)
            .is_some_and(|opens| opens || self.in_menu(parent))
    }

    #[cfg(feature = "database")]
    pub(crate) fn at_owner(&self, context: &Context, index: usize) -> Context {
        // Loading a missing relationship can itself change which fields are available.
        self.at(context, index)
            .with_paths(Arc::clone(&self.items), None)
            .with_subject(self.entries[index].owner(&self.entries, context))
    }

    #[cfg(feature = "database")]
    pub(crate) fn allows_field_column(
        &self,
        context: &Context,
        index: usize,
        field: &dyn Field,
    ) -> bool {
        context.form_columns.is_none()
            || field.base().attribute.as_ref().is_none_or(|attribute| {
                self.at_owner(context, index)
                    .allows_form_column(attribute.name())
            })
    }

    /// The context for the form's own settings, which reads the values of fields with items,
    /// and those the browser doesn't get, as expressions do.
    pub(crate) fn root(&self, context: &Context) -> Context {
        // Display rows and table actions have no fields of their own. Their expressions
        // follow the enclosing form's browser paths, including any withheld fields.
        if context.entry_scope.display_only || context.record_action_parent.is_some() {
            return context.clone();
        }
        context.with_paths(Arc::clone(&self.items), Some(Arc::clone(&self.paths)))
    }

    /// Freezes write decisions before projection or submission transforms can lose helpers
    /// or the original browser item containers. Reads and recursive deletion never call it.
    #[cfg(feature = "database")]
    pub(crate) async fn relationship_conditions(
        &self,
        context: &Context,
        state: &FormState,
        submitted: &Map<String, Value>,
        prefix: &str,
        submitted_fields: &HashSet<usize>,
        input: Option<&Map<String, Value>>,
    ) -> laravel::Result<HashMap<usize, bool>> {
        let mut conditions = HashMap::new();

        for (index, entry) in self.entries.iter().enumerate() {
            let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            else {
                continue;
            };
            let Some(relationship) = &node.relationship else {
                continue;
            };
            if relationship.linked
                && self.hidden_disabled(index, context, state).await? != (false, false)
            {
                continue;
            }

            let path = entry.path.as_deref().unwrap_or_default();
            let relative = if prefix.is_empty() {
                path
            } else {
                path.strip_prefix(prefix)
                    .and_then(|path| path.strip_prefix('.'))
                    .unwrap_or(path)
            };
            if get_path(submitted, relative).is_none()
                || !self.fields().any(|(field_index, _, path)| {
                    submitted_fields.contains(&field_index)
                        // A linked layout's defaults alone must not create or unlink a record.
                        && (!relationship.linked || input.is_none_or(|input| input.contains_key(path)))
                        && self.ancestors(field_index).contains(&index)
                })
                || self
                    .ancestors(index)
                    .iter()
                    .any(|ancestor| conditions.get(ancestor) == Some(&false))
            {
                continue;
            }

            let condition = match &node.relationship_condition {
                Some(condition) => {
                    condition
                        .resolve_in(&self.at(context, index), state)
                        .await?
                }
                None => true,
            };
            conditions.insert(index, condition);
        }

        Ok(conditions)
    }

    /// Whether `state` holds the values the components were resolved for.
    fn holds(&self, state: &FormState) -> bool {
        let version = state.version();
        let mut checked = lock(&self.checked);

        match &*checked {
            Some((kept, changes, same)) if (kept.version().0, *changes) == version => *same,
            _ => {
                let same = state.holds(&self.values);
                *checked = Some((state.clone(), version.1, same));
                same
            }
        }
    }

    /// The entry with the absolute key `key`.
    pub(crate) fn index_of(&self, key: &str) -> Option<usize> {
        self.by_key.get(key).copied()
    }

    /// The only action with the absolute key `name` or, failing that, the local key `name`.
    pub(crate) fn find_action(&self, name: &str) -> Option<(usize, &CustomComponent)> {
        let action = |index: usize| match self.entries[index]
            .component
            .as_ref()
            .map(|component| &*component.0)
        {
            Some(Inner::Node(node)) if node.is_action && node.kind == "button" => {
                Some((index, node))
            }
            _ => None,
        };
        if let Some(index) = self.index_of(name) {
            return action(index);
        }
        let mut matches = (0..self.entries.len())
            .filter_map(action)
            .filter(|(_, node)| node.key.as_deref() == Some(name));
        let found = matches.next()?;
        matches.next().is_none().then_some(found)
    }

    /// The fields, each with its index and state path, in definition order.
    pub(crate) fn fields(&self) -> impl DoubleEndedIterator<Item = (usize, &dyn Field, &str)> {
        self.entries
            .iter()
            .enumerate()
            .filter_map(|(index, entry)| Some((index, entry.field()?, entry.path.as_deref()?)))
    }

    /// Place each path once, before its children. Prefer the mapped collection
    /// and its attributes over a helper's rows and defaults.
    pub(crate) fn state_fields(&self) -> impl Iterator<Item = (usize, &dyn Field, &str)> {
        self.fields_for_fill(false)
    }

    pub(crate) fn fields_for_fill(
        &self,
        prefer_collections: bool,
    ) -> impl Iterator<Item = (usize, &dyn Field, &str)> {
        self.fields().filter_map(move |(index, field, path)| {
            let indexes = &self.by_path[path];
            if indexes[0] != index {
                return None;
            }
            if indexes.len() == 1 {
                return Some((index, field, path));
            }
            // A helper may share the browser's item keys. Only a collection can fill their children.
            let collection = prefer_collections && self.items.contains_key(path);
            let mut candidates = self
                .fields_at(path)
                .filter(|(_, field)| !collection || field.item_schema().is_some())
                .peekable();
            let first = candidates.peek().copied()?;
            let (index, field) = candidates
                .find(|(_, field)| {
                    field.base().has_relationship()
                        || (self.persistent
                            && field.item_schema().is_none()
                            && field.base().has_attribute())
                })
                .unwrap_or(first);
            Some((index, field, path))
        })
    }

    /// The fields at the state path `path`, with their indexes.
    pub(crate) fn fields_at<'a>(
        &'a self,
        path: &'a str,
    ) -> impl Iterator<Item = (usize, &'a dyn Field)> {
        self.by_path
            .get(path)
            .into_iter()
            .flatten()
            .filter_map(|index| Some((*index, self.entries[*index].field()?)))
    }

    #[cfg(feature = "database")]
    pub(crate) fn shared_item_paths(&self) -> impl Iterator<Item = &str> {
        self.items
            .keys()
            .map(String::as_str)
            .filter(|path| self.by_path[*path].len() > 1)
    }

    pub(crate) fn item_paths_to_recheck(&self) -> impl Iterator<Item = &str> {
        self.items.keys().map(String::as_str).filter(|path| {
            let indexes = &self.by_path[*path];
            indexes.len() > 1 || self.entries[indexes[0]].from_dynamic_schema
        })
    }

    pub(crate) fn should_defer_dynamic_items(&self) -> bool {
        self.items.len() > 1
            && self.fields_for_fill(true).any(|(index, field, path)| {
                (!self.entries[index].from_dynamic_schema || field.item_schema().is_none())
                    && get_path(&self.values, path).is_none()
            })
    }

    /// Every field sharing the rows must be able to hold them.
    pub(crate) async fn max_items_for_processing_at(
        &self,
        context: &Context,
        path: &str,
    ) -> laravel::Result<usize> {
        let mut max = usize::MAX;
        for (index, field) in self.fields_at(path) {
            if field.item_schema().is_some() {
                max = max.min(
                    field
                        .max_items_for_processing(&self.at(context, index))
                        .await?,
                );
            }
        }
        Ok(max)
    }

    pub(crate) fn validate_form_targets(
        &self,
        context: Option<&Context>,
        surface: Option<&Surface>,
    ) -> laravel::Result<()> {
        // Live walks enter each form separately. A mounted surface has its own memo,
        // so even a dynamic action cannot address a form behind the modal.
        let collect = || {
            self.entries
                .iter()
                .filter_map(|entry| {
                    let form = entry.form()?;
                    Some((entry.key.clone()?, form.protects_against_conflicts))
                })
                .collect::<HashMap<_, _>>()
        };
        let forms = match context {
            Some(context) => context.memo().forms.get_or_init(collect),
            None => &collect(),
        };
        let deferred = |key: &str| {
            context.is_none()
                && (surface.is_some_and(|surface| surface.schema.value().is_none())
                    || self.may_be_dynamic(key))
        };
        for (index, entry) in self.entries.iter().enumerate() {
            let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            else {
                continue;
            };
            let Some(action) = &node.action else {
                continue;
            };
            let enclosing = || {
                context
                    .and_then(|context| context.form_key.as_deref())
                    .or_else(|| {
                        self.with_ancestors(index).into_iter().find_map(|index| {
                            let ancestor = &self.entries[index];
                            match &*ancestor.component.as_ref()?.0 {
                                Inner::Form(_) => ancestor.key.as_deref(),
                                Inner::Node(node)
                                    if Some(ancestor.parent?) == self.index_of("footer") =>
                                {
                                    surface?.footer_target(node).map(String::as_str)
                                }
                                _ => None,
                            }
                        })
                    })
            };
            if context.is_none()
                && let Some(target) = &action.form_component_to_save
            {
                let form = enclosing().ok_or_else(|| {
                    laravel::Error::msg("save_form_component_only() requires an enclosing form")
                })?;
                let key = format!("{form}.{target}");
                if self.index_of(&key).is_none() && !deferred(&key) {
                    return Err(laravel::Error::msg(format!(
                        "save_form_component_only() must target a component in the form: `{key}`"
                    )));
                }
            }
            let Some(refresh) = &action.refresh_form else {
                continue;
            };
            let key = refresh.form.as_deref()
                .or_else(enclosing)
                .or_else(|| surface?.apply.as_ref().map(|(key, _)| key.as_str()))
                .filter(|key| !key.trim().is_empty())
                .ok_or_else(|| laravel::Error::msg("refresh_form() requires a local key, an enclosing form or a primary modal form"))?;
            match forms.get(key) {
                Some(true) => (),
                Some(false) => {
                    return Err(laravel::Error::msg(format!(
                        "refresh_form() requires protect_against_conflicts() on form `{key}`"
                    )));
                }
                None if deferred(key) => {}
                None => {
                    return Err(laravel::Error::msg(format!(
                        "refresh_form() must address a local form `{key}`"
                    )));
                }
            }
        }
        Ok(())
    }

    /// Whether a component with the absolute key `key` may be among those that a
    /// `schema()` callback returns, which a static tree doesn't hold.
    pub(crate) fn may_be_dynamic(&self, key: &str) -> bool {
        self.entries
            .iter()
            .filter(|entry| entry.dynamic)
            .any(|entry| {
                let scope = entry.key.clone().unwrap_or_else(|| entry.keys.join("."));
                let mut target = key.split('.');

                // Static repeater items use `*` for any one item key.
                scope.is_empty()
                    || scope.split('.').all(|part| {
                        target
                            .next()
                            .is_some_and(|value| part == "*" || part == value)
                    }) && target.next().is_some()
            })
    }

    /// The levels of the state path of the field `index`, with `None` for the key of each item
    /// around it, or `None` for a component that isn't a field.
    fn filled_path(&self, index: usize) -> Option<Vec<Option<String>>> {
        let entry = &self.entries[index];
        entry.field()?;
        let mut levels: Vec<Option<String>> = entry
            .path
            .as_ref()?
            .split('.')
            .map(|level| Some(level.to_owned()))
            .collect();

        for ancestor in self.ancestors(index) {
            let item = &self.entries[ancestor];
            if item.item.is_some()
                && let Some(path) = &item.path
                && let Some(level) = levels.get_mut(path.split('.').count() - 1)
            {
                *level = None;
            }
        }

        Some(levels)
    }

    /// The components around the entry `index`, innermost first.
    pub(crate) fn ancestors(&self, index: usize) -> Vec<usize> {
        let mut ancestors = Vec::new();
        let mut current = self.entries[index].parent;

        while let Some(parent) = current {
            ancestors.push(parent);
            current = self.entries[parent].parent;
        }

        ancestors
    }

    pub(crate) fn lazy_ancestor_keys(&self, index: usize) -> impl Iterator<Item = &str> {
        iter::successors(Some(index), move |&child| self.entries[child].parent).filter_map(
            move |child| {
                // A named slot renders independently of its owner's body.
                let child = &self.entries[child];
                if child.kind() == "slot" {
                    return None;
                }
                let owner = &self.entries[child.parent?];
                owner.lazy_schema.as_ref()?;
                owner.key.as_deref()
            },
        )
    }

    pub(crate) fn reveal_lazy_ancestors(&self, index: usize, context: &mut Context) {
        for key in self.lazy_ancestor_keys(index) {
            Arc::make_mut(context.revealed_schemas.get_or_insert_with(Arc::default))
                .insert(key.to_owned());
        }
    }

    pub(crate) fn identities(&self, index: usize, state: &FormState) -> Map<String, Value> {
        self.ancestors(index)
            .into_iter()
            .filter_map(|ancestor| {
                let item = &self.entries[ancestor];
                item.item.as_ref()?;
                let identity = self.entries[item.parent?].field()?.item_identity()?;
                let path = format!("{}.{identity}", item.path.as_ref()?);
                let value = state.get(&path);
                Some((path, value))
            })
            .collect()
    }

    /// Whether a component around the entry `index`, such as a section or a repeater, is
    /// hidden, and whether one is disabled, for `state`, and how the browser follows them.
    pub(crate) async fn inherited(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Inherited> {
        let remembered = self.holds(state);
        let cached = remembered
            .then(|| lock(&self.inherited).get(&index).cloned())
            .flatten();
        let mut inherited = if let Some(inherited) = cached {
            inherited
        } else {
            let mut inherited = context
                .record_action_parent
                .as_deref()
                .cloned()
                .unwrap_or_default();

            // Ancestors own their reads; rendering a child must not claim them.
            let reads = context.memo().page_state.enter();
            for ancestor in self.ancestors(index) {
                inherited.include(self.own(ancestor, context, state).await?);
            }
            reads.leave();

            if remembered {
                lock(&self.inherited).insert(index, inherited.clone());
            }

            inherited
        };

        inherited.disabled |= context.disabled_outside();
        inherited.locked |= context.disabled_outside();

        Ok(inherited)
    }

    /// Whether the entry `index` is hidden, and whether it's disabled, by its own settings,
    /// for `state`, worked out once for the values the tree was resolved for. A repeater
    /// item has neither setting.
    pub(crate) async fn own(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<OwnFlags> {
        let entry = &self.entries[index];
        let (hidden, disabled, authorized) =
            match entry.component.as_ref().map(|component| &*component.0) {
                Some(Inner::Field(field)) => (&field.base().hidden, &field.base().disabled, None),
                Some(Inner::Node(node)) => {
                    (&node.hidden, &node.disabled, node.authorized.as_deref())
                }
                Some(Inner::Form(form)) => (&form.hidden, &form.disabled, None),
                None => return Ok(OwnFlags::default()),
            };
        let attribute = entry
            .field()
            .and_then(|field| field.base().attribute_case())
            .filter(|attribute| attribute.restricts_access());
        #[cfg(feature = "database")]
        let selection = if let Some(association) = entry
            .field()
            .and_then(|field| field.base().association.as_ref())
        {
            association
                .persisted_selection(&self.at_owner(context, index).with_state(state.snapshot()))
                .await?
        } else {
            None
        };
        #[cfg(not(feature = "database"))]
        let selection: Option<Arc<Value>> = None;
        if selection.is_none()
            && authorized.is_none()
            && attribute.is_none()
            && let (Some(hidden), Some(disabled)) = (hidden.value(), disabled.value())
        {
            return Ok(OwnFlags {
                hidden: *hidden,
                disabled: *disabled,
                ..OwnFlags::default()
            });
        }

        let remembered = self.holds(state);

        if remembered && let Some(flags) = lock(&self.flags).get(&index) {
            return Ok(flags.clone());
        }

        let context = self.at(context, index);
        let own_reads = context.memo().page_state.enter();
        let reads = context.memo().page_state.enter();
        let is_authorized = match authorized {
            Some(authorized) => authorized.resolve_in(&context, state).await?,
            None => true,
        };
        let mut flags = OwnFlags {
            hidden: !is_authorized,
            ..OwnFlags::default()
        };
        if is_authorized {
            flags.hidden = match self.hidden_by_closure.get(&index) {
                Some(hidden) if remembered => *hidden,
                // Closures run without withheld paths, since the paths depend on visibility.
                _ if !hidden.is_expression() => {
                    let without = context.with_paths(Arc::clone(&self.items), None);
                    hidden.resolve_in(&without, state).await?
                }
                _ => hidden.resolve_in(&context, state).await?,
            };
            flags.hidden_when = hidden.expression_at(&entry.container);
            // Attribute decisions apply on the server, so an expression can't lift them.
            if let Some(attribute) = attribute
                && !attribute.view_access(&context).await?.allowed()
            {
                flags.hidden = true;
                flags.hidden_when = None;
            }
        }
        let paths = reads.leave();
        entry.remember_visibility_reads(paths.clone());
        context.memo().page_state.propagate(paths);

        if is_authorized {
            flags.persisted_selection = selection;
            flags.disabled = disabled.resolve_in(&context, state).await?;
            flags.disabled_when = disabled.expression_at(&entry.container);
            if flags.persisted_selection.as_deref() == Some(&Value::Null) {
                flags.disabled = true;
                flags.update_denied = true;
                flags.disabled_when = None;
            }
            if let Some(attribute) = attribute
                && !attribute.update_access(&context).await?.allowed()
            {
                flags.disabled = true;
                flags.update_denied = true;
                flags.disabled_when = None;
            }
        }
        let paths = own_reads.leave();
        entry.remember_page_state_reads(paths.clone());
        context.memo().page_state.propagate(paths);

        if remembered {
            lock(&self.flags).insert(index, flags.clone());
        }

        Ok(flags)
    }

    #[cfg(feature = "database")]
    pub(crate) async fn hidden_schemas(
        &self,
        context: &Context,
        state: &FormState,
        inherited: bool,
    ) -> laravel::Result<HashSet<usize>> {
        let mut hidden = HashSet::new();

        for (index, entry) in self.entries.iter().enumerate() {
            if inherited || entry.parent.is_some_and(|parent| hidden.contains(&parent)) {
                hidden.insert(index);
                continue;
            }

            let prop = match entry.component.as_ref().map(|component| &*component.0) {
                Some(Inner::Field(field)) => &field.base().hidden,
                Some(Inner::Node(node)) => &node.hidden,
                _ => continue,
            };
            if prop.is_expression() {
                continue;
            }

            let own = if let Some(fixed) = prop.value() {
                *fixed
            } else if let Some(hidden) = self.hidden_by_closure.get(&index) {
                *hidden
            } else {
                let without = self
                    .at(context, index)
                    .with_paths(Arc::clone(&self.items), None);
                prop.resolve_in(&without, state).await?
            };
            if own {
                hidden.insert(index);
            }
        }

        Ok(hidden)
    }

    pub(crate) async fn server_hidden(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<bool> {
        let own = self.own(index, context, state).await?;
        Ok(own.hidden && own.hidden_when.is_none()
            || self.inherited(index, context, state).await?.renders_hidden)
    }

    /// Whether the component at `index` is hidden, and whether it's disabled, for `state`:
    /// by its own settings, or those of a component around it.
    pub(crate) async fn hidden_disabled(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<(bool, bool)> {
        let inherited = self.inherited(index, context, state).await?;
        let own = self.own(index, context, state).await?;

        Ok((
            inherited.hidden || own.hidden,
            inherited.disabled || own.disabled,
        ))
    }

    pub(crate) async fn method_context(
        &self,
        context: &Context,
        state: &FormState,
        index: usize,
        table: Option<Map<String, Value>>,
    ) -> laravel::Result<Context> {
        let mut at = self.at_method(context, index, table);
        // A table refresh renders each row's actions and editable cells separately.
        if matches!(self.entries[index].component.as_ref().map(|component| &*component.0), Some(Inner::Node(node)) if node.kind == "table")
        {
            let mut inherited = self.inherited(index, context, state).await?;
            inherited.include(self.own(index, context, state).await?);
            at.record_action_parent = Some(Arc::new(inherited));
        }
        Ok(at)
    }

    /// Whether the component at `index` can be used for `state`, to call a method that writes
    /// when `writes`: `false`, which the panel answers with a `404`, while it's hidden, and a
    /// `403` for a writing method while it's disabled.
    pub(crate) async fn usable(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
        writes: bool,
    ) -> laravel::Result<bool> {
        let (hidden, disabled) = self.hidden_disabled(index, context, state).await?;
        if disabled
            && let Some(Inner::Node(node)) = self.entries[index]
                .component
                .as_ref()
                .map(|component| &*component.0)
            && node
                .action
                .as_ref()
                .is_some_and(|action| action.requires_enabled_owner)
        {
            return Ok(false);
        }

        if hidden {
            return Ok(false);
        }

        // Opening a record action's modal reads its form but still invokes the action.
        if disabled && (writes || context.record_action.is_some()) {
            return Err(disabled_component());
        }

        Ok(true)
    }

    pub(crate) async fn upload_context(
        &self,
        component: &str,
        context: &Context,
        state: &FormState,
        writes: bool,
    ) -> laravel::Result<Context> {
        let index = self
            .index_of(component)
            .ok_or_else(|| laravel::abort(404))?;
        if self.entries[index].upload_policy().is_none()
            || !self.usable(index, context, state, writes).await?
        {
            return Err(laravel::abort(404));
        }
        let target = self.at(context, index).with_state(state.snapshot());
        if writes
            && let Some(field) = self.entries[index].field()
            && !field.can_upload(&target).await?
        {
            return Err(laravel::abort(403));
        }
        Ok(target)
    }

    /// Whether the value at the state path `path` for `state` is the server's, since the user
    /// can't change it: whether every field there that's shown is disabled, or, when none shows,
    /// whether every field there is disabled or hidden by a setting the browser can't follow, by
    /// itself or with a component around it. A field hidden by an [`Expression`](crate::expression::Expression) shows again
    /// in the browser as the user changes the form, so it keeps the browser's value. Fields share
    /// a state path when only one of them shows at a time.
    pub(crate) async fn path_from_server(
        &self,
        path: &str,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<bool> {
        let indexes: Vec<usize> = self.fields_at(path).map(|(index, _)| index).collect();
        let mut all = Vec::new();
        let mut shown = Vec::new();

        for index in &indexes {
            let inherited = self.inherited(*index, context, state).await?;
            let own = self.own(*index, context, state).await?;
            let held = from_server(&inherited, &own);
            all.push(held);

            // A field alone at its path holds the server's value or not, whether it shows.
            if indexes.len() > 1 && !(inherited.hidden || own.hidden) {
                shown.push(held);
            }
        }

        let considered = if shown.is_empty() { all } else { shown };

        Ok(!considered.is_empty() && considered.iter().all(|held| *held))
    }

    /// Whether the browser gets no value at the state path `path` for `state`: whether every
    /// field there is hidden by a setting the browser can't follow, by itself or with a
    /// component around it, such as a repeater, whose items' paths it hides too. The server
    /// holds their values, so the browser never needs them, and they may be secret.
    pub(crate) async fn path_withheld(
        &self,
        path: &str,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<bool> {
        let indexes: Vec<usize> = self.fields_at(path).map(|(index, _)| index).collect();

        for index in &indexes {
            let inherited = self.inherited(*index, context, state).await?;
            let own = self.own(*index, context, state).await?;

            if !(inherited.renders_hidden || own.hidden && own.hidden_when.is_none()) {
                return Ok(false);
            }
        }

        Ok(!indexes.is_empty())
    }

    /// The settings of the field at `index` for `state`, hidden or disabled with any component
    /// around it, and how those components and its own settings hide and disable it.
    pub(crate) async fn resolve_field(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Resolution> {
        let entry = &self.entries[index];
        let field = entry.field().expect("the entry is a field");
        let path = entry.path.as_deref().unwrap_or_default();
        let inherited = self.inherited(index, context, state).await?;
        let own = self.own(index, context, state).await?;
        let resolved = field
            .resolve(&self.at(context, index), state, path, &inherited, &own)
            .await?;

        Ok(Resolution {
            field: resolved,
            inherited,
            own,
        })
    }

    /// The entry `index` and the components around it, innermost first.
    pub(crate) fn with_ancestors(&self, index: usize) -> Vec<usize> {
        let mut indexes = vec![index];
        indexes.extend(self.ancestors(index));
        indexes
    }

    /// Whether a change to the entry `index` runs a hook: its own, or one of the components
    /// around it, to which hooks bubble.
    pub(crate) fn has_hooks(&self, index: usize) -> bool {
        self.with_ancestors(index)
            .into_iter()
            .any(|index| self.entries[index].hook().is_some())
    }

    pub(crate) fn has_collections(&self) -> bool {
        !self.items.is_empty()
    }

    pub(crate) fn has_display_items(&self) -> bool {
        // A subject-backed item can contain a preview that only resolves at render time.
        self.entries.iter().any(|entry| {
            matches!(entry.component.as_ref().map(|component| &*component.0),
                Some(Inner::Node(node)) if node.display_items.is_some())
        })
    }

    /// The absolute keys that more than one component has, once each, without those inside a
    /// component that is already reported, whose keys repeat with it.
    pub(crate) fn duplicate_keys(&self) -> Vec<&str> {
        let mut seen = BTreeSet::new();
        let mut repeated: Vec<&str> = Vec::new();

        for key in self.entries.iter().filter_map(|entry| entry.key.as_deref()) {
            let inside_repeated = repeated.iter().any(|parent| {
                key.strip_prefix(parent)
                    .is_some_and(|rest| rest.is_empty() || rest.starts_with('.'))
            });

            if !seen.insert(key) && !inside_repeated {
                repeated.push(key);
            }
        }

        repeated
    }

    /// The entries `indexes`, such as [`Tree::roots`] or an entry's children, as the frontend
    /// receives them, with the values `state`.
    pub(crate) async fn render_all(
        &self,
        indexes: &[usize],
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Vec<Node>> {
        let mut nodes = Vec::with_capacity(indexes.len());

        for index in indexes {
            nodes.push(self.render(*index, context, state).await?);
        }

        Ok(nodes)
    }

    pub(crate) async fn render_method_schema(
        &self,
        index: Option<usize>,
        method: &str,
        result: &mut Value,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<()> {
        if let Some(entry) = index.map(|index| &self.entries[index])
            && let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            && let Some(schema) = node.method_schema
        {
            let mut slots = std::collections::BTreeMap::new();
            for &child in &entry.children {
                if let Some(Inner::Node(slot)) = self.entries[child]
                    .component
                    .as_ref()
                    .map(|component| &*component.0)
                    && let Some(name) = slot.key.as_deref()
                    && let Some(key) = schema(method, result, name)
                {
                    slots.entry(key).or_insert_with(Vec::new).push(child);
                }
            }
            for (key, children) in slots {
                result[key] =
                    serde_json::to_value(self.render_all(&children, context, state).await?)?;
            }
        }
        Ok(())
    }

    /// Returns `None` if a target disappeared or its owner cannot be patched by key.
    pub(crate) async fn render_keys(
        &self,
        keys: &[String],
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let mut targets = Vec::with_capacity(keys.len());
        for key in keys {
            let Some(mut index) = self.index_of(key) else {
                return Ok(None);
            };
            let entry = &self.entries[index];
            // A schema callback may have replaced the field and removed settings the
            // browser still has. Refresh the owner even if the new field doesn't opt in.
            if entry.item.is_some()
                && let Some(parent) = entry.parent
                && let Some(field) = self.entries[parent].field()
                && (field.should_render_with_item() || self.entries[parent].from_dynamic_schema)
            {
                index = parent;
            }
            let Some(target) = &self.entries[index].key else {
                return Ok(None);
            };
            targets.push((index, target));
        }

        let mut nodes = Map::new();
        for (index, key) in targets {
            if nodes.contains_key(key) {
                continue;
            }
            let node = self.render(index, context, state).await?;
            nodes.insert(
                key.clone(),
                serde_json::to_value(node).map_err(|error| {
                    laravel::Error::msg(format!("a component doesn't serialize to JSON: {error}"))
                })?,
            );
        }

        Ok(Some(nodes))
    }

    /// A collection item, which has no component of its own, as the frontend receives it.
    async fn render_item(
        &self,
        index: usize,
        context: &Context,
        state: &FormState,
        loaded: bool,
    ) -> laravel::Result<Node> {
        let entry = &self.entries[index];
        let at = self.at(context, index);
        let item = entry.item.clone().unwrap_or_default();
        let field = entry
            .parent
            .and_then(|parent| self.entries[parent].field())
            .ok_or_else(|| {
                laravel::Error::msg("a collection item isn't inside a field with items")
            })?;
        let inside = at
            .at(&[entry.container.as_slice(), std::slice::from_ref(&item)].concat())
            .with_item(&item, entry.item_scope.as_ref().expect("item scope").1)
            .with_state(state.snapshot());
        let props = field.item_props(&inside).await?.insert("item", item);
        let data = if field.item_data_path().is_empty() {
            inside
        } else {
            self.schema_context(index, &at)
        };
        let mut children = entry.children.as_slice();
        let mut lazy_loaded = None;
        if !loaded && entry.lazy_schema.is_some() && entry.schema_deferred(&data, state).await? {
            lazy_loaded = Some(
                self.loading_placeholder(LazyTarget::Schema, None, index, &data, context, state)
                    .await?,
            );
            children = &children[..children.len() - entry.item_component_count];
        }

        Ok(Node {
            kind: field.item_kind().to_owned(),
            key: entry.key.clone(),
            expressions: props.expressions,
            props: props.values,
            lazy_loaded,
            schema: self.render_all(children, context, state).await?,
            schema_layout: entry
                .schema_layout
                .with_overrides(&field.base().item_layout, &data, state)
                .await?,
            ..Node::default()
        })
    }

    fn schema_context(&self, index: usize, at: &Context) -> Context {
        let entry = &self.entries[index];
        let Some((key, position)) = entry
            .item
            .as_ref()
            .zip(entry.item_scope.as_ref().map(|scope| scope.1))
        else {
            return at.clone();
        };
        let mut levels = with(&entry.container, key);
        if let Some(field) = entry.parent.and_then(|parent| self.entries[parent].field())
            && !field.item_data_path().is_empty()
        {
            levels.push(field.item_data_path().to_owned());
        }
        at.at(&levels).with_item(key, position)
    }

    fn read_only(&self, index: usize) -> bool {
        let entry = &self.entries[index];
        let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
        else {
            return false;
        };
        node.action.is_none()
            && !node.is_action
            && node.surfaces.is_empty()
            && node
                .methods
                .values()
                .all(|method| method.mode == MethodMode::Read)
            && entry.upload_policy().is_none()
    }

    pub(crate) fn realtime_target(&self, index: usize) -> bool {
        let entry = &self.entries[index];
        self.root_keys.is_empty()
            && entry.key.as_ref().is_some_and(|key| !key.trim().is_empty())
            && !entry.defaults.display_only
            && self
                .ancestors(index)
                .iter()
                .all(|&parent| self.read_only(parent))
            && self.read_only_subtree(index)
    }

    pub(crate) fn read_only_subtree(&self, index: usize) -> bool {
        self.read_only(index)
            && self.entries[index]
                .children
                .iter()
                .all(|&child| self.read_only_subtree(child))
    }

    pub(crate) fn polling_target(&self, index: usize) -> bool {
        let entry = &self.entries[index];
        let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
        else {
            return false;
        };
        node.key.as_ref().is_some_and(|key| !key.trim().is_empty())
            && !entry.defaults.display_only
            && self.ancestors(index).iter().all(|&parent| {
                self.entries[parent]
                    .form()
                    .is_none_or(|form| !form.submits_directly)
            })
            && self.read_only_subtree(index)
    }

    async fn polling_interval(&self, index: usize, at: &Context) -> laravel::Result<Option<u32>> {
        let entry = &self.entries[index];
        let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
        else {
            return Ok(None);
        };
        let Some(interval) = &node.polling_interval else {
            return Ok(None);
        };
        if !self.polling_target(index) {
            return Err(laravel::Error::msg(
                "polling requires a keyed, read-only component in an ordinary page or form",
            ));
        }
        interval
            .resolve(at)
            .await?
            .map(|interval| polling_milliseconds(interval).map_err(laravel::Error::msg))
            .transpose()
    }

    /// Boxed like [`Tree::render`], so form and page method handlers stay small enough for
    /// nested surface requests in debug builds.
    pub(crate) fn poll<'f>(
        &'f self,
        key: &'f str,
        context: &'f Context,
        state: &'f FormState,
        arguments: &'f Map<String, Value>,
    ) -> PollFuture<'f> {
        Box::pin(async move {
            let Some(components) = arguments.get("components") else {
                return Ok(json!(self.refresh_node(key, context, state).await?));
            };
            let components = components
                .as_array()
                .filter(|components| (1..=50).contains(&components.len()))
                .ok_or_else(|| laravel::abort(422))?;
            let mut distinct = BTreeSet::new();
            let mut keys = Vec::with_capacity(components.len());
            for component in components {
                let component = component
                    .as_str()
                    .filter(|component| !component.trim().is_empty() && component.len() <= 1024)
                    .ok_or_else(|| laravel::abort(422))?;
                if !distinct.insert(component) {
                    return Err(laravel::abort(422));
                }
                keys.push(component);
            }
            if keys.first().copied() != Some(key) {
                return Err(laravel::abort(422));
            }

            let request = LaravelContext::current().ok_or_else(|| {
                laravel::Error::msg("automatic refreshes require a request context")
            })?;
            let handler = request.part::<ErrorHandler>();
            let mut results = Vec::with_capacity(keys.len());
            for component in keys {
                let (status, result) =
                    match panic::catch(self.refresh_node(component, context, state)).await {
                        Ok(node) => (200, json!(node)),
                        Err(error) => {
                            // Laravel exposes status mappings, but not its configured response renderer.
                            let status = handler.reporter().status_of(&error).0;
                            laravel::report(error);
                            (status.as_u16(), Value::Null)
                        }
                    };
                results.push(json!({ "component": component, "status": status, "result": result }));
            }
            Ok(Value::Array(results))
        })
    }

    async fn refresh_node(
        &self,
        key: &str,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Node> {
        let index = self.index_of(key).ok_or_else(|| laravel::abort(404))?;
        let read_only = self.read_only_subtree(index);
        // Checking usability must not claim ancestors' reads for the refreshed component.
        let reads = context.memo().page_state.enter();
        let usable = self.usable(index, context, state, false).await;
        reads.leave();
        let mut visibility_reads = Vec::new();
        // Visibility resolved earlier in the request, such as while the tree was resolved,
        // isn't resolved again, but its reads are kept on the entries.
        for ancestor in self.with_ancestors(index) {
            for path in lock(&self.entries[ancestor].visibility_reads).iter() {
                if !visibility_reads.contains(path) {
                    visibility_reads.push(path.clone());
                }
            }
        }
        if !usable? {
            // A component the page state hides keeps following it, so it can show again.
            let entry = &self.entries[index];
            if visibility_reads.is_empty() || entry.key.is_none() || !read_only {
                return Err(laravel::abort(404));
            }
            return Ok(Node {
                page_state: visibility_reads,
                ..entry.hidden_node()
            });
        }
        if !(self.entries[index].has_polling_configuration() || read_only) {
            return Err(laravel::abort(404));
        }
        let node = self
            .render_node(index, context, state, None, true, None)
            .await?;
        // A component that follows page state refreshes when it changes, even without polling.
        if !self.entries[index].has_polling_configuration() && node.page_state.is_empty() {
            return Err(laravel::abort(404));
        }
        Ok(node)
    }

    /// Finds the tables in the page's own schema, outside forms and other tables. Forms and
    /// modals resolve their own trees, whose tables aren't the page's.
    #[cfg(feature = "database")]
    async fn with_page_tables(mut self, mode: Mode<'_>) -> laravel::Result<Self> {
        let Mode::Live { context, state, .. } = mode else {
            return Ok(self);
        };
        if context.form_key.is_some() || context.is_mounted() {
            return Ok(self);
        }
        let is_table = |index: usize| {
            matches!(self.entries[index].component.as_ref().map(|component| &*component.0),
                Some(Inner::Node(node)) if node.table.is_some())
        };
        let mut tables = Vec::new();
        for (index, entry) in self.entries.iter().enumerate() {
            let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            else {
                continue;
            };
            let (Some(key), Some(owner)) = (&entry.key, &node.table) else {
                continue;
            };
            let mut containers = self.ancestors(index);
            if containers
                .iter()
                .any(|&ancestor| is_table(ancestor) || self.entries[ancestor].form().is_some())
            {
                continue;
            }
            containers.push(index);
            tables.push(PageTable {
                key: key.clone(),
                table: Arc::clone(owner),
                context: self.at(context, index),
                hidden: self.hidden_disabled(index, context, state).await?.0,
                containers,
            });
        }
        self.page_tables = (!tables.is_empty()).then(|| Arc::new(PageTables(tables)));
        Ok(self)
    }

    /// Renders a deferred component, or with `components` and `group` arguments, the members
    /// of a lazy-loaded state group, which return in the order of their keys.
    pub(crate) fn load<'f>(
        &'f self,
        key: &'f str,
        context: &'f Context,
        state: &'f FormState,
        arguments: &'f Map<String, Value>,
    ) -> PollFuture<'f> {
        Box::pin(async move {
            let group = if arguments.contains_key("components") || arguments.contains_key("group") {
                Some(
                    arguments
                        .get("group")
                        .and_then(Value::as_str)
                        .ok_or_else(|| laravel::abort(422))?,
                )
            } else {
                None
            };
            let mut keys = vec![key];
            if group.is_some() {
                let components = arguments
                    .get("components")
                    .and_then(Value::as_array)
                    .filter(|components| (1..=500).contains(&components.len()))
                    .ok_or_else(|| laravel::abort(422))?;
                let mut distinct = HashSet::with_capacity(components.len());
                keys.clear();
                for component in components {
                    let component = component
                        .as_str()
                        .filter(|component| !component.trim().is_empty() && component.len() <= 1024)
                        .ok_or_else(|| laravel::abort(422))?;
                    if !distinct.insert(component) {
                        return Err(laravel::abort(422));
                    }
                    keys.push(component);
                }
                if keys[0] != key {
                    return Err(laravel::abort(422));
                }
            }
            let requested: Vec<_> = keys
                .into_iter()
                .map(|key| {
                    key.rsplit_once(RESULT)
                        .filter(|(_, digest)| {
                            digest.len() == 64
                                && digest
                                    .bytes()
                                    .all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f'))
                        })
                        .map_or((key, key, None), |(base, digest)| (key, base, Some(digest)))
                })
                .collect();
            let bases: Vec<&str> = requested.iter().map(|(_, base, _)| *base).collect();
            let targets = self.load_targets(&bases, context, state).await?;

            let Some(group) = group else {
                let (_, base, digest) = requested[0];
                let target = targets
                    .get(base)
                    .filter(|_| digest.is_none())
                    .ok_or_else(|| laravel::abort(404))?;
                let (tree, context, state) = target.parts(self, context, state);
                let entry = &tree.entries[target.index];
                let deferred = if tree.usable(target.index, context, state, false).await? {
                    entry
                        .lazy_target(
                            &tree.schema_context(target.index, &tree.at(context, target.index)),
                            state,
                            None,
                        )
                        .await?
                } else {
                    None
                };
                // A grouped entry's state only loads with its group.
                match deferred {
                    None => return Err(laravel::abort(404)),
                    Some(LazyTarget::State)
                        if entry
                            .lazy_loaded_state()
                            .is_some_and(|lazy| lazy.group().is_some()) =>
                    {
                        return Err(laravel::abort(404));
                    }
                    Some(_) => {}
                }
                return Ok(json!(
                    tree.render_node(target.index, context, state, None, true, None)
                        .await?
                ));
            };

            self.load_group(group, &requested, &targets, context, state)
                .await
        })
    }

    async fn load_group(
        &self,
        group: &str,
        requested: &[(&str, &str, Option<&str>)],
        targets: &HashMap<String, LoadTarget>,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Value> {
        let mut members = Vec::with_capacity(requested.len());
        let mut result_keys = HashSet::with_capacity(requested.len());
        let mut loader: Option<LazyLoadedStateGroup> = None;
        for (key, base, digest) in requested {
            let target = targets.get(*base).ok_or_else(|| laravel::abort(404))?;
            let (tree, context, state) = target.parts(self, context, state);
            let entry = &tree.entries[target.index];
            if !tree.usable(target.index, context, state, false).await? {
                return Err(laravel::abort(404));
            }
            let at = tree.at(context, target.index);
            let Some(lazy) = entry.lazy_loaded_state().cloned() else {
                return Err(laravel::abort(404));
            };
            let here = at.with_state(state.snapshot());
            let metadata = lazy.metadata(&here).await?;
            if !matches!(
                entry.lazy_target(&at, state, Some(&metadata)).await?,
                Some(LazyTarget::State)
            ) {
                return Err(laravel::abort(404));
            }
            let Some(member) = lazy.group() else {
                return Err(laravel::abort(404));
            };
            if member.identifier(&metadata).await? != group {
                return Err(laravel::abort(404));
            }
            loader.get_or_insert_with(|| member.clone());
            let result_key = lazy.result_key(&metadata).await?;
            // A grouped entry in a display row only loads for the record it was rendered for.
            let bound = entry.defaults.display_only.then(|| sha256_hex(&result_key));
            if bound.as_deref() != *digest {
                return Err(laravel::abort(404));
            }
            if !result_keys.insert(result_key.clone()) {
                return Err(laravel::Error::msg(format!(
                    "more than one lazy-loaded state group member has the result key `{result_key}`"
                )));
            }
            members.push((*key, target, result_key, here, metadata, lazy));
        }

        // Records are read only after every member has passed its checks.
        let mut records = BTreeMap::new();
        let mut subjects = Vec::with_capacity(members.len());
        for (_, _, result_key, here, metadata, lazy) in &members {
            let record = lazy.record(here, metadata).await?;
            subjects.push(record.subject.clone());
            records.insert(result_key.clone(), record);
        }
        let first = records[&members[0].2].clone();
        let mut values = loader
            .expect("a grouped request has members")
            .load(first, records)
            .await?;

        let mut nodes = Vec::with_capacity(members.len());
        for ((key, target, result_key, ..), subject) in members.iter().zip(subjects) {
            let (tree, context, state) = target.parts(self, context, state);
            let value = values.remove(result_key).unwrap_or_default();
            let entry_state = Some(Arc::new((value, subject)));
            let mut node = tree
                .render_node(target.index, context, state, None, true, entry_state)
                .await?;
            node.key = Some((*key).to_owned());
            nodes.push(node);
        }
        Ok(json!(nodes))
    }

    /// The components with `keys` that a load request can reach in this tree, including
    /// those in the rows of display items, resolving only the rows they name.
    fn load_targets<'f>(
        &'f self,
        keys: &'f [&'f str],
        context: &'f Context,
        state: &'f FormState,
    ) -> TargetsFuture<'f> {
        Box::pin(async move {
            let mut targets = HashMap::new();
            for &key in keys {
                if let Some(index) = self.index_of(key) {
                    targets.insert(key.to_owned(), LoadTarget { index, row: None });
                }
            }

            for (index, entry) in self.entries.iter().enumerate() {
                let Some(Inner::Node(node)) =
                    entry.component.as_ref().map(|component| &*component.0)
                else {
                    continue;
                };
                let Some(items) = &node.display_items else {
                    continue;
                };
                let (levels, prefix) = display_items::row_keys(node, entry);
                let mut start = levels.join(".");
                if !start.is_empty() {
                    start.push('.');
                }
                start.push_str(&prefix);
                let mut rows: HashMap<&str, Vec<&str>> = HashMap::new();
                for &key in keys {
                    if let Some(rest) = key.strip_prefix(start.as_str())
                        && let Some((row, inside)) = rest.split_at_checked(48)
                        && inside.starts_with('.')
                    {
                        rows.entry(row).or_default().push(key);
                    }
                }
                if rows.is_empty() || !self.usable(index, context, state, false).await? {
                    continue;
                }

                let at = self.display_items_context(index, context, state);
                let wanted: HashSet<&str> = rows.keys().copied().collect();
                for (row, inside, tree) in items.rows(node, entry, &at, &wanted).await? {
                    let found = tree
                        .load_targets(&rows[row.as_str()], &inside, inside.state())
                        .await?;
                    let shared = Arc::new((tree, inside));
                    for (key, target) in found {
                        let row = target.row.unwrap_or_else(|| Arc::clone(&shared));
                        targets.insert(
                            key,
                            LoadTarget {
                                index: target.index,
                                row: Some(row),
                            },
                        );
                    }
                }
            }

            Ok(targets)
        })
    }

    /// The context the rows of the display items at `index` resolve in.
    fn display_items_context(&self, index: usize, context: &Context, state: &FormState) -> Context {
        let mut at = self.at(context, index).with_state(state.snapshot());
        at.requires_read_only |= self.with_ancestors(index).iter().any(|&index| {
            matches!(
                self.entries[index].component.as_ref().map(|component| &*component.0),
                Some(Inner::Node(node)) if node.polling_interval.is_some() || node.has_realtime_configuration() || node.lazy_loaded.is_some()
            )
        });
        at
    }

    /// The state that its group works out for a grouped entry alone, for a refresh that renders
    /// it directly.
    async fn group_state(
        lazy: &LazyLoadedState,
        group: &LazyLoadedStateGroup,
        at: &Context,
        state: &FormState,
    ) -> laravel::Result<Option<Arc<LoadedState>>> {
        let here = at.with_state(state.snapshot());
        let metadata = lazy.metadata(&here).await?;
        if !lazy.condition.resolve_in(&metadata, state).await? {
            return Ok(None);
        }
        let key = lazy.result_key(&metadata).await?;
        let record = lazy.record(&here, &metadata).await?;
        let subject = record.subject.clone();
        let mut values = group
            .load(record.clone(), BTreeMap::from([(key.clone(), record)]))
            .await?;
        Ok(Some(Arc::new((
            values.remove(&key).unwrap_or_default(),
            subject,
        ))))
    }

    /// Whether the placeholder replaces the node itself. A deferred child schema still
    /// needs its parent to render around it.
    async fn render_placeholder(
        &self,
        node: &CustomComponent,
        index: usize,
        at: &Context,
        context: &Context,
        state: &FormState,
        result: &mut Node,
    ) -> laravel::Result<bool> {
        let entry = &self.entries[index];
        let lazy = node.lazy_loaded_state.as_ref();
        let metadata = match lazy {
            Some(lazy) => Some(lazy.metadata(&at.with_state(state.snapshot())).await?),
            None => None,
        };
        let Some(target) = entry.lazy_target(at, state, metadata.as_ref()).await? else {
            return Ok(false);
        };
        let mut loading = self
            .loading_placeholder(target, Some(node), index, at, context, state)
            .await?;
        if let (LazyTarget::State, Some(lazy), Some(metadata)) = (target, lazy, &metadata) {
            // Dynamic schemas and display rows escape the startup check.
            if context.submits_directly {
                return Err(laravel::Error::msg(
                    "lazy-loaded entry state requires an ordinary page or form",
                ));
            }
            loading["entry"] = lazy.label(metadata).await?;
            result.schema_layout = entry
                .schema_layout
                .with_overrides(&node.layout, at, state)
                .await?;
            if let Some(group) = lazy.group() {
                loading["group"] = json!(group.identifier(metadata).await?);
                // A grouped entry in a display row only loads for this record.
                if entry.defaults.display_only {
                    let digest = sha256_hex(lazy.result_key(metadata).await?);
                    result.key = result
                        .key
                        .take()
                        .map(|key| format!("{key}{RESULT}{digest}"));
                }
            }
            // Slots and the schema can hold fields, which stay part of the form unless
            // the schema is deferred too.
            let children = if entry.schema_deferred(at, state).await? {
                self.deferred_fields(&mut loading, node.slots.len(), index, context, state)
                    .await?;
                &entry.children[..node.slots.len()]
            } else {
                &entry.children
            };
            result.schema = self.render_all(children, context, state).await?;
        }
        result.lazy_loaded = Some(loading);
        Ok(!matches!(target, LazyTarget::Schema))
    }

    async fn loading_placeholder(
        &self,
        target: LazyTarget,
        node: Option<&CustomComponent>,
        index: usize,
        at: &Context,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Value> {
        let (name, placeholder) = match target {
            LazyTarget::Component | LazyTarget::State => (
                "component",
                node.and_then(|node| node.lazy_loading_placeholder.as_ref()),
            ),
            LazyTarget::Schema => (
                "schema",
                self.entries[index]
                    .lazy_schema
                    .as_ref()
                    .and_then(|schema| schema.loading_placeholder.as_ref()),
            ),
        };
        let mut loading = json!({"target": name});
        if matches!(target, LazyTarget::Component)
            && let Some(key) = node
                .and_then(CustomComponent::get_key)
                .filter(|key| key.contains('.'))
        {
            loading["relativeKey"] = json!(key);
        }
        if let Some(placeholder) = placeholder
            && let Some(html) = placeholder.resolve_in(at, state).await?
        {
            loading["placeholder"] = json!(html.as_str());
        }
        if !matches!(target, LazyTarget::Schema) {
            return Ok(loading);
        }
        let entry = &self.entries[index];
        let slots = node.map_or_else(
            || entry.children.len() - entry.item_component_count,
            |node| node.slots.len(),
        );
        self.deferred_fields(&mut loading, slots, index, context, state)
            .await?;
        Ok(loading)
    }

    /// The paths of the fields in a deferred child schema that the browser gets, which it
    /// reveals for validation.
    async fn deferred_fields(
        &self,
        loading: &mut Value,
        slots: usize,
        index: usize,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<()> {
        let mut fields = Vec::new();
        let mut typed = Vec::new();
        let body = &self.entries[index].children[slots..];
        let mut pending: Vec<_> = body.iter().rev().collect();
        while let Some(&field) = pending.pop() {
            let entry = &self.entries[field];
            pending.extend(entry.children.iter().rev());
            let (Some(component), Some(path)) = (entry.field(), &entry.path) else {
                continue;
            };
            if !self.server_hidden(field, context, state).await? {
                fields.push(path);
                if component.item_identity() == Some("type") {
                    typed.push(path);
                }
            }
        }
        if !fields.is_empty() {
            loading["fields"] = json!(fields);
        }
        if !typed.is_empty() {
            loading["typedCollections"] = json!(typed);
        }
        Ok(())
    }

    pub(crate) async fn subscription(
        &self,
        index: usize,
        at: &Context,
    ) -> laravel::Result<Option<Subscription>> {
        let entry = &self.entries[index];
        let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
        else {
            return Ok(None);
        };
        if !node.has_realtime_configuration() {
            return Ok(None);
        }
        if at.is_mounted() || !self.realtime_target(index) {
            return Err(laravel::Error::msg(
                "real-time updates require a keyed, read-only page component",
            ));
        }
        #[cfg(feature = "database")]
        let list = node.realtime_list.as_deref();
        #[cfg(not(feature = "database"))]
        let list: Option<&str> = None;
        if list.is_none()
            && let Some(condition) = &node.realtime
            && !condition.resolve(at).await?
        {
            return Ok(None);
        }
        #[cfg(feature = "database")]
        let list_channel = if let Some(slug) = list {
            let list_channel = at
                .panel
                .resources
                .iter()
                .find(|resource| resource.slug == slug)
                .and_then(|resource| resource.list_channel)
                .ok_or_else(|| {
                    laravel::Error::msg(format!(
                        "realtime_list() requires a registered model-backed resource with a table, not [{slug}]"
                    ))
                })?;
            // A list signal reveals when its model changes, so only viewers of the list may join.
            match list_channel(at, slug).await {
                Ok(Some(channel)) => Some(channel),
                Ok(None) => return Ok(None),
                Err(error) if matches!(error.status().as_u16(), 401 | 403) => return Ok(None),
                Err(error) => return Err(error),
            }
        } else if let Some(list) = &node.list_subscription {
            list.authorize.resolve(at).await?;
            if node.subject_key.is_none() {
                Some(list.channel.resolve(at).await?)
            } else {
                None
            }
        } else {
            None
        };
        #[cfg(not(feature = "database"))]
        let list_channel = None;
        Realtime::subscription(
            at,
            entry.key.as_deref().expect("real-time target"),
            entry.kind(),
            node.subject_key.as_deref(),
            list_channel,
        )
        .await
        .map(Some)
    }

    /// The entry `index` as the frontend receives it, with the values `state`.
    pub(crate) fn render<'f>(
        &'f self,
        index: usize,
        context: &'f Context,
        state: &'f FormState,
    ) -> RenderFuture<'f> {
        self.render_node(index, context, state, None, false, None)
    }

    pub(crate) fn render_node<'f>(
        &'f self,
        index: usize,
        context: &'f Context,
        state: &'f FormState,
        updates: Option<Subscription>,
        loaded: bool,
        loaded_state: Option<Arc<LoadedState>>,
    ) -> RenderFuture<'f> {
        Box::pin(async move {
            let reads = &context.memo().page_state;
            let frame = reads.enter();
            let node = self
                .render_node_content(index, context, state, updates, loaded, loaded_state)
                .await;
            let mut paths = lock(&self.entries[index].page_state_reads).clone();
            for path in lock(&self.entries[index].visibility_reads).iter() {
                if !paths.contains(path) {
                    paths.push(path.clone());
                }
            }
            for path in frame.leave() {
                if !paths.contains(&path) {
                    paths.push(path);
                }
            }
            let mut node = node?;
            if paths.is_empty() {
                return Ok(node);
            }

            // The nearest component the browser can refresh on its own follows the page state
            // it and its descendants read, even while hidden, so it can reappear.
            if node.key.is_some() && self.read_only_subtree(index) {
                node.page_state = paths;
            } else {
                reads.propagate(paths);
            }
            Ok(node)
        })
    }

    #[expect(
        clippy::too_many_lines,
        reason = "a node resolves its flags, placeholder, content and subscriptions in order"
    )]
    fn render_node_content<'f>(
        &'f self,
        index: usize,
        context: &'f Context,
        state: &'f FormState,
        updates: Option<Subscription>,
        loaded: bool,
        loaded_state: Option<Arc<LoadedState>>,
    ) -> RenderFuture<'f> {
        // Keep the form renderer's stack frame out of every enclosing layout and repeater item.
        let entry = &self.entries[index];
        let Some(component) = &entry.component else {
            return Box::pin(async move { self.render_item(index, context, state, loaded).await });
        };

        match &*component.0 {
            Inner::Node(node) => Box::pin(async move {
                let mut at = self.at(context, index);
                at.rendered_key = entry.key.as_deref().map(Arc::from);
                let mut own = self.own(index, context, state).await?;

                // The browser hides and shows a component an `Expression` hides, so it needs its
                // props and those of the components inside it.
                let inherited = self.inherited(index, context, state).await?;
                if inherited.renders_hidden || own.hidden && own.hidden_when.is_none() {
                    return Ok(entry.hidden_node());
                }
                if node.kind == "table" {
                    let mut parent = inherited.clone();
                    parent.include(own.clone());
                    at.record_action_parent = Some(Arc::new(parent));
                }

                let mut result = Node {
                    kind: node.kind.clone(),
                    key: entry.key.clone(),
                    hidden_when: own.hidden_when.take(),
                    // Actions keep their natural width in a flex layout unless they opt in to growth.
                    grow: node.is_action.then_some(false),
                    ..Node::default()
                }
                .with_growth(node.grow.as_ref(), &at, state)
                .await?;

                let mut loaded_state = loaded_state;
                if !loaded {
                    if boxed(|| {
                        self.render_placeholder(node, index, &at, context, state, &mut result)
                    })
                    .await?
                    {
                        result.grid = node.placement.resolve(&at, state).await?;
                        return Ok(result);
                    }
                } else if loaded_state.is_none()
                    && let Some(lazy) = &node.lazy_loaded_state
                    && let Some(group) = lazy.group()
                {
                    loaded_state = Self::group_state(lazy, group, &at, state).await?;
                }

                if result.lazy_loaded.is_none() {
                    result.realtime = match updates {
                        None if node.has_realtime_configuration()
                            && !own.hidden
                            && !inherited.hidden =>
                        {
                            self.subscription(index, &at).await?
                        }
                        updates => updates,
                    };
                    result.polling_interval = self
                        .polling_interval(index, &at.with_state(state.snapshot()))
                        .await?;
                }
                at.lazy_loaded_state = loaded_state;
                let entry_state = at.entry_state.clone();
                let lazy_loaded = result.lazy_loaded.is_some();
                let (mut props, schema, schema_layout, items_from) = boxed(|| {
                    self.render_content(node, index, &mut at, context, state, lazy_loaded)
                })
                .await?;
                result.grid = node.placement.resolve(&at, state).await?;
                at.entry_state = entry_state;
                let attributes =
                    attributes(&node.extra_attributes, node.id.as_deref(), &at, state).await?;
                if !attributes.is_empty() {
                    props = props.insert("extraAttributes", attributes);
                }

                #[cfg(feature = "database")]
                if let Some(presence) = &node.presence
                    && !own.hidden
                    && !inherited.hidden
                    && let Some(key) = self.definition_key(index)
                    && let Some(subscription) =
                        presence.subscription(&at.sharing(state), &key).await?
                {
                    props = props.insert("subscription", subscription);
                }

                if node.renders_disabled_state {
                    props = props.insert("disabled", own.disabled || inherited.disabled);
                    if let Some(expression) = inherited.disabled_expression(&own) {
                        props.expressions.insert("disabled".to_owned(), expression);
                    }
                }

                let shared = at.sharing(state);
                Ok(Node {
                    surfaces: boxed(|| node.surfaces.render(&shared)).await?,
                    items_from,
                    props: props.values,
                    expressions: props.expressions,
                    schema,
                    schema_layout,
                    ..result
                })
            }),
            Inner::Form(form) => Box::pin(self.render_form(index, form, context, state)),
            Inner::Field(field) => Box::pin(self.render_field(index, &**field, context, state)),
        }
    }

    async fn render_form(
        &self,
        index: usize,
        form: &Form,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Node> {
        let entry = &self.entries[index];
        let own = self.own(index, context, state).await?;
        let inherited = self.inherited(index, context, state).await?;
        if inherited.renders_hidden || own.hidden && own.hidden_when.is_none() {
            return Ok(entry.hidden_node());
        }
        let around = context.disabled_around(inherited.disabled || own.disabled);
        let mut node =
            boxed(|| form.render(&around, entry.key.as_deref().unwrap_or_default())).await?;
        node.hidden_when = own.hidden_when;
        node.with_growth(form.grow.as_ref(), &self.at(context, index), state)
            .await
    }

    async fn render_field(
        &self,
        index: usize,
        field: &dyn Field,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Node> {
        let entry = &self.entries[index];
        let at = self.at(context, index);
        let resolution = self.resolve_field(index, context, state).await?;
        let mut node = field
            .render(&at, state, entry.key.clone(), resolution)
            .await?;

        if !node.hidden {
            if let Some(schema) = field.item_schema().and_then(Prop::value) {
                field.validate_item_schema(schema.components.len(), Some(&node.props))?;
            } else if entry.dynamic {
                for &index in &entry.children {
                    let item = &self.entries[index];
                    if item.item.is_some() {
                        field.validate_item_schema(item.item_component_count, Some(&node.props))?;
                    }
                }
            }
            let shared = at.sharing(state);
            node.surfaces = boxed(|| field.base().surfaces.render(&shared)).await?;
            node.schema = boxed(|| self.render_all(&entry.children, context, state)).await?;
        }

        Ok(node)
    }

    async fn render_content(
        &self,
        node: &CustomComponent,
        index: usize,
        at: &mut Context,
        context: &Context,
        state: &FormState,
        slots_only: bool,
    ) -> laravel::Result<(Props, Vec<Node>, SchemaLayout, Option<String>)> {
        if let NodeProps::Invalid(error) = &node.props {
            return Err(laravel::Error::msg(*error));
        }
        #[cfg(feature = "database")]
        {
            at.can_read_page_table = true;
        }
        let entry = &self.entries[index];
        let children = if slots_only {
            &entry.children[..node.slots.len()]
        } else {
            &entry.children
        };
        let schema = boxed(|| self.render_all(children, context, state)).await?;
        if let Some(items) = &node.display_items {
            let inside = self.display_items_context(index, context, state);
            let rendered = boxed(|| items.render(node, entry, &inside, schema)).await?;
            at.entry_state.clone_from(&rendered.0.entry_state);
            return Ok(rendered);
        }
        let mut props = node.props.resolve(at.with_state(state.snapshot())).await?;
        at.entry_state.clone_from(&props.entry_state);
        if let Some(customize) = &node.filter_trigger
            && let Some((_, owner)) = Entry::action_table(&self.entries, index)
            && let Some(table) = &owner.table
        {
            let action = (customize.0)(table.filter_trigger());
            props = props.insert(
                "triggerAction",
                action.trigger_presentation(&at.sharing(state)).await?,
            );
        }
        let layout = entry
            .schema_layout
            .with_overrides(&node.layout, at, state)
            .await?;
        Ok((props, schema, layout, None))
    }
}

/// What separates a deferred grouped entry's key in a display row from its result digest.
const RESULT: &str = ".result-";

#[derive(Clone, Copy)]
enum LazyTarget {
    Component,
    Schema,
    /// An entry's state.
    State,
}

/// A component a load request reaches, in this tree or the tree of a display row with the
/// row's context.
struct LoadTarget {
    index: usize,
    row: Option<Arc<(Tree, Context)>>,
}

impl LoadTarget {
    fn parts<'a>(
        &'a self,
        tree: &'a Tree,
        context: &'a Context,
        state: &'a FormState,
    ) -> (&'a Tree, &'a Context, &'a FormState) {
        match &self.row {
            Some(row) => (&row.0, &row.1, row.1.state()),
            None => (tree, context, state),
        }
    }
}

type WalkFuture<'f> = Pin<Box<dyn Future<Output = laravel::Result<()>> + Send + 'f>>;
type RenderFuture<'f> = Pin<Box<dyn Future<Output = laravel::Result<Node>> + Send + 'f>>;
type PollFuture<'f> = Pin<Box<dyn Future<Output = laravel::Result<Value>> + Send + 'f>>;
type TargetsFuture<'f> =
    Pin<Box<dyn Future<Output = laravel::Result<HashMap<String, LoadTarget>>> + Send + 'f>>;

/// Slots and the body share one sibling order, but only the body inherits its schema's settings.
pub(crate) struct Children<'a> {
    slots: &'a [Component],
    /// Where the components start among their parent's, after slots walked separately.
    offset: usize,
    body: &'a Schema,
    inherited: EntryScope,
    defaults: EntryScope,
    may_submit_when_hidden: bool,
}

impl<'a> Children<'a> {
    pub(crate) fn new(
        slots: &'a [Component],
        schema: &'a Schema,
        inherited: &EntryScope,
        may_submit_when_hidden: bool,
    ) -> Self {
        Self {
            slots,
            offset: 0,
            body: schema,
            inherited: inherited.clone(),
            defaults: schema.entry_scope(inherited),
            may_submit_when_hidden,
        }
    }

    pub(crate) fn record_actions(schema: &'a Schema, inherited: &EntryScope) -> Self {
        let mut children = Self::new(&[], schema, inherited, false);
        children.defaults.record_actions = true;
        children
    }

    fn component_scope(component: &Component, defaults: &EntryScope) -> Option<EntryScope> {
        let mut scope = defaults.clone();
        match &*component.0 {
            // View actions can present a record using disabled form fields.
            Inner::Form(form) if scope.read_only_table && form.disabled.value() != Some(&true) => {
                return None;
            }
            Inner::Node(node) => {
                // Bulk actions target model keys, not individual links. Omit them from routing too.
                #[cfg(feature = "database")]
                if scope.table_uses_link_keys && node.is_bulk_action() {
                    return None;
                }
                if scope.read_only_table
                    && (node
                        .action
                        .as_ref()
                        .is_some_and(|action| action.writes || node.surfaces.opens_editor())
                        || node.methods.values().any(|method| method.mode.writes()))
                {
                    return None;
                }
                if let Some(table) = &node.table {
                    scope.read_only_table |= table.read_only();
                    #[cfg(feature = "database")]
                    {
                        scope.table_uses_link_keys = table.uses_link_keys();
                    }
                }
            }
            _ => {}
        }
        Some(scope)
    }

    fn location(&self, parent: Option<&Entry>, position: usize) -> String {
        match parent {
            // A collection's slot at position zero and its item keyed `0` are distinct.
            Some(parent) if parent.field().is_some() => {
                format!("{}/@{}", parent.location, position + self.offset)
            }
            Some(parent) => format!("{}/{position}", parent.location),
            None => position.to_string(),
        }
    }

    fn bind_lazy_schema(
        &self,
        entries: &mut [Entry],
        parent: Option<usize>,
    ) -> laravel::Result<()> {
        let Some(condition) = &self.body.lazy_loaded else {
            return Ok(());
        };
        if condition.is_expression() {
            return Err(laravel::Error::msg(
                "lazy_loaded() does not accept an expression",
            ));
        }
        if let Some(index) = parent
            && !self.defaults.display_only
            && (entries[index].item.is_some()
                || matches!(entries[index].component.as_ref().map(|component| &*component.0),
                Some(Inner::Node(node)) if node.display_items.is_none() && node.key.as_ref().is_some_and(|key| !key.trim().is_empty())))
        {
            entries[index].lazy_schema = Some(Box::new(self.body.clone()));
            return Ok(());
        }
        Err(laravel::Error::msg(
            "a lazy child schema requires a keyed owner in an ordinary page or form",
        ))
    }

    fn expect_collections(&self, container: &[String], mode: Mode<'_>) {
        if let Mode::Live { context, .. } = mode
            && let Some(form) = &context.converts_for
        {
            let components = &self.body.components;
            context
                .memo()
                .expect_collections(form, components, container);
        }
    }

    async fn subjects(
        &self,
        entries: &mut [Entry],
        parent: Option<usize>,
        keys: &[String],
        state: &[String],
        mode: Mode<'_>,
    ) -> laravel::Result<(Option<Arc<Scope>>, Option<Arc<Scope>>)> {
        let Mode::Live {
            context,
            state: values,
            ..
        } = mode
        else {
            return Ok((None, None));
        };
        let owner = parent.map(|parent| &entries[parent]);
        let inherited = owner
            .map_or(&context.subject, |entry| &entry.subject)
            .clone();
        let item = owner.and_then(|entry| entry.item.as_ref().zip(entry.parent));
        let body = if let Some(subject) = &self.body.subject {
            // Persistence resolves a retained item schema as the root of its own tree.
            let selector = match owner {
                None => context.item_key().zip(context.item_index()),
                Some(_) => {
                    item.map(|(key, field)| (key.as_str(), entries[field].item_scopes.len()))
                }
            };
            let mut context = context
                .at(state)
                .with_state(values.snapshot())
                .with_subject(inherited.clone())
                .with_entry_scope(&self.inherited);
            if let Some((key, index)) = selector {
                context = context.with_item(key, index);
            }
            let location = owner.map_or("", |entry| entry.location.as_str());
            subject
                .context(&context, &format!("schema/{}/{location}", keys.join(".")))
                .await?
                .subject
        } else {
            inherited.clone()
        };

        if let Some((item, field)) = item {
            let item = item.clone();
            let scope = ItemScope {
                subject: body.clone(),
                defaults: self.defaults.clone(),
            };
            Arc::make_mut(&mut entries[field].item_scopes).insert(item, scope);
        }

        Ok((inherited, body))
    }
}

impl<'a> From<&'a Schema> for Children<'a> {
    fn from(schema: &'a Schema) -> Self {
        Self::new(&[], schema, &EntryScope::default(), false)
    }
}

pub(crate) async fn root(schema: &Schema, context: &Context) -> laravel::Result<Tree> {
    resolve(
        schema,
        &[],
        &[],
        Mode::Live {
            context,
            state: context.state(),
            discover_hidden_schemas: false,
            schemas_hidden: false,
        },
    )
    .await
}

/// Resolves `children`, inside components whose absolute key has the levels `keys` and whose
/// state path has the levels `state_path`.
#[cfg_attr(
    feature = "database",
    expect(
        clippy::too_many_lines,
        reason = "a live page also finds its tables once the tree is complete"
    )
)]
pub(crate) async fn resolve<'a>(
    children: impl Into<Children<'a>>,
    keys: &[String],
    state_path: &[String],
    mode: Mode<'_>,
) -> laravel::Result<Tree> {
    let mut children = children.into();
    let mut entries = Vec::new();
    let values = match mode {
        Mode::Live { context, state, .. } => {
            // Mounted dialogs and forms start new trees, not new write permissions.
            children.inherited.read_only_table |= context.entry_scope.read_only_table;
            children.defaults.read_only_table |= context.entry_scope.read_only_table;
            settle(&mut entries, &children, keys, state_path, state, mode).await?
        }
        Mode::Static(_) => {
            walk(&mut entries, &children, keys, state_path, None, mode).await?;
            Arc::default()
        }
    };
    let roots = (0..entries.len())
        .filter(|index| entries[*index].parent.is_none())
        .collect();

    // Lookups by key and state path run once per field in a request, so they don't scan the
    // entries each time.
    let mut by_key = HashMap::new();
    let mut by_path: HashMap<String, Vec<usize>> = HashMap::new();
    let mut derived_fields = Vec::new();
    let mut items = BTreeMap::new();

    for (index, entry) in entries.iter().enumerate() {
        // Static checks collect every duplicate. A live page or form cannot route ambiguous keys.
        if let Some(key) = &entry.key
            && by_key.insert(key.clone(), index).is_some()
            && matches!(mode, Mode::Live { .. })
        {
            return Err(laravel::Error::msg(format!(
                "more than one component has the key `{key}`"
            )));
        }
        if let Some(surfaces) = entry.surfaces()
            && !surfaces.is_empty()
        {
            surfaces
                .validate(entry.key.as_deref(), &entry.methods(), mode)
                .await?;
        }

        if let Some(field) = entry.field()
            && let Some(path) = &entry.path
        {
            by_path.entry(path.clone()).or_default().push(index);
            if field.base().derive_using.is_some() {
                derived_fields.push(index);
            }

            if field.item_schema().is_some() {
                let selector = items.entry(path.clone()).or_insert(None);
                if let Some(identity) = field.item_identity() {
                    *selector = Some(identity.to_owned());
                }
            }
        }
    }

    let (paths, hidden_by_closure, reads) = match mode {
        Mode::Live { context, state, .. } => {
            for &index in &derived_fields {
                let path = entries[index].path.as_deref().expect("field path");
                if by_path[path].len() > 1 {
                    return Err(laravel::Error::msg(format!(
                        "the derived field at [{path}] needs its own state path"
                    )));
                }
            }
            if let Some(form) = &context.converts_for {
                context.memo().keep_collections(form, &entries, &by_path);
            }
            browser_paths(&entries, &by_path, &items, context, state).await?
        }
        Mode::Static(_) => Default::default(),
    };
    for (index, paths) in reads {
        entries[index].remember_visibility_reads(paths);
    }

    let tree = Tree {
        entries,
        protects_editors: mode.protects_editors(),
        persistent: matches!(mode, Mode::Live { context, .. } if context.persistence != PersistenceMode::None),
        values,
        flags: Mutex::default(),
        inherited: Mutex::default(),
        checked: Mutex::default(),
        root_keys: keys.to_vec(),
        roots,
        by_key,
        by_path,
        derived_fields,
        paths: Arc::new(paths),
        items: Arc::new(items),
        hidden_by_closure,
        #[cfg(feature = "database")]
        page_tables: None,
    };
    for (index, entry) in tree.entries.iter().enumerate() {
        if matches!(entry.component.as_ref().map(|component| &*component.0), Some(Inner::Node(node)) if node.lazy_loaded.is_some())
            && !tree.polling_target(index)
        {
            return Err(laravel::Error::msg(
                "lazy loading requires a keyed, read-only component in an ordinary page or form",
            ));
        }
    }
    #[cfg(feature = "database")]
    let tree = boxed(|| tree.with_page_tables(mode)).await?;
    Ok(tree)
}

/// The form's field paths, those withheld from the browser, the selectors of rendered items
/// and what each `hidden()` closure returned, by entry.
async fn browser_paths(
    entries: &[Entry],
    by_path: &HashMap<String, Vec<usize>>,
    items: &BTreeMap<String, Option<String>>,
    context: &Context,
    state: &FormState,
) -> laravel::Result<(BrowserPaths, HashMap<usize, bool>, PageStateReads)> {
    // A tree without fields, such as a page's, withholds nothing, so its components'
    // `hidden()` closures don't run for it.
    if by_path.is_empty() {
        return Ok(Default::default());
    }

    for (path, indexes) in by_path {
        let mut formats = indexes
            .iter()
            .map(|&index| entries[index].field().and_then(Field::browser_state_format));
        if let Some(first) = formats.next()
            && formats.any(|format| format != first)
        {
            return Err(laravel::Error::msg(format!(
                "the fields at [{path}] use different browser state formats; give them separate state paths"
            )));
        }

        let mut parent = path.as_str();
        while let Some((prefix, _)) = parent.rsplit_once('.') {
            parent = prefix;
            if by_path.contains_key(parent) && !items.contains_key(parent) {
                return Err(laravel::Error::msg(format!(
                    "the field paths [{parent}] and [{path}] overlap"
                )));
            }
        }
    }

    let items = Arc::new(items.clone());
    let mut hidden = vec![false; entries.len()];
    let mut by_closure = HashMap::new();
    let mut reads = HashMap::new();
    let mut selectors = BTreeMap::new();

    // Each entry comes after the components around it.
    for (index, entry) in entries.iter().enumerate() {
        let own = match entry.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Field(field)) => Some(&field.base().hidden),
            Some(Inner::Node(node)) => Some(&node.hidden),
            _ => None,
        };
        let own = match own {
            Some(prop) if prop.is_expression() => false,
            Some(prop) => {
                if let Some(fixed) = prop.value() {
                    *fixed
                } else {
                    let at = entry.context(context).with_paths(Arc::clone(&items), None);
                    let frame = context.memo().page_state.enter();
                    let resolved = prop.resolve_in(&at, state).await?;
                    let paths = frame.leave();
                    if !paths.is_empty() {
                        reads.insert(index, paths);
                    }
                    by_closure.insert(index, resolved);
                    resolved
                }
            }
            None => false,
        };
        // The browser gets no value for a field built from an attribute the user may not view.
        let own = own
            || match entry
                .field()
                .and_then(|field| field.base().attribute_case())
            {
                Some(attribute) if attribute.restricts_view() => !attribute
                    .view_access(&entry.context(context))
                    .await?
                    .allowed(),
                _ => false,
            };

        hidden[index] = own || entry.parent.is_some_and(|parent| hidden[parent]);

        if !hidden[index]
            && entry.item.is_some()
            && let Some(path) = &entry.path
            && let Some(identity) = entry
                .parent
                .and_then(|parent| entries[parent].field())
                .and_then(Field::item_identity)
        {
            #[cfg(feature = "database")]
            if context.view_display().is_some() {
                continue;
            }
            selectors.insert(
                format!("{path}.{identity}"),
                ItemSelector {
                    item_path: path.clone(),
                    identity: identity.to_owned(),
                },
            );
        }
    }

    let withheld = by_path
        .iter()
        .filter(|(_, indexes)| indexes.iter().all(|index| hidden[*index]))
        .map(|(path, _)| path.clone())
        .collect();

    let paths = BrowserPaths {
        fields: by_path.keys().cloned().collect(),
        withheld,
        selectors,
    };

    Ok((paths, by_closure, reads))
}

/// The page state that each entry's visibility read, by the entry's index.
type PageStateReads = HashMap<usize, Vec<String>>;

/// Walks the components into `entries` and returns the values they were walked for. A walk
/// keys items a callback set, which a `schema()` callback before them read unkeyed, so
/// the components are walked again until the values stop changing, as keyed items can show
/// components that hold more.
async fn settle(
    entries: &mut Vec<Entry>,
    children: &Children<'_>,
    keys: &[String],
    state: &[String],
    values: &FormState,
    mode: Mode<'_>,
) -> laravel::Result<Arc<Map<String, Value>>> {
    let mut before = values.snapshot();

    for _ in 0..RESOLVE_LIMIT {
        entries.clear();
        walk(entries, children, keys, state, None, mode).await?;

        if values.holds(&before) {
            return Ok(before);
        }

        before = values.snapshot();
    }

    Err(laravel::Error::msg(
        "the components kept changing as their items were keyed",
    ))
}

/// The item keys of the repeater at `path` in `values`. Items a callback set as a list or an
/// object of their values get keys first, so their fields find their values.
fn live_items(field: &dyn Field, values: &FormState, path: &str) -> laravel::Result<Vec<String>> {
    // A scalar array isn't a set of row keys. `fill_missing()` checks both budgets
    // and restores selectors before the next walk sees the keyed items.
    if values.has_provisional_array(path) {
        return Ok(Vec::new());
    }

    if let Some(items) = written_items(field, values.get(path))? {
        values.set(path, items);
    }

    Ok(item_keys(&values.get(path)).collect())
}

/// `levels` and then `level`.
fn with(levels: &[String], level: &str) -> Vec<String> {
    let mut levels = levels.to_vec();
    levels.push(level.to_owned());
    levels
}

fn push(entries: &mut Vec<Entry>, mut entry: Entry) -> usize {
    let index = entries.len();

    if let Some(parent) = entry.parent {
        // Actions in a field's slots can address the surrounding row. A nested
        // collection supplies its own row, not its parent's.
        if entry.item_scope.is_none()
            && (entry.field().and_then(Field::item_schema).is_none()
                || entry.upload_policy().is_some())
        {
            entry.item_scope.clone_from(&entries[parent].item_scope);
        }
        let holder = &entries[parent];
        entry.parent_repeater = match (&holder.item, holder.item_scope.as_deref(), holder.parent) {
            (Some(item_key), Some((_, item_index)), Some(field)) => {
                entries[field].field().map(|repeater| {
                    Arc::new(ParentRepeater {
                        name: repeater.name().to_owned(),
                        path: entries[field].path.clone().unwrap_or_default(),
                        data_path: repeater.item_data_path().to_owned(),
                        item_key: item_key.clone(),
                        item_index: *item_index,
                        outer: entries[field].parent_repeater.clone(),
                    })
                })
            }
            _ => holder.parent_repeater.clone(),
        };
        entries[parent].children.push(index);
    }

    entries.push(entry);
    index
}

#[expect(
    clippy::too_many_lines,
    reason = "the walk resolves each kind of schema entry in one place"
)]
fn walk<'f>(
    entries: &'f mut Vec<Entry>,
    children: &'f Children<'_>,
    keys: &'f [String],
    state: &'f [String],
    parent: Option<usize>,
    mode: Mode<'f>,
) -> WalkFuture<'f> {
    Box::pin(async move {
        let keys = if children.body.uses_page_keys {
            &[]
        } else {
            keys
        };
        children.bind_lazy_schema(entries, parent)?;
        children.expect_collections(state, mode);
        let (inherited, body) = children
            .subjects(entries, parent, keys, state, mode)
            .await?;
        for (position, component) in children
            .slots
            .iter()
            .chain(children.body.components.iter())
            .enumerate()
        {
            let location = children.location(parent.map(|index| &entries[index]), position);
            // Only the schema lives under the data path. Item buttons still address the item.
            let state = if position < children.slots.len()
                && let Some(owner) = parent.map(|index| &entries[index])
                && owner.item.is_some()
            {
                &state[..=owner.container.len()]
            } else {
                state
            };

            // Bind after callbacks have supplied their children, before checking or resolving
            // the action's subject. Item actions share the resolved item's defaults.
            let slot = position < children.slots.len()
                && parent.is_none_or(|parent| entries[parent].item.is_none());
            let defaults = if slot {
                &children.inherited
            } else {
                &children.defaults
            };
            #[cfg(feature = "database")]
            let bound_action = match &defaults.action_host {
                Some(host) => host.bind(component)?,
                None => None,
            };
            #[cfg(feature = "database")]
            let component = bound_action.as_ref().unwrap_or(component);
            let inherited_form = mode.inherited_form(component);
            let component = inherited_form.as_ref().unwrap_or(component);
            let Some(defaults) = Children::component_scope(component, defaults) else {
                continue;
            };
            check_component(component, children, entries, parent, mode)?;

            #[cfg(feature = "database")]
            check_relationship(entries, component, parent)?;

            let mut here = Entry::new(Some(component), keys, state, location.clone(), parent);
            here.defaults = defaults;
            here.may_submit_when_hidden = children.may_submit_when_hidden;
            // Slot visibility reads the owner's scope. Its schema still reads the child scope.
            if slot
                && let Some(parent) = parent
                && matches!(&*component.0, Inner::Node(node) if node.kind == "slot" && node.hidden.value().is_none())
            {
                here.container.clone_from(&entries[parent].container);
            }
            here.from_dynamic_schema = parent.is_some_and(|parent| {
                entries[parent].from_dynamic_schema || (!slot && entries[parent].dynamic)
            });

            if let Mode::Live {
                context,
                state: values,
                ..
            } = mode
            {
                let inherited = if slot {
                    inherited.clone()
                } else {
                    body.clone()
                };
                #[cfg(feature = "database")]
                let inherited = if context.persistence != PersistenceMode::None
                    && matches!(&*component.0, Inner::Node(node) if node.relationship.is_some())
                {
                    here.owner(entries, context)
                } else {
                    inherited
                };
                here.bind(component, context, values, inherited).await?;
            }

            match &*component.0 {
                Inner::Node(node) => {
                    #[cfg(feature = "database")]
                    if let Some(table) = &node.table {
                        here.defaults.action_host = match mode {
                            Mode::Static(_) => table.action_host(None),
                            Mode::Live { context, state, .. } => {
                                table.action_host(Some(&here.context(context).sharing(state)))
                            }
                        };
                    }
                    walk_node(entries, node, here, keys, state, mode).await?;
                }
                Inner::Form(form) => {
                    walk_form(entries, form, here, keys, mode).await?;
                }
                Inner::Field(field) => {
                    walk_field(entries, &**field, here, keys, state, mode).await?;
                }
            }
        }

        Ok(())
    })
}

async fn walk_form(
    entries: &mut Vec<Entry>,
    form: &Form,
    here: Entry,
    keys: &[String],
    mode: Mode<'_>,
) -> laravel::Result<()> {
    let key = Some(form.key.as_str()).filter(|key| !key.is_empty());
    let inner_keys = key.map_or_else(|| keys.to_vec(), |key| with(keys, key));
    let absolute = key.map(|_| inner_keys.join("."));
    let index = push(
        entries,
        Entry {
            key: absolute,
            ..here
        },
    );

    if matches!(mode, Mode::Static(_)) {
        walk(
            entries,
            &Children::from(&form.schema),
            &inner_keys,
            &[],
            Some(index),
            mode,
        )
        .await?;
    }
    Ok(())
}

fn check_component(
    component: &Component,
    children: &Children<'_>,
    entries: &[Entry],
    parent: Option<usize>,
    mode: Mode<'_>,
) -> laravel::Result<()> {
    let display_only = children.defaults.display_only;
    #[cfg(feature = "database")]
    if let Inner::Form(form) = &*component.0
        && form.view.is_none()
        && let Mode::Live { context, .. } = mode
        && context.view_display().is_some()
    {
        return Err(laravel::Error::msg(
            "a view action schema cannot contain a form",
        ));
    }
    if let Some(placement) = parent.and_then(|parent| entries[parent].field_restriction) {
        if let Inner::Field(field) = &*component.0 {
            return Err(laravel::Error::msg(format!(
                "field [{}] cannot bind to the surrounding form from {placement}",
                field.name()
            )));
        }
        if let Inner::Form(_) = &*component.0 {
            // Startup enters forms, but a request resolves each form's tree separately.
            let nested = match mode {
                Mode::Static(_) => iter::successors(parent, |index| entries[*index].parent)
                    .any(|index| entries[index].form().is_some()),
                Mode::Live { context, .. } => context.form_key.is_some(),
            };
            if nested {
                return Err(laravel::Error::msg(format!(
                    "{placement} cannot nest a form inside another form"
                )));
            }
        }
    }
    let id = match &*component.0 {
        Inner::Node(node) => node.id.as_deref(),
        Inner::Field(field) => field.base().wrapper.id.as_ref(),
        Inner::Form(form) => form.id.as_deref(),
    };
    if id.is_some_and(Prop::is_expression) {
        return Err(laravel::Error::msg("id() doesn't take an expression"));
    }
    if let Inner::Form(form) = &*component.0 {
        form.check_conflict_protection()?;
    }

    // The startup checks report these for the components they reach. A component that a
    // `schema()` callback returns is checked here instead, as each request resolves it.
    if matches!(mode, Mode::Live { .. })
        && let Some(problem) = component.validate().err().into_iter().flatten().next()
    {
        let kind = match &*component.0 {
            Inner::Node(node) => node.kind.as_str(),
            Inner::Field(field) => field.base().kind.as_str(),
            Inner::Form(_) => "form",
        };
        return Err(laravel::Error::msg(format!(
            "a \"{kind}\" component: {problem}"
        )));
    }
    if matches!(mode, Mode::Live { .. })
        && let Inner::Field(field) = &*component.0
        && field.simple_item().is_some()
        && field.item_identity().is_some()
    {
        return Err(laravel::Error::msg(
            "a simple collection cannot have item identity, which needs items that are objects",
        ));
    }
    #[cfg(feature = "database")]
    if let Inner::Node(node) = &*component.0
        && (display_only || node.display_items.is_some())
        && (node.relationship.is_some() || node.relationship_condition.is_some())
    {
        return Err(laravel::Error::msg(
            "display items cannot contain persistence mappings",
        ));
    }
    if !display_only {
        return Ok(());
    }

    let Inner::Node(node) = &*component.0 else {
        return Err(laravel::Error::msg(
            "display items cannot contain fields or forms",
        ));
    };
    if node.is_action || !node.methods.is_empty() || !node.surfaces.is_empty() {
        return Err(laravel::Error::msg(
            "display items cannot contain actions, component methods or surfaces",
        ));
    }
    Ok(())
}

#[cfg(feature = "database")]
fn check_relationship(
    entries: &[Entry],
    component: &Component,
    parent: Option<usize>,
) -> laravel::Result<()> {
    if match &*component.0 {
        Inner::Node(node) => node.relationship.is_some(),
        Inner::Field(field) => {
            field.base().relationship.is_some() || field.base().association.is_some()
        }
        Inner::Form(_) => false,
    } {
        match &*component.0 {
            Inner::Node(node) if node.nested_state_path().is_none_or(str::is_empty) => {
                return Err(laravel::Error::msg(
                    "a singular relationship requires a state path",
                ));
            }
            Inner::Field(field)
                if field.base().relationship.is_some() && field.item_schema().is_none() =>
            {
                return Err(laravel::Error::msg(
                    "a collection relationship requires an item field",
                ));
            }
            _ => {}
        }

        let mut ancestor = parent;

        while let Some(index) = ancestor {
            let entry = &entries[index];

            if entry.item.is_some()
                && let Some(parent) = entry.parent
                && entries[parent]
                    .field()
                    .is_some_and(|field| field.base().relationship.is_none())
            {
                return Err(laravel::Error::msg(
                    "a relationship cannot be nested in a collection without its own relationship",
                ));
            }

            ancestor = entry.parent;
        }
    }

    Ok(())
}

async fn walk_node(
    entries: &mut Vec<Entry>,
    node: &CustomComponent,
    here: Entry,
    keys: &[String],
    state: &[String],
    mode: Mode<'_>,
) -> laravel::Result<()> {
    if let NodeProps::Invalid(error) = node.props {
        return Err(laravel::Error::msg(error));
    }
    let key = node.key.as_deref().filter(|key| !key.is_empty());
    let state_path = node.nested_state_path().filter(|path| !path.is_empty());
    let mut inner_keys = key.map_or_else(|| keys.to_vec(), |key| with(keys, key));
    let inner_state = state_path.map_or_else(|| state.to_vec(), |path| with(state, path));
    let absolute = key.map(|_| inner_keys.join("."));
    let path = state_path.map(|_| inner_state.join("."));
    let field_restriction = node.field_restriction.or_else(|| {
        here.parent
            .and_then(|parent| entries[parent].field_restriction)
    });
    let index = push(
        entries,
        Entry {
            key: absolute,
            path,
            dynamic: node.schema.value().is_none(),
            field_restriction,
            ..here
        },
    );

    // Resolve selection from the actual schema, including callback-provided toolbars.
    #[cfg(feature = "database")]
    register_bulk_action(entries, node, index)?;

    let parent = Some(index);
    let mut inherited = entries[index].defaults.clone();
    let mut slots = node.slots.as_slice();
    if node.display_items.is_some() {
        if let (Mode::Static(_), Some(schema)) = (mode, node.schema.value()) {
            node.validate_item_schema(schema.components.len(), None)?;
        }
        if !slots.is_empty() {
            let body = Schema::default();
            let children = Children::new(
                slots,
                &body,
                &inherited,
                entries[index].may_submit_when_hidden,
            );
            walk(entries, &children, &inner_keys, &inner_state, parent, mode).await?;
            slots = &[];
        }
        // Rows are display projections, not part of fill, validation, method routing or
        // persistence. Resolve them only when rendering a visible component.
        if matches!(mode, Mode::Live { .. }) {
            return Ok(());
        }
        inherited.display_only = true;
        inner_keys.push(format!("display-{}", entries[index].location));
    }

    let reads = page_state_frame(mode);
    let schema = match (node.schema.value(), mode) {
        (Some(schema), _) => schema.clone(),
        (None, Mode::Static(_)) => Schema::default(),
        (None, _) if hidden_while_resolving(entries, index, mode).await? => Schema::default(),
        (
            None,
            Mode::Live {
                context,
                state: values,
                ..
            },
        ) => {
            node.schema
                .resolve_in(&entries[index].context_in(context, state), values)
                .await?
        }
    };
    if let Some(reads) = reads {
        entries[index].remember_page_state_reads(reads.leave());
    }
    entries[index].schema_layout = schema.layout.clone();
    if let Some(path) = state_path
        && entries[index].subject.is_some()
        && node.subject_binding().is_none()
    {
        inherited.subject_path =
            Some(join(inherited.subject_path.as_deref().unwrap_or_default(), path).into());
    }
    let children = Children::new(
        slots,
        &schema,
        &inherited,
        entries[index].may_submit_when_hidden,
    );
    walk(entries, &children, &inner_keys, &inner_state, parent, mode).await?;

    walk_record_actions(
        entries,
        index,
        node,
        inner_keys,
        &inner_state,
        &inherited,
        mode,
    )
    .await
}

#[cfg(feature = "database")]
fn register_bulk_action(
    entries: &mut [Entry],
    node: &CustomComponent,
    index: usize,
) -> laravel::Result<()> {
    if node.is_bulk_action()
        && let Some((owner, table)) = Entry::action_table(entries, index)
    {
        if table
            .table
            .as_ref()
            .and_then(|table| table.selection())
            .is_none()
        {
            return Err(laravel::Error::msg("bulk actions require a table query"));
        }
        let table = table.table.clone();
        entries[owner].table_has_bulk_actions = true;
        entries[index].slot_table = table;
    }
    Ok(())
}

async fn walk_record_actions(
    entries: &mut Vec<Entry>,
    index: usize,
    table: &CustomComponent,
    mut inner_keys: Vec<String>,
    inner_state: &[String],
    inherited: &EntryScope,
    mode: Mode<'_>,
) -> laravel::Result<()> {
    let Some(actions) = &table.record_actions else {
        return Ok(());
    };
    #[cfg(feature = "database")]
    let mut missing = None;
    let mut schema = actions.schema.clone();
    match mode {
        Mode::Static(_) => inner_keys.push("recordActions-*".to_owned()),
        Mode::Live {
            context,
            state: values,
            ..
        } => {
            let Some(request) = &context.record_action else {
                return Ok(());
            };
            if entries[index].key.as_ref() != Some(&request.table)
                || hidden_while_resolving(entries, index, mode).await?
            {
                return Ok(());
            }
            let mut here = entries[index].context(context);
            here.component_key = Some(Arc::from(request.table.as_str()));
            let row = actions.row.resolve_in(&here, values).await?;
            schema = actions.for_row(&row);
            schema.subject = match row.subject {
                Some(subject) => Some(subject),
                // Only a guarded receipt read can outlive its row. Never inherit a page subject.
                #[cfg(feature = "database")]
                None if let (Some(key), Some((resource, _))) =
                    (&request.result_for, table.resource_reads.first()) =>
                {
                    missing = Some((key, resource, entries.len()));
                    Some(Subject::none())
                }
                None => return Ok(()),
            };
            inner_keys.push(request.branch.clone());
        }
    }

    // Keep the table as an ancestor for dispatch and authorization. The table renders
    // these children with their rows, not in its ordinary schema or empty state.
    let count = entries[index].children.len();
    let children = Children::record_actions(&schema, inherited);
    walk(
        entries,
        &children,
        &inner_keys,
        inner_state,
        Some(index),
        mode,
    )
    .await?;
    entries[index].children.truncate(count);
    #[cfg(feature = "database")]
    if let Some((key, resource, start)) = missing {
        let target = entries[start..]
            .iter()
            .find(|entry| entry.key.as_ref() == Some(key));
        let Some(Inner::Node(node)) = target
            .and_then(|entry| entry.component.as_ref())
            .map(|component| &*component.0)
        else {
            return Err(laravel::abort(404));
        };
        if node
            .action
            .as_ref()
            .and_then(|action| action.result_resource.as_deref())
            != Some(resource.as_str())
        {
            return Err(laravel::abort(404));
        }
    }
    Ok(())
}

/// Starts collecting the page state that resolving one entry reads, during a request.
fn page_state_frame(mode: Mode<'_>) -> Option<Frame<'_>> {
    match mode {
        Mode::Live { context, .. } => Some(context.memo().page_state.enter()),
        Mode::Static(_) => None,
    }
}

/// Whether a closure hides the entry at `index` or one around it.
async fn hidden_while_resolving(
    entries: &mut [Entry],
    index: usize,
    mode: Mode<'_>,
) -> laravel::Result<bool> {
    let Mode::Live {
        context,
        state,
        discover_hidden_schemas: false,
        schemas_hidden,
    } = mode
    else {
        return Ok(false);
    };
    if schemas_hidden {
        return Ok(true);
    }

    let mut current = Some(index);

    while let Some(index) = current {
        let entry = &entries[index];
        let hidden = match entry.component.as_ref().map(|component| &*component.0) {
            Some(Inner::Node(node)) => Some(&node.hidden),
            Some(Inner::Field(field)) => Some(&field.base().hidden),
            _ => None,
        };
        if let Some(hidden) = hidden.filter(|hidden| !hidden.is_expression()) {
            let version = state.version();
            let resolved = match entry.hidden_by_closure {
                Some((cached, hidden)) if cached == version => hidden,
                _ => {
                    let reads = context.memo().page_state.enter();
                    let resolved = hidden.resolve_in(&entry.context(context), state).await?;
                    entry.remember_visibility_reads(reads.leave());
                    resolved
                }
            };
            entries[index].hidden_by_closure = Some((version, resolved));
            if resolved {
                return Ok(true);
            }
        }

        current = entries[index].parent;
    }

    Ok(false)
}

async fn walk_field(
    entries: &mut Vec<Entry>,
    field: &dyn Field,
    here: Entry,
    keys: &[String],
    state: &[String],
    mode: Mode<'_>,
) -> laravel::Result<()> {
    if !field.base().surfaces.is_empty() && field.key().is_empty() {
        return Err(laravel::Error::msg("a surface owner needs a key"));
    }
    if let Mode::Static(_) = mode
        && let Some(forms) = &field.base().wrapper.action_forms
    {
        forms
            .validate(Some(field.key()), &BTreeMap::new(), mode)
            .await?;
    }
    let container = state;
    let keys = with(keys, field.key());
    let state = with(state, field.name());
    let index = push(
        entries,
        Entry {
            key: Some(keys.join(".")),
            path: Some(state.join(".")),
            ..here
        },
    );
    // A conditional slot may depend on this field or an earlier sibling before
    // the record's `mutate_data_before_fill_using()` runs.
    #[cfg(feature = "database")]
    if let Mode::Live {
        context,
        state: values,
        ..
    } = mode
        && context.persistence == PersistenceMode::Loading
        && field.base().has_attribute()
        && let Some(path) = &entries[index].path
        && get_path(&values.snapshot(), path).is_none()
        && let Some(value) = field
            .base()
            .read_attribute(
                &context
                    .at(container)
                    .with_subject(entries[index].owner(entries, context)),
            )
            .await?
    {
        values.set(path, value);
    }

    let body = Schema::default();
    // The wrapper's slots read state in the field's container, as its siblings do.
    let wrapper = field.base().wrapper_slots(matches!(mode, Mode::Static(_)));
    if !wrapper.is_empty() {
        let children = Children::new(
            &wrapper,
            &body,
            &entries[index].defaults,
            entries[index].may_submit_when_hidden,
        );
        walk(entries, &children, &keys, container, Some(index), mode).await?;
    }
    // Fields without items, such as a checkbox list's bulk toggle buttons, can have slots too.
    let slots = entries[index].field_slots(field, mode, None);
    if !slots.is_empty() {
        let mut children = Children::new(
            &slots,
            &body,
            &entries[index].defaults,
            entries[index].may_submit_when_hidden,
        );
        children.offset = wrapper.len();
        walk(entries, &children, &keys, &state, Some(index), mode).await?;
    }
    let Some(schema) = field.item_schema() else {
        return Ok(());
    };
    walk_items(entries, index, field, schema, &keys, &state, mode).await
}

#[cfg(feature = "database")]
async fn item_subject(
    entries: &[Entry],
    index: usize,
    field: &dyn Field,
    mode: Mode<'_>,
    keys: &[String],
    item_state: &[String],
    position: usize,
) -> laravel::Result<Option<Arc<Scope>>> {
    let entry = &entries[index];
    let (Some(relationship), Mode::Live { context, state, .. }) =
        (&field.base().relationship, mode)
    else {
        return Ok(entry.subject.clone());
    };
    let (item, path) = item_state.split_last().expect("repeater item");
    if let Some(display) = context.view_display() {
        return Ok(display
            .0
            .view_item(&path.join("."), position)
            .map(|(record, values)| context.view_item(record, values)));
    }
    let owner = if context.persistence == PersistenceMode::None {
        entry.subject.clone()
    } else {
        entry.owner(entries, context)
    };
    Ok(relationship
        .subject
        .context(
            &context
                .at(item_state)
                .with_state(state.snapshot())
                .with_entry_scope(&entry.defaults)
                .with_subject(owner),
            &format!("relationship/{}/{}/{item}", keys.join("."), entry.location),
        )
        .await?
        .subject)
}

#[expect(
    clippy::too_many_lines,
    reason = "each item resolves its subject, schema and page state reads before it is walked"
)]
async fn walk_items(
    entries: &mut Vec<Entry>,
    index: usize,
    field: &dyn Field,
    schema: &Prop<Schema>,
    keys: &[String],
    path: &[String],
    mode: Mode<'_>,
) -> laravel::Result<()> {
    if let (Mode::Static(_), Some(schema)) = (mode, schema.value()) {
        field.validate_item_schema(schema.components.len(), None)?;
    }

    let dynamic = schema.value().is_none();
    entries[index].dynamic = dynamic;
    entries[index].may_submit_when_hidden |=
        field.base().submitted_when_hidden.value() != Some(&false);
    let may_submit_when_hidden = entries[index].may_submit_when_hidden;
    let location = entries[index].location.clone();
    let alternatives = if dynamic && matches!(mode, Mode::Static(_)) {
        field.fixed_item_schemas()
    } else {
        Vec::new()
    };
    let items: Vec<String> = match mode {
        Mode::Static(_) if dynamic => (0..alternatives.len())
            .map(|index| format!("*{index}"))
            .collect(),
        Mode::Static(_) => vec!["*".to_owned()],
        Mode::Live { state, .. } => live_items(field, state, &path.join("."))?,
    };
    // A sibling can replace a collection with a stricter one. Don't resolve its rows
    // over budget, but wait until the schema settles before rejecting the draft.
    if let Mode::Live { context, .. } = mode
        && entries[index].from_dynamic_schema
        && !items.is_empty()
        && items.len()
            > field
                .max_items_for_processing(&entries[index].context(context))
                .await?
    {
        return Ok(());
    }
    // An opt-in needs the same protected fields during fill, updates and submission.
    let hidden = dynamic
        && !items.is_empty()
        && hidden_while_resolving(entries, index, mode).await?
        && !may_submit_when_hidden;

    let count = items.len();
    // Browser item keys identify form state, never a branch of a subject.
    let mut inherited = entries[index].defaults.clone();
    if field.base().has_relationship() {
        inherited.subject_path = None;
    }
    for (position, item) in items.into_iter().enumerate() {
        let item_keys = with(keys, &item);
        let item_state = with(path, &item);
        #[cfg(not(feature = "database"))]
        let subject = entries[index].subject.clone();
        #[cfg(feature = "database")]
        let subject =
            item_subject(entries, index, field, mode, keys, &item_state, position).await?;
        let reads = page_state_frame(mode);
        let schema = match (schema.value(), mode) {
            (Some(schema), _) => schema.clone(),
            (None, Mode::Static(_)) => alternatives[position].clone(),
            (None, _) if hidden => Schema::default(),
            (None, Mode::Live { context, state, .. }) => {
                schema
                    .resolve_in(
                        &context
                            .at(&item_state)
                            .with_subject(subject.clone())
                            .with_entry_scope(&inherited)
                            .with_item(&item, position),
                        state,
                    )
                    .await?
            }
        };
        if let Some(reads) = reads {
            entries[index].remember_page_state_reads(reads.leave());
        }
        let slots = entries[index].field_slots(field, mode, Some((&item, position, count)));
        let children = Children::new(&slots, &schema, &inherited, may_submit_when_hidden);
        let item_index = push(
            entries,
            Entry {
                subject,
                defaults: children.defaults.clone(),
                item: Some(item.clone()),
                item_scope: Some(Arc::new((item.clone(), position))),
                item_component_count: schema.components.len(),
                key: Some(item_keys.join(".")),
                path: Some(item_state.join(".")),
                dynamic,
                from_dynamic_schema: entries[index].from_dynamic_schema,
                schema_layout: schema.layout.clone(),
                ..Entry::new(None, keys, path, format!("{location}/{item}"), Some(index))
            },
        );
        let mut item_state = item_state;
        if !field.item_data_path().is_empty() {
            item_state.push(field.item_data_path().to_owned());
        }
        walk(
            entries,
            &children,
            &item_keys,
            &item_state,
            Some(item_index),
            mode,
        )
        .await?;
    }
    Ok(())
}

/// What a field loaded with [`Memo::remember`], with the form values it loaded it for.
type Remembered = (Arc<Map<String, Value>>, Arc<dyn Any + Send + Sync>);

/// The address of the field that remembers a value, and what it loaded the value for.
pub(crate) type RememberKey = (usize, String);

#[derive(Clone)]
pub(crate) struct CachedFill {
    pub(crate) values: Arc<Map<String, Value>>,
    dynamic_paths: Option<Arc<BTreeMap<String, bool>>>,
}

impl CachedFill {
    pub(crate) fn is_dynamic(&self, mut path: &str) -> bool {
        let Some(paths) = &self.dynamic_paths else {
            return false;
        };
        // A separate child fill takes precedence over the row that supplied its siblings.
        loop {
            if let Some(dynamic) = paths.get(path) {
                return *dynamic;
            }
            let Some((parent, _)) = path.rsplit_once('.') else {
                return false;
            };
            path = parent;
        }
    }
}

impl From<&FormState> for CachedFill {
    fn from(state: &FormState) -> Self {
        Self {
            values: state.snapshot(),
            dynamic_paths: state.dynamic_paths(),
        }
    }
}

/// What one request worked out about its forms, which it reuses rather than run their
/// callbacks again, as they may query the database: each form's filled values, and its
/// components resolved for the values it last needed them for, which the next step of a request
/// usually needs again. A submit that succeeded forgets it, since the handler may change what
/// the callbacks find.
#[derive(Default)]
pub(crate) struct Memo {
    pub(crate) subjects: Subjects,
    #[cfg(feature = "database")]
    pub(crate) selections: Mutex<HashMap<SelectionKey, Arc<Value>>>,
    forms: OnceLock<HashMap<String, bool>>,
    fills: Mutex<HashMap<String, CachedFill>>,
    trees: Mutex<HashMap<String, Arc<Tree>>>,
    remembered: Mutex<HashMap<RememberKey, Remembered>>,
    /// The fields with items of each form, by state path, which convert what callbacks read.
    collections: Mutex<HashMap<String, HashMap<String, Component>>>,
    /// Shared with the detached contexts of filter forms, which read the same request.
    pub(crate) page_state: Arc<PageState>,
}

impl Memo {
    /// A fresh memo that reads and records the same page state.
    pub(crate) fn sharing_page_state(&self) -> Self {
        Self {
            page_state: Arc::clone(&self.page_state),
            ..Self::default()
        }
    }

    /// The filled values of the form whose absolute key is `form`, once loaded.
    pub(crate) fn fill(&self, form: &str) -> Option<CachedFill> {
        lock(&self.fills).get(form).cloned()
    }

    pub(crate) fn keep_fill(&self, form: &str, state: &FormState) -> CachedFill {
        let fill = CachedFill::from(state);
        lock(&self.fills).insert(form.to_owned(), fill.clone());
        fill
    }

    /// The components of the form whose absolute key is `form`, when they were last resolved
    /// for `state`.
    pub(crate) fn tree(&self, form: &str, state: &FormState) -> Option<Arc<Tree>> {
        lock(&self.trees)
            .get(form)
            .filter(|tree| state.holds(&tree.values))
            .map(Arc::clone)
    }

    pub(crate) fn keep_tree(&self, form: &str, tree: Arc<Tree>) {
        lock(&self.trees).insert(form.to_owned(), tree);
    }

    /// What `load` returns, loading it once for `key` while the form values in `state` stay the
    /// same, such as a field's options that validation resolved and submission needs again.
    pub(crate) async fn remember<T, Fut>(
        &self,
        key: RememberKey,
        state: &FormState,
        load: impl FnOnce() -> Fut,
    ) -> laravel::Result<T>
    where
        T: Clone + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>>,
    {
        let kept = lock(&self.remembered)
            .get(&key)
            .filter(|(values, _)| state.holds(values))
            .and_then(|(_, value)| value.downcast_ref::<T>().cloned());
        if let Some(value) = kept {
            return Ok(value);
        }

        let values = state.snapshot();
        let value = load().await?;
        lock(&self.remembered).insert(key, (values, Arc::new(value.clone())));

        Ok(value)
    }

    /// What [`Self::remember`] kept for `key` in this request, whatever the form values.
    pub(crate) fn recall<T: Clone + 'static>(&self, key: &RememberKey) -> Option<T> {
        lock(&self.remembered)
            .get(key)
            .and_then(|(_, value)| value.downcast_ref::<T>().cloned())
    }

    /// The value callbacks read for `value`, at the state path `path` of the form whose absolute
    /// key is `form`.
    pub(crate) fn callback_state(&self, form: &str, path: &str, value: Value) -> Value {
        let component = self.collection(form, path);

        match component.as_ref().map(|component| &*component.0) {
            Some(Inner::Field(field)) => field.callback_state(value),
            _ => value,
        }
    }

    /// The value to store for `value`, which a callback sets at the state path `path` of the form
    /// whose absolute key is `form`. A list of text would otherwise be read as item keys.
    pub(crate) fn written_state(&self, form: &str, path: &str, value: Value) -> Value {
        let is_text_list = value
            .as_array()
            .is_some_and(|list| !list.is_empty() && list.iter().all(Value::is_string));
        if !is_text_list {
            return value;
        }
        let component = self.collection(form, path);

        match component.as_ref().map(|component| &*component.0) {
            Some(Inner::Field(field)) => field.filled_items(value.clone()).unwrap_or(value),
            _ => value,
        }
    }

    fn collection(&self, form: &str, path: &str) -> Option<Component> {
        lock(&self.collections).get(form)?.get(path).cloned()
    }

    /// Lets a schema or visibility callback read a field with items that comes after it.
    fn expect_collections(&self, form: &str, components: &[Component], container: &[String]) {
        for component in components {
            match &*component.0 {
                Inner::Field(field) if field.item_schema().is_some() => {
                    lock(&self.collections)
                        .entry(form.to_owned())
                        .or_default()
                        .entry(with(container, field.name()).join("."))
                        .or_insert_with(|| component.clone());
                }
                Inner::Node(node) => {
                    if let Some(schema) = node.schema.value() {
                        let path = node.nested_state_path().filter(|path| !path.is_empty());
                        let container =
                            path.map_or_else(|| container.to_vec(), |path| with(container, path));
                        self.expect_collections(form, &schema.components, &container);
                    }
                }
                _ => {}
            }
        }
    }

    /// Different types of field can share a path, where callbacks read the stored items.
    fn keep_collections(
        &self,
        form: &str,
        entries: &[Entry],
        by_path: &HashMap<String, Vec<usize>>,
    ) {
        let mut collections = lock(&self.collections);
        let fields = collections.entry(form.to_owned()).or_default();

        for (path, indexes) in by_path {
            let kind = |index: usize| {
                let field = entries[index].field()?;
                field.item_schema().map(|_| field.base().kind.as_str())
            };
            let first = indexes[0];
            let converts =
                kind(first).is_some() && indexes.iter().all(|index| kind(*index) == kind(first));
            match &entries[first].component {
                Some(component) if converts => {
                    fields.insert(path.clone(), component.clone());
                }
                _ => {
                    fields.remove(path);
                }
            }
        }
    }

    /// Forgets everything, once a submit succeeded.
    pub(crate) fn forget(&self) {
        #[cfg(feature = "database")]
        lock(&self.selections).clear();
        lock(&self.fills).clear();
        lock(&self.trees).clear();
        lock(&self.remembered).clear();
    }
}

impl fmt::Debug for Memo {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Memo").finish_non_exhaustive()
    }
}

pub(crate) fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(PoisonError::into_inner)
}

#[cfg(test)]
mod tests;
