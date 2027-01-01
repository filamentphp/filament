use std::borrow::Cow;
use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fmt;
#[cfg(feature = "database")]
use std::sync::Weak;
use std::sync::{Arc, LazyLock, Mutex, OnceLock};

#[cfg(feature = "database")]
use laravel::auth::Authenticatable;
use laravel::http::Request;
#[cfg(feature = "database")]
use laravel_http::auth::{AuthCache, RequestUser};
use serde_json::{Map, Value, json};

use crate::Panel;
#[cfg(feature = "database")]
use crate::actions::Pending;
use crate::forms::{CallbackFuture, FormState, WritingForm, get_path, item_keys, relative};
use crate::infolists::EntryScope;
use crate::panel::Settings;
#[cfg(feature = "database")]
use crate::panel::tenancy::Verified;
use crate::persistence::edit::EditSnapshot;
use crate::schemas::{ChartFilterState, Trigger};
#[cfg(feature = "database")]
use crate::subject::Instance;
use crate::subject::{Replacement, Scope};
#[cfg(feature = "database")]
use crate::tables::ActionTable;
use crate::tables::{LayoutRow, RecordActionRequest, RowLoop, TableRequest};
#[cfg(feature = "database")]
use crate::tree::PageTableReader;
use crate::tree::{Inherited, Memo, lock};
use crate::upload::UploadTarget;

#[cfg(feature = "database")]
#[derive(Debug, Default)]
pub(crate) struct ReceiptState {
    pub(crate) pending: Option<Arc<Pending>>,
    pub(crate) target: Option<Value>,
    pub(crate) handler_started: bool,
    pub(crate) data: Map<String, Value>,
}

/// The request and panel of the first context a panel request creates. The reference is weak
/// so that request-local state never keeps the request alive.
#[cfg(feature = "database")]
#[derive(Default)]
struct CurrentRequest(OnceLock<(Weak<Request>, Arc<Settings>)>);

#[cfg(feature = "database")]
impl CurrentRequest {
    fn slot() -> Option<Arc<Self>> {
        crate::panel::panel_local()
    }
}

#[derive(Debug, Default)]
pub(crate) struct ActionState {
    pub(crate) replacement: Option<Value>,
    pub(crate) feedback: Option<ActionStop>,
    pub(crate) serialization_error: Option<serde_json::Error>,
    /// The one-line summary of an incomplete bulk run.
    pub(crate) bulk_message: Option<String>,
}

pub(crate) const UNCOMMITTED: &str = "filament-actions::action.errors.uncommitted";

#[derive(Clone, Debug)]
pub(crate) enum ActionStop {
    #[cfg(feature = "database")]
    Accepted(String),
    /// Accepted work whose enclosing transaction hasn't committed yet.
    #[cfg(feature = "database")]
    Uncommitted(String),
    Halt(String),
    Cancel,
    Failure(String),
    PartialSuccess(String),
    Unknown(String),
}

impl ActionStop {
    pub(crate) fn is_terminal(&self) -> bool {
        !matches!(self, Self::Halt(_) | Self::Cancel | Self::Failure(_))
    }

    pub(crate) fn feedback(&self) -> (&'static str, Cow<'_, str>) {
        match self {
            #[cfg(feature = "database")]
            Self::Accepted(_) => ("accepted", Cow::Borrowed("")),
            #[cfg(feature = "database")]
            Self::Uncommitted(_) => ("unknown", Cow::Owned(crate::localization::get(UNCOMMITTED))),
            Self::Halt(message) => ("halt", Cow::Borrowed(message)),
            Self::Cancel => ("cancel", Cow::Borrowed("")),
            Self::Failure(message) => ("failure", Cow::Borrowed(message)),
            Self::PartialSuccess(message) => ("partialSuccess", Cow::Borrowed(message)),
            Self::Unknown(message) => ("unknown", Cow::Borrowed(message)),
        }
    }

    pub(crate) fn write_to(&self, response: &mut Value) {
        let (outcome, message) = self.feedback();
        response["outcome"] = Value::from(outcome);
        #[cfg(feature = "database")]
        if let Self::Accepted(id) | Self::Uncommitted(id) = self {
            response["requestId"] = Value::from(id.clone());
        }
        if !message.is_empty() {
            response["message"] = Value::from(message.into_owned());
        }
    }
}

impl fmt::Display for ActionStop {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(self.feedback().0)
    }
}

impl std::error::Error for ActionStop {}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(crate) enum PersistenceMode {
    None,
    Bound,
    #[cfg(feature = "database")]
    Loading,
}

#[derive(Debug)]
pub(crate) struct SavedForm {
    pub(crate) key: String,
    pub(crate) depth: usize,
    /// A local save survives even if the owner rejects the handoff.
    pub(crate) local: bool,
}

#[derive(Clone, Debug)]
pub(crate) struct ItemScope {
    pub(crate) subject: Option<Arc<Scope>>,
    pub(crate) defaults: EntryScope,
}

/// The nearest field with items around a component, and its item that holds the component.
#[derive(Debug)]
pub(crate) struct ParentRepeater {
    pub(crate) name: String,
    pub(crate) path: String,
    pub(crate) data_path: String,
    pub(crate) item_key: String,
    pub(crate) item_index: usize,
    /// The one around the field itself.
    pub(crate) outer: Option<Arc<ParentRepeater>>,
}

#[derive(Debug, Default)]
pub(crate) struct BrowserPaths {
    pub(crate) fields: BTreeSet<String>,
    pub(crate) withheld: BTreeSet<String>,
    pub(crate) selectors: BTreeMap<String, ItemSelector>,
}

type LoadFilled = Arc<dyn Fn() -> CallbackFuture<Arc<Map<String, Value>>> + Send + Sync>;

/// Loads the form's values as the server fills them, without the browser's input, once per
/// request.
#[derive(Clone)]
pub(crate) struct FilledState(pub(crate) LoadFilled);

impl fmt::Debug for FilledState {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("FilledState")
            .finish_non_exhaustive()
    }
}

#[derive(Debug)]
pub(crate) struct ItemSelector {
    pub(crate) item_path: String,
    pub(crate) identity: String,
}

impl ItemSelector {
    pub(crate) fn read(&self, state: &FormState) -> Value {
        // A custom identity such as `@odata.id` is a literal item key.
        get_path(&state.snapshot(), &self.item_path)
            .and_then(|item| item.get(&self.identity))
            .cloned()
            .unwrap_or(Value::Null)
    }
}

/// What a callback runs with, such as a select's options closure: the request, and the values
/// of the form around the component. Callbacks take it as their only argument besides their own
/// input, so Filament can add to it without changing their signatures.
///
/// Within one request, the callbacks that work out a form's components and whether its fields
/// are hidden or disabled run once each time the values change, not once for each field or item,
/// and a form fills once. A submit that succeeded runs them again.
///
/// Read the logged-in user from the request. For example, show a field only to authenticated
/// users:
///
/// ```no_run
/// use filament::Context;
/// use filament::forms::TextInput;
///
/// # fn example<User: laravel::auth::Authenticatable>() -> TextInput {
/// TextInput::new("internal_notes")
///     .visible(|context: Context| async move {
///         Ok(context.request().user::<User>().await?.is_some())
///     })
/// # }
/// ```
///
/// Authentication alone does not grant access to a record. Authorize the user before querying
/// with values from the form.
#[derive(Clone, Debug)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "form submission, read-only projections, disabled ancestors and menu placement are independent"
)]
pub struct Context {
    pub(crate) panel: Arc<Settings>,
    pub(crate) component_key: Option<Arc<str>>,
    pub(crate) table_definition_key: Option<Arc<str>>,
    pub(crate) columns_layout: Option<bool>,
    #[cfg(feature = "database")]
    pub(crate) table_has_bulk_actions: bool,
    /// For a bulk action, the table whose selection it runs on.
    #[cfg(feature = "database")]
    pub(crate) slot_table: Option<Arc<dyn ActionTable>>,
    #[cfg(feature = "database")]
    pub(crate) file_component: Option<(Arc<str>, bool)>,
    pub(crate) table: Option<Arc<TableRequest>>,
    pub(crate) table_filters: Option<Arc<Map<String, Value>>>,
    /// The absolute key of the component being rendered, if it has one.
    pub(crate) rendered_key: Option<Arc<str>>,
    /// The chosen filter and validated filters form values of the chart whose data loads.
    pub(crate) chart_filters: Option<Arc<ChartFilterState>>,
    pub(crate) record_action: Option<Arc<RecordActionRequest>>,
    pub(crate) record_action_parent: Option<Arc<Inherited>>,
    pub(crate) form_key: Option<Arc<str>>,
    pub(crate) upload_target: Option<Arc<UploadTarget>>,
    pub(crate) form_uploads: Option<Arc<HashMap<String, Context>>>,
    /// The form's filled values, which uploads trust as existing files.
    pub(crate) filled: Option<FilledState>,
    pub(crate) subject: Option<Arc<Scope>>,
    /// Forms start a new subject scope but must still address the record bound by the page.
    #[cfg(feature = "database")]
    pub(crate) page_record: Option<Instance>,
    pub(crate) persistence: PersistenceMode,
    #[cfg(feature = "database")]
    pub(crate) form_columns: Option<Arc<BTreeSet<&'static str>>>,
    pub(crate) edit: Option<Arc<EditSnapshot>>,
    pub(crate) item_scopes: Arc<HashMap<String, ItemScope>>,
    pub(crate) replacement: Option<Replacement>,
    pub(crate) action: Option<Arc<Mutex<ActionState>>>,
    #[cfg(feature = "database")]
    pub(crate) receipt: Option<Arc<Mutex<ReceiptState>>>,
    pub(crate) entry_scope: EntryScope,
    pub(crate) entry_state: Option<Arc<Value>>,
    pub(crate) column_state: Option<Arc<Value>>,
    pub(crate) column_record: Option<Arc<crate::resources::Record<String>>>,
    pub(crate) layout_row: Option<Arc<LayoutRow>>,
    /// The state a lazy-loaded state group worked out for the entry being rendered.
    pub(crate) lazy_loaded_state: Option<Arc<crate::infolists::LoadedState>>,
    /// Whether the components render in a form that submits directly.
    pub(crate) submits_directly: bool,
    /// Whether display projections are inside an automatic refresh's read-only subtree.
    pub(crate) requires_read_only: bool,
    upload_scope: Option<Arc<str>>,
    request: Arc<Request>,
    arguments: Arc<Map<String, Value>>,
    submit_result: Option<Arc<Value>>,
    /// Names sent by the modal before its form omitted hidden and disabled fields.
    #[cfg(feature = "database")]
    pub(crate) submitted_fields: Option<Arc<HashSet<String>>>,
    /// The join row of a table row that lists each link separately, for its record actions.
    #[cfg(feature = "database")]
    pub(crate) pivot_link: Option<u64>,
    /// Pivot values a direct call passed without a form field.
    #[cfg(feature = "database")]
    pub(crate) direct_pivot: Option<Arc<Value>>,
    #[cfg(feature = "database")]
    pub(crate) replica_source: Option<Instance>,
    pub(crate) surface_owner_key: Option<Arc<str>>,
    pub(crate) surface_path: Arc<[(String, String)]>,
    pub(crate) from_dynamic_schema: bool,
    mount_owner: Option<Arc<Context>>,
    pub(crate) parent_data: Option<Arc<Value>>,
    pub(crate) saved: Arc<OnceLock<SavedForm>>,
    pub(crate) terminal_action: Arc<OnceLock<(usize, Option<ActionStop>)>>,
    pub(crate) fill_paths: Arc<HashMap<String, BTreeSet<String>>>,
    /// Absolute keys of lazy branches needed for modal fill bindings or an active edit.
    pub(crate) revealed_schemas: Option<Arc<HashSet<String>>>,
    state: FormState,
    old: Value,
    pub(crate) later_updates: Option<Arc<HashSet<String>>>,
    item: Option<(String, usize)>,
    pub(crate) parent_repeater: Option<Arc<ParentRepeater>>,
    pub(crate) writing_form: Option<Arc<WritingForm>>,
    /// The levels of the state path of the container around the component, which
    /// [`Context::get`] and [`Context::set`] read relative paths from.
    container: Arc<[String]>,
    /// What the request worked out about its forms, which every context of the request shares.
    memo: Arc<Memo>,
    /// The absolute key of the form whose fields with items convert what [`Context::get`] reads,
    /// or `None` when the state holds values as the form submits them.
    pub(crate) converts_for: Option<Arc<str>>,
    /// Whether a component around the form, outside it, is disabled, which disables the form's
    /// fields.
    disabled: bool,
    /// Collection paths and their optional item selectors, including withheld collections.
    pub(crate) items: Arc<BTreeMap<String, Option<String>>>,
    paths: Option<Arc<BrowserPaths>>,
    /// The triggers the slot around an action or an action group gives it, for an action and
    /// for a group.
    pub(crate) default_triggers: Option<Arc<(Trigger, Trigger)>>,
    /// Whether an action or an action group is drawn in its group's dropdown menu.
    pub(crate) in_menu: bool,
    /// The page tables the component's callbacks can read.
    #[cfg(feature = "database")]
    pub(crate) page_table_reader: PageTableReader,
    /// Whether the component is resolving its content, rather than its schema or visibility.
    #[cfg(feature = "database")]
    pub(crate) can_read_page_table: bool,
}

/// The panel settings of a context outside any panel request.
static DEFAULT_PANEL: LazyLock<Arc<Settings>> =
    LazyLock::new(|| Arc::new(Panel::new("filament").settings));

static EMPTY_FILTERS: LazyLock<Map<String, Value>> = LazyLock::new(Map::new);

impl Context {
    pub(crate) fn for_filters(&self) -> Self {
        // Filter forms have their own state and memo, even inside another form or table, but
        // read the request's page state.
        let mut context = Self::detached(Arc::clone(&self.request), Arc::clone(&self.panel));
        context.memo = Arc::new(self.memo.sharing_page_state());
        context
    }

    pub(crate) fn new(request: impl Into<Arc<Request>>, panel: Arc<Settings>) -> Self {
        let context = Self::detached(request.into(), panel);
        #[cfg(feature = "database")]
        if let Some(current) = CurrentRequest::slot() {
            current
                .0
                .get_or_init(|| (Arc::downgrade(&context.request), Arc::clone(&context.panel)));
        }
        context
    }

    /// The first panel context of the current HTTP request, otherwise one with an empty
    /// request and default panel settings, for reads from application code.
    pub(crate) fn current() -> Self {
        #[cfg(feature = "database")]
        if let Some(current) = CurrentRequest::slot()
            && let Some((request, panel)) = current.0.get()
            && let Some(request) = request.upgrade()
        {
            return Self::detached(request, Arc::clone(panel));
        }
        #[expect(
            clippy::default_trait_access,
            reason = "Laravel doesn't re-export the underlying HTTP request type"
        )]
        let request = Request::from_http(Default::default());
        Self::detached(Arc::new(request), Arc::clone(&DEFAULT_PANEL))
    }

    #[cfg(feature = "database")]
    pub(crate) async fn for_caller<A: Authenticatable>(access: &A) -> laravel::Result<Self> {
        // Keep the verified tenant, but never inherit another caller's cached identity.
        #[expect(
            clippy::default_trait_access,
            reason = "Laravel doesn't re-export the underlying HTTP request type"
        )]
        let mut request = Request::from_http(Default::default());
        request.extensions_mut().insert(AuthCache::default());
        // tenantquery:allow insert: Set the caller in the request extensions.
        RequestUser::insert(request.extensions_mut(), access.clone());
        let panel = if let Some(tenant) = Verified::current() {
            if !(tenant.allows)(access, &*tenant.model).await? {
                return Err(laravel::abort(403));
            }
            let panel = Arc::clone(&tenant.panel);
            request.extensions_mut().insert(tenant);
            panel
        } else {
            Self::current().panel
        };
        Ok(Self::detached(Arc::new(request), panel))
    }

    fn detached(request: Arc<Request>, panel: Arc<Settings>) -> Self {
        Self {
            panel,
            component_key: None,
            table_definition_key: None,
            columns_layout: None,
            #[cfg(feature = "database")]
            table_has_bulk_actions: false,
            #[cfg(feature = "database")]
            slot_table: None,
            #[cfg(feature = "database")]
            file_component: None,
            table: None,
            table_filters: None,
            rendered_key: None,
            chart_filters: None,
            record_action: None,
            record_action_parent: None,
            form_key: None,
            upload_target: None,
            form_uploads: None,
            filled: None,
            subject: None,
            #[cfg(feature = "database")]
            page_record: None,
            persistence: PersistenceMode::None,
            #[cfg(feature = "database")]
            form_columns: None,
            edit: None,
            item_scopes: Arc::default(),
            replacement: None,
            action: None,
            #[cfg(feature = "database")]
            receipt: None,
            entry_scope: EntryScope::default(),
            entry_state: None,
            column_state: None,
            column_record: None,
            layout_row: None,
            lazy_loaded_state: None,
            submits_directly: false,
            requires_read_only: false,
            upload_scope: None,
            request,
            arguments: Arc::default(),
            submit_result: None,
            #[cfg(feature = "database")]
            submitted_fields: None,
            #[cfg(feature = "database")]
            pivot_link: None,
            #[cfg(feature = "database")]
            direct_pivot: None,
            #[cfg(feature = "database")]
            replica_source: None,
            surface_owner_key: None,
            surface_path: Arc::default(),
            from_dynamic_schema: false,
            mount_owner: None,
            parent_data: None,
            saved: Arc::default(),
            terminal_action: Arc::default(),
            fill_paths: Arc::default(),
            revealed_schemas: None,
            state: FormState::default(),
            old: Value::Null,
            later_updates: None,
            item: None,
            parent_repeater: None,
            writing_form: None,
            container: Arc::from([]),
            memo: Arc::default(),
            converts_for: None,
            disabled: false,
            items: Arc::default(),
            paths: None,
            default_triggers: None,
            in_menu: false,
            #[cfg(feature = "database")]
            page_table_reader: PageTableReader::None,
            #[cfg(feature = "database")]
            can_read_page_table: false,
        }
    }

    /// The ID of the panel handling the request, such as `admin`, or `None` outside a panel
    /// request, such as in a background job.
    #[must_use]
    pub fn panel_id(&self) -> Option<&str> {
        (!Arc::ptr_eq(&self.panel, &DEFAULT_PANEL)).then_some(self.panel.id.as_str())
    }

    /// The untrusted arguments of the current action or surface.
    #[must_use]
    pub fn arguments(&self) -> &Map<String, Value> {
        &self.arguments
    }

    /// Returns an error that stops this action without closing its dialog.
    pub fn halt(&self) -> laravel::Error {
        self.halt_with_message("")
    }

    /// Stops the action and keeps its draft open with a message.
    pub fn halt_with_message(&self, message: impl Into<String>) -> laravel::Error {
        ActionStop::Halt(message.into()).into()
    }

    /// Returns an error that stops this action and dismisses its dialog.
    pub fn cancel(&self) -> laravel::Error {
        ActionStop::Cancel.into()
    }

    /// Clears feedback reported earlier in the handler or either action hook.
    ///
    /// # Errors
    /// Returns an error outside an action.
    pub fn success(&self) -> laravel::Result<()> {
        self.report_outcome(None)
    }

    /// Reports a failure without stopping the action or rolling back its transaction.
    ///
    /// # Errors
    /// Returns an error outside an action.
    pub fn failure(&self, message: impl Into<String>) -> laravel::Result<()> {
        self.report_outcome(Some(ActionStop::Failure(message.into())))
    }

    /// Reports that only part of the action succeeded without stopping the action.
    ///
    /// # Errors
    /// Returns an error outside an action.
    pub fn partial_success(&self, message: impl Into<String>) -> laravel::Result<()> {
        self.report_outcome(Some(ActionStop::PartialSuccess(message.into())))
    }

    /// Reports an uncertain result without stopping the action.
    ///
    /// # Errors
    /// Returns an error outside an action.
    pub fn unknown(&self, message: impl Into<String>) -> laravel::Result<()> {
        self.report_outcome(Some(ActionStop::Unknown(message.into())))
    }

    fn report_outcome(&self, feedback: Option<ActionStop>) -> laravel::Result<()> {
        let Some(action) = &self.action else {
            return Err(laravel::Error::msg("only an action can report an outcome"));
        };
        lock(action).feedback = feedback;
        Ok(())
    }

    /// Opens another action's dialog on success. The last request wins, without
    /// interrupting the handler, its hooks or its transaction.
    ///
    /// # Errors
    /// Returns an error outside an action, for an empty key or for non-object arguments.
    pub fn replace_action(
        &self,
        action: impl Into<String>,
        arguments: Value,
    ) -> laravel::Result<()> {
        let Some(state) = &self.action else {
            return Err(laravel::Error::msg(
                "only an action can request a replacement",
            ));
        };
        let action = action.into();
        if action.is_empty() {
            return Err(laravel::Error::msg("a replacement action needs a key"));
        }
        let Value::Object(arguments) = arguments else {
            return Err(laravel::Error::msg(
                "replacement arguments must be an object",
            ));
        };
        let mut request = json!({"action": action});
        if !arguments.is_empty() {
            request["arguments"] = Value::Object(arguments);
        }
        lock(state).replacement = Some(request);
        Ok(())
    }

    /// The unvalidated drafts of earlier surface owners, outermost first, excluding the
    /// current draft. Read the current draft with [`Context::get`].
    #[must_use]
    pub fn ancestor_drafts(&self) -> Vec<Value> {
        let mut drafts = Vec::new();
        let mut owner = self.mount_owner.as_deref();
        while let Some(context) = owner {
            drafts.push(Value::Object(Map::clone(&context.state.snapshot())));
            owner = context.mount_owner.as_deref();
        }
        drafts.reverse();
        drafts
    }

    /// The validated owner form data when `validate_parent_form(true)` was requested.
    #[must_use]
    pub fn parent_data(&self) -> Option<&Value> {
        self.parent_data.as_deref()
    }

    /// The original record during replication, including callbacks after the copy is saved.
    ///
    /// # Errors
    /// Returns an error when `M` differs from the original record's type.
    #[cfg(feature = "database")]
    pub fn replica_source<M: Send + Sync + 'static>(&self) -> laravel::Result<Option<Arc<M>>> {
        self.replica_source
            .clone()
            .map(|source| {
                source.downcast::<M>().map_err(|_| {
                    laravel::Error::msg(
                        "the requested instance type does not match the replica source type",
                    )
                })
            })
            .transpose()
    }

    /// Validated, applied filters for a header or toolbar action that opted in with `access_table_filters(true)`.
    #[must_use]
    pub fn table_filters(&self) -> Option<&Map<String, Value>> {
        self.table_filters.as_deref()
    }

    /// The applied values of the page's filters form, validated on the server, or an empty map
    /// on a page without filters. A component that reads them refreshes when they change, so it
    /// needs a key and must be read-only.
    ///
    /// # Errors
    /// Fails with a `422` when the values the browser sent don't pass validation.
    pub async fn page_filters(&self) -> laravel::Result<Map<String, Value>> {
        let state = &self.memo.page_state;
        let Some((filters, slug)) = state.page.get() else {
            return Ok(Map::new());
        };
        let sent = self.read_page_state("pageFilters");
        if let Some(values) = &*lock(&state.applied_filters) {
            return Ok(values.clone());
        }
        let values = filters.applied(self, slug, sent.as_ref()).await?;
        *lock(&state.applied_filters) = Some(values.clone());
        Ok(values)
    }

    /// Reads one page-state field from the outermost method request, such as `pageFilters`, or
    /// one key inside it, such as `chartFilters.orders::chart`, and records the read on the
    /// component being rendered. It isn't validated.
    pub(crate) fn read_page_state(&self, path: &str) -> Option<Value> {
        self.memo.page_state.read(path, true)
    }

    /// The option the user chose from the filter of the chart whose data loads, otherwise its
    /// default, or `None` when it has no choice.
    #[must_use]
    pub fn chart_filter(&self) -> Option<String> {
        self.chart_filters.as_ref()?.filter.clone()
    }

    /// The validated values of the filters form of the chart whose data loads, or an empty map
    /// when it has none.
    #[must_use]
    pub fn chart_filters(&self) -> &Map<String, Value> {
        self.chart_filters
            .as_ref()
            .map_or(&EMPTY_FILTERS, |filters| &filters.values)
    }

    /// The explicit form's result during an owner handoff, otherwise `null`.
    #[must_use]
    pub fn submit_result(&self) -> &Value {
        self.submit_result.as_deref().unwrap_or(&Value::Null)
    }

    pub(crate) fn is_handoff(&self) -> bool {
        self.submit_result.is_some()
    }

    pub(crate) fn with_arguments(&self, arguments: Map<String, Value>) -> Self {
        Self {
            arguments: Arc::new(arguments),
            ..self.clone()
        }
    }

    pub(crate) fn with_result(&self, result: Value) -> Self {
        Self {
            submit_result: Some(Arc::new(result)),
            ..self.clone()
        }
    }

    pub(crate) fn mounted(&self, name: &str) -> Self {
        let owner = self
            .surface_owner_key
            .as_deref()
            .or(self.form_key.as_deref())
            .expect("a surface owner has a key");
        let mut path = self.surface_path.to_vec();
        path.push((owner.to_owned(), name.to_owned()));
        Self {
            arguments: Arc::clone(&self.arguments),
            surface_path: path.into(),
            from_dynamic_schema: self.from_dynamic_schema,
            mount_owner: Some(Arc::new(self.clone())),
            saved: Arc::clone(&self.saved),
            terminal_action: Arc::clone(&self.terminal_action),
            // A related record action's modal writes to the row's link and rejects pivot values
            // that the modal sent for hidden fields.
            #[cfg(feature = "database")]
            submitted_fields: self.submitted_fields.clone(),
            #[cfg(feature = "database")]
            pivot_link: self.row_link(),
            ..Self::new(Arc::clone(&self.request), Arc::clone(&self.panel))
        }
    }

    /// Whether this is a form in an action's or surface's dialog, which may fill from the
    /// browser's arguments or the owner's draft.
    pub(crate) fn is_mounted(&self) -> bool {
        !self.surface_path.is_empty()
    }

    /// A direct run's context owned by `owner`, as an action's dialog is, without a surface.
    #[cfg(feature = "database")]
    pub(crate) fn owned_by(&self, owner: &Context) -> Self {
        Self {
            mount_owner: Some(Arc::new(owner.clone())),
            ..self.clone()
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn has_mount_owner(&self) -> bool {
        self.mount_owner.is_some()
    }

    pub(crate) fn mount_owner(&self) -> Self {
        let owner = self
            .mount_owner
            .as_deref()
            .expect("an action form is mounted");
        owner.with_state(owner.state.snapshot())
    }

    pub(crate) fn mark_saved(&self, key: &str, local: bool) {
        self.saved.get_or_init(|| SavedForm {
            key: key.to_owned(),
            depth: self.surface_path.len(),
            local,
        });
    }

    pub(crate) fn mark_terminal_action(&self, feedback: Option<ActionStop>) {
        self.terminal_action
            .get_or_init(|| (self.surface_path.len(), feedback));
    }

    pub(crate) fn action_stop<'a>(&self, error: &'a laravel::Error) -> Option<&'a ActionStop> {
        if self.saved.get().is_some() || self.terminal_action.get().is_some() {
            return None;
        }
        let stop = error.downcast_ref::<ActionStop>()?;
        // The action transaction has settled. A later hook or render must not invite a retry.
        if stop.is_terminal() {
            self.mark_terminal_action(Some(stop.clone()));
        }
        Some(stop)
    }

    pub(crate) fn with_subject(&self, subject: Option<Arc<Scope>>) -> Self {
        Self {
            subject,
            replacement: None,
            ..self.clone()
        }
    }

    /// The link that a related record action changes: the row's own link in a table that lists
    /// each link separately, or the link an enclosing context identified.
    #[cfg(feature = "database")]
    pub(crate) fn row_link(&self) -> Option<u64> {
        self.record_action
            .as_ref()
            .filter(|_| self.entry_scope.table_uses_link_keys)
            .and_then(|request| request.key.parse().ok())
            .or(self.pivot_link)
    }

    pub(crate) fn with_entry_scope(mut self, scope: &EntryScope) -> Self {
        self.entry_scope = scope.clone();
        self
    }

    /// Each policy callback gets an isolated snapshot of the component's state.
    pub(crate) fn for_upload(&self) -> Self {
        self.with_state(self.state.snapshot())
    }

    pub(crate) fn writing(&self) -> Self {
        Self {
            replacement: Some(Arc::default()),
            ..self.clone()
        }
    }

    /// The same request and container with its own copy of `values` as the form's state.
    pub(crate) fn with_state(&self, values: impl Into<Arc<Map<String, Value>>>) -> Self {
        Self {
            replacement: None,
            writing_form: None,
            state: FormState::new(values),
            old: Value::Null,
            ..self.clone()
        }
    }

    /// The same request, in the container whose state path has the levels `container` of the
    /// form's `filled` values.
    pub(crate) fn filled_at(&self, filled: Arc<Map<String, Value>>, container: &[String]) -> Self {
        Self {
            container: Arc::from(container),
            ..self.with_state(filled)
        }
    }

    pub(crate) fn with_item(&self, key: &str, index: usize) -> Self {
        Self {
            item: Some((key.to_owned(), index)),
            ..self.clone()
        }
    }

    /// Capture only the collection scope, never its state or the memo holding this tree.
    pub(crate) fn scope(&self) -> impl Fn(&Self) -> Self + Clone + Send + Sync + use<> {
        let subject = self.subject.clone();
        let defaults = self.entry_scope.clone();
        let container = Arc::clone(&self.container);
        let item = self.item.clone();
        move |context| {
            let mut scoped = context
                .at(&container)
                .with_subject(subject.clone())
                .with_entry_scope(&defaults);
            scoped.item.clone_from(&item);
            if let Some(key) = context.item_key() {
                let scope = ItemScope {
                    subject: context.subject.clone(),
                    defaults: context.entry_scope.clone(),
                };
                scoped.item_scopes = Arc::new(HashMap::from([(key.to_owned(), scope)]));
            }
            scoped
        }
    }

    /// The context beside the field whose item directly holds the component.
    pub(crate) fn beside_items(&self) -> Self {
        let levels = self.container.len().saturating_sub(2);
        let mut context = self.at(&self.container[..levels]);
        context.parent_repeater = self
            .parent_repeater
            .as_ref()
            .and_then(|repeater| repeater.outer.clone());
        context
    }

    /// The stable key of the item whose schema is being resolved.
    #[must_use]
    pub fn item_key(&self) -> Option<&str> {
        self.item.as_ref().map(|(key, _)| key.as_str())
    }

    /// The zero-based position of the item whose schema is being resolved.
    #[must_use]
    pub fn item_index(&self) -> Option<usize> {
        self.item.as_ref().map(|(_, index)| *index)
    }

    /// The name of the nearest repeater, or other field with items, whose item holds the
    /// component, through any layout or nested repeater in between.
    #[must_use]
    pub fn parent_repeater(&self) -> Option<&str> {
        self.parent_repeater
            .as_deref()
            .map(|repeater| repeater.name.as_str())
    }

    /// The absolute state path of the parent repeater, such as `teams.0.members`.
    #[must_use]
    pub fn parent_repeater_state_path(&self) -> Option<&str> {
        self.parent_repeater
            .as_deref()
            .map(|repeater| repeater.path.as_str())
    }

    /// The key of the parent repeater's item that holds the component.
    #[must_use]
    pub fn parent_repeater_item_key(&self) -> Option<&str> {
        self.parent_repeater
            .as_deref()
            .map(|repeater| repeater.item_key.as_str())
    }

    /// The zero-based position of the parent repeater's item that holds the component.
    #[must_use]
    pub fn parent_repeater_item_index(&self) -> Option<usize> {
        self.parent_repeater
            .as_deref()
            .map(|repeater| repeater.item_index)
    }

    /// Validates the parent repeater's item that holds the component, and returns its submitted
    /// data, after each field's `submit_using()`, as the submit handler would receive it. Only
    /// the item's fields are validated, and their errors stop the action and appear on those fields.
    ///
    /// # Errors
    ///
    /// Returns the item's validation errors, or an error when no action inside a repeater item
    /// is running.
    pub async fn parent_repeater_item_state(&self) -> laravel::Result<Map<String, Value>> {
        self.resolve_parent_repeater_item_state(true).await
    }

    /// Returns the submitted data of the parent repeater's item that holds the component, as
    /// [`Self::parent_repeater_item_state`] does, without validating it.
    ///
    /// # Errors
    ///
    /// Returns an error when no action inside a repeater item is running.
    pub async fn parent_repeater_item_state_snapshot(&self) -> laravel::Result<Map<String, Value>> {
        self.resolve_parent_repeater_item_state(false).await
    }

    async fn resolve_parent_repeater_item_state(
        &self,
        validate: bool,
    ) -> laravel::Result<Map<String, Value>> {
        let (Some(repeater), Some(form)) = (self.parent_repeater.as_deref(), &self.writing_form)
        else {
            return Err(laravel::Error::msg(
                "a repeater item's state is only available while an action inside the item runs",
            ));
        };
        form.item(
            &format!("{}.{}", repeater.path, repeater.item_key),
            &repeater.data_path,
            validate,
        )
        .await
    }

    /// Validates the fields inside a component without submitting. Choose its absolute key
    /// on the server, or use `.` for the component that owns the writing method and
    /// `./delivery` for its keyed child, including inside a repeater item. Propagate the
    /// error to return the scoped field errors. Configure the method with
    /// [`settle_updates(true)`](crate::schemas::Method::settle_updates) to run pending
    /// container and form update hooks before validation.
    ///
    /// # Errors
    /// Returns an error outside a writing method in a form, for a missing component, or when
    /// validation fails.
    pub async fn validate_schema(&self, key: &str) -> laravel::Result<()> {
        self.writing_form
            .as_ref()
            .ok_or_else(|| {
                laravel::Error::msg("validating a schema requires a writing method inside a form")
            })?
            .validate_schema(key)
            .await
    }

    /// The same context for a direct child of a slot that gives its actions `action` and its
    /// action groups `group` as their default triggers.
    pub(crate) fn with_default_triggers(&self, action: Trigger, group: Trigger) -> Self {
        Self {
            default_triggers: Some(Arc::new((action, group))),
            ..self.clone()
        }
    }

    /// The same context for a component whose parent gives it no default triggers.
    pub(crate) fn without_default_triggers(&self) -> Self {
        Self {
            default_triggers: None,
            ..self.clone()
        }
    }

    /// The same context for a component drawn in a dropdown menu, when `in_menu`.
    pub(crate) fn in_menu(&self, in_menu: bool) -> Self {
        Self {
            in_menu,
            ..self.clone()
        }
    }

    /// The same context for a form inside a component that's disabled, when `disabled`.
    pub(crate) fn disabled_around(&self, disabled: bool) -> Self {
        Self {
            disabled: self.disabled || disabled,
            ..self.clone()
        }
    }

    /// Whether a component around the form, outside it, is disabled.
    pub(crate) fn disabled_outside(&self) -> bool {
        self.disabled
    }

    /// What the request worked out about its forms.
    pub(crate) fn memo(&self) -> &Memo {
        &self.memo
    }

    /// The same request, sharing `state` instead of a copy, for settings that read the state
    /// without changing it.
    pub(crate) fn sharing(&self, state: &FormState) -> Self {
        Self {
            state: state.clone(),
            ..self.clone()
        }
    }

    /// The same context in the container around this one, such as a slot's owner for the
    /// content that the slot nests under its name.
    pub(crate) fn in_parent_container(&self) -> Self {
        let levels = self.container.len().saturating_sub(1);
        Self {
            container: Arc::from(&self.container[..levels]),
            ..self.clone()
        }
    }

    /// The same request and state, for a component inside the container whose state path has
    /// the levels `container`. Display items keep their selectors throughout their schema.
    pub(crate) fn at(&self, container: &[String]) -> Self {
        Self {
            container: Arc::from(container),
            item: self.item.clone().filter(|_| self.entry_scope.display_only),
            upload_target: None,
            ..self.clone()
        }
    }

    /// The same request and state, in a form whose fields with items are at `items`. Once
    /// resolved, `paths` limits expressions to the browser's fields and rendered item selectors.
    pub(crate) fn with_paths(
        &self,
        items: Arc<BTreeMap<String, Option<String>>>,
        paths: Option<Arc<BrowserPaths>>,
    ) -> Self {
        Self {
            items,
            paths,
            ..self.clone()
        }
    }

    // The declared fields aren't known yet in schema and visibility callbacks. A preview
    // must not fall through to raw state or subscribe to an item's identity metadata.
    pub(crate) fn entry_state_at(&self, path: &str) -> (Value, Option<String>) {
        let path = relative(&self.container, &[], path);
        let Some(paths) = &self.paths else {
            return (Value::Null, None);
        };
        if !paths.fields.contains(&path) || self.items.contains_key(&path) {
            return (Value::Null, None);
        }

        let value = if paths.withheld.contains(&path) {
            Value::Null
        } else {
            match self.state.get(&path) {
                Value::Array(_) | Value::Object(_) => Value::Null,
                value => value,
            }
        };
        (value, Some(path))
    }

    // Only an actual, visible collection field supplies row keys. Never bind the raw
    // item as a subject: it can include hidden fields and record identity metadata.
    pub(crate) fn entry_items_at(&self, path: &str, limit: usize) -> Vec<String> {
        let path = relative(&self.container, &[], path);
        if !self.items.contains_key(&path)
            || self
                .paths
                .as_ref()
                .is_none_or(|paths| paths.withheld.contains(&path))
        {
            return Vec::new();
        }
        get_path(&self.state.snapshot(), &path).map_or_else(Vec::new, |value| {
            item_keys(value).take(limit.saturating_add(1)).collect()
        })
    }

    /// The value at the state path `path` relative to the component's container as the browser
    /// holds it, for expressions: a field with items holds its item keys in order, and a value
    /// the browser doesn't get, a field's hidden by a fixed value or a closure, is `null`.
    pub(crate) fn browser_value(&self, path: &str) -> Value {
        let path = relative(&self.container, &[], path);

        if let Some(paths) = &self.paths {
            if let Some(selector) = paths.selectors.get(&path) {
                return selector.read(&self.state);
            }
            if paths.withheld.contains(&path) || !paths.fields.contains(&path) {
                return Value::Null;
            }
        }

        let value = self.state.get(&path);

        if self.items.contains_key(&path) {
            return Value::Array(item_keys(&value).map(Value::String).collect());
        }

        value
    }

    /// The same request and state, for the `after_state_updated()` hook of a field whose value
    /// was `old` before the change.
    pub(crate) fn with_old(&self, old: Value) -> Self {
        Self {
            old,
            ..self.clone()
        }
    }

    /// The levels of the state path of the container around the component.
    pub(crate) fn container_levels(&self) -> &[String] {
        &self.container
    }

    /// The state path of the container around the component.
    pub(crate) fn container(&self) -> String {
        self.container.join(".")
    }

    /// The current request.
    #[must_use]
    pub fn request(&self) -> &Request {
        &self.request
    }

    /// The values of the form around the component, which are empty outside a form. They come
    /// from the browser unvalidated, so authorize with [`Context::request`] before querying with
    /// them.
    #[must_use]
    pub fn state(&self) -> &FormState {
        &self.state
    }

    /// The value at the state path `path` relative to the component's container, such as a sibling
    /// field's name, or `null` when the form has none. Each leading `../` leaves one level of the
    /// container, such as a repeater item, and a leading `/` starts from the form. Outside
    /// repeaters and components with a `state_path()`, it reads the same as [`Context::state`],
    /// except that a field can convert its value, as a [`KeyValue`](crate::forms::KeyValue) reads
    /// as an object of its keys to their values.
    ///
    /// ```no_run
    /// use filament::Context;
    /// use filament::forms::TextInput;
    ///
    /// // In a repeater item: the item's quantity, and the discount beside the repeater.
    /// TextInput::new("total")
    ///     .placeholder(|context: Context| async move {
    ///         let quantity = context.get_string("quantity").unwrap_or_default();
    ///         let discount = context.get_string("../../discount").unwrap_or_default();
    ///
    ///         Ok(format!("{quantity} less {discount}"))
    ///     });
    /// ```
    #[must_use]
    pub fn get(&self, path: &str) -> Value {
        let path = relative(&self.container, &[], path);
        let value = self.state.get(&path);

        match &self.converts_for {
            Some(form) => self.memo.callback_state(form, &path, value),
            None => value,
        }
    }

    /// The text value at the state path `path` relative to the component's container, as
    /// [`Context::get`] reads it, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_string(&self, path: &str) -> Option<String> {
        match self.get(path) {
            Value::String(text) if !text.is_empty() => Some(text),
            _ => None,
        }
    }

    /// The upload [scope](crate::Upload::scope_using) in an
    /// [`Upload::resolve_existing_using`](crate::Upload::resolve_existing_using) callback.
    /// Elsewhere this is `None`.
    #[must_use]
    pub fn upload_scope(&self) -> Option<&str> {
        self.upload_scope.as_deref()
    }

    pub(crate) fn with_upload_scope(mut self, scope: String) -> Self {
        self.upload_scope = Some(Arc::from(scope));
        self
    }

    /// The resolved state, including any default, in an [`Entry`](crate::infolists::Entry)'s
    /// presentation and custom props callbacks. Elsewhere this is `null`.
    #[must_use]
    pub fn entry_state(&self) -> &Value {
        self.entry_state.as_deref().unwrap_or(&Value::Null)
    }

    /// The raw value in a text column's presentation callbacks. For a list, settings of the
    /// whole cell, such as `badge()` and `description()`, receive the list, while `color()`,
    /// `icon()`, `tooltip()`, affixes and `format_state_using()` receive each item.
    /// An icon column's callbacks receive each item, except `wrap()` and
    /// `list_with_line_breaks()`, which receive the whole list. A color column's
    /// `tooltip()` and copy settings receive each color. An image column's alt text, tooltip,
    /// default image, storage and HTML attribute callbacks receive each image's path, its
    /// placeholder and empty tooltip `null`, and its other callbacks the list of paths.
    /// An editable column's `disabled()`, `authorize()`, tooltip and HTML attribute callbacks
    /// receive its current displayed state, not the submitted value.
    /// Elsewhere this is `null`.
    #[must_use]
    pub fn column_state(&self) -> &Value {
        self.column_state.as_deref().unwrap_or(&Value::Null)
    }

    /// The row in a text, icon, color or image column's callbacks and a column's
    /// [`placeholder()`](crate::tables::Column::placeholder) callback. Like a
    /// [`ColumnState`](crate::tables::ColumnState) calculation, it holds the table's column
    /// values and the fields the column [`requires()`](crate::tables::Column::requires).
    /// Elsewhere this is `None`.
    #[must_use]
    pub fn column_record(&self) -> Option<&crate::resources::Record<String>> {
        self.column_record.as_deref()
    }

    /// The key of the table whose columns are being resolved.
    #[must_use]
    pub fn table_key(&self) -> Option<&str> {
        self.columns_layout?;
        self.component_key.as_deref()
    }

    /// Whether the current table groups columns in an explicit row layout.
    #[must_use]
    pub fn has_columns_layout(&self) -> bool {
        self.columns_layout.unwrap_or(false)
    }

    /// The current table layout component's position and its parent record's position.
    #[must_use]
    pub fn row_loop(&self) -> Option<&RowLoop> {
        self.layout_row.as_ref()?.position.as_deref()
    }

    /// Sets the value at the state path `path` relative to the component's container, as
    /// [`Context::get`] reads it.
    pub fn set(&self, path: &str, value: impl Into<Value>) {
        let path = relative(&self.container, &[], path);
        let value = value.into();
        let value = match &self.converts_for {
            Some(form) => self.memo.written_state(form, &path, value),
            None => value,
        };

        self.state.set(path, value);
    }

    /// In an `after_state_updated()` hook, the field's value before the change: the value the
    /// server last saw, or `null` when the browser didn't send one. Elsewhere it's `null`. Like
    /// the state, it comes from the browser, so use it to compare values, such as to keep a slug
    /// the user edited, and not to authorize anything.
    ///
    /// ```no_run
    /// use filament::Context;
    /// use filament::forms::TextInput;
    ///
    /// TextInput::new("title")
    ///     .after_state_updated(|context: Context| async move {
    ///         let slug = |title: &str| title.to_lowercase().replace(' ', "-");
    ///         let state = context.state();
    ///         let old_title = context.old().as_str().unwrap_or_default();
    ///
    ///         // Preserve a slug the user has edited.
    ///         if state.get_string("slug").unwrap_or_default() == slug(old_title) {
    ///             state.set("slug", slug(&state.get_string("title").unwrap_or_default()));
    ///         }
    ///
    ///         Ok(())
    ///     });
    /// ```
    #[must_use]
    pub fn old(&self) -> &Value {
        &self.old
    }
}
