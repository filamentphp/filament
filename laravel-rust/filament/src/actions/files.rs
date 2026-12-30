use std::fmt;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::axum::extract::OriginalUri;
use laravel::axum::http::uri::PathAndQuery;
use laravel::config::filesystems::{DiskConfig, Filesystems, Promotion};
use laravel::http::{IntoResponse, Request, Response, header};
use laravel::model::Model;
use laravel::queue::{Queueable, job};
use laravel::validation::InvalidInput;
use laravel::{OrAbort, crypt, db, storage, str};
use laravel_core::context::{Context as LaravelContext, Internals};
use laravel_core::html::escape;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use tempfile::NamedTempFile;
use tokio_util::io::ReaderStream;
use url::form_urlencoded;

use super::{Action, ActionReceipts, Pending};
use crate::collaboration::audience::PageSlug;
use crate::forms::CallbackFuture;
use crate::localization;
use crate::notifications::Notification;
use crate::panel::CurrentPanel;
use crate::panel::inspection::InspectedPanels;
use crate::panel::tenancy::Verified;
use crate::schemas::Inner;
use crate::{Context, HtmlString, Page};

#[derive(Serialize, Deserialize)]
pub(super) struct FileLimits {
    pub(super) size: usize,
    pub(super) maximum: Option<usize>,
}

impl FileLimits {
    pub(super) fn new(size: usize, maximum: Option<usize>) -> laravel::Result<Self> {
        if size == 0 || maximum == Some(0) {
            return Err(laravel::Error::msg("row and chunk limits must be positive"));
        }
        Ok(Self { size, maximum })
    }

    pub(super) fn check(&self, rows: usize, field: &str) -> laravel::Result<()> {
        if let Some(maximum) = self.maximum
            && rows > maximum
        {
            return Err(InvalidInput::new()
                .with(
                    field,
                    localization::replace(
                        "filament-actions::files.validation.max_rows",
                        &[("count", maximum.to_string())],
                    ),
                )
                .into());
        }
        Ok(())
    }
}

#[derive(Clone)]
pub(crate) struct FileAction {
    pub(crate) bulk: bool,
    pub(super) resource: String,
    pub(super) name: String,
    pub(super) owner: fn(Context) -> CallbackFuture<(String, String)>,
    pub(super) process: Arc<dyn Fn(Context, Value, Delivery) -> CallbackFuture<()> + Send + Sync>,
}

impl fmt::Debug for FileAction {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_tuple("FileAction")
            .field(&self.name)
            .finish()
    }
}

pub(super) fn owner<A: Authenticatable + Model>(
    context: Context,
) -> CallbackFuture<(String, String)> {
    Box::pin(async move {
        let user = context.request().user::<A>().await?.or_abort(403)?;
        let id =
            super::receipts::key_string(serde_json::to_value(user.auth_id())?).or_abort(403)?;
        Ok((A::META.table.to_owned(), id))
    })
}

#[derive(Serialize, Deserialize)]
struct Origin {
    page: String,
    url: String,
    host: String,
    component: String,
    tenant: Option<String>,
}

impl Origin {
    async fn resolve(
        &self,
        context: &Context,
        page: &Page,
        table: Option<Map<String, Value>>,
    ) -> laravel::Result<(FileAction, Context)> {
        let url = context.request().uri().path_and_query().or_abort(404)?;
        if self.page != page.slug()
            || self.url != url.as_str()
            || self.tenant != Verified::current().map(|tenant| tenant.identity)
        {
            return Err(laravel::abort(404));
        }
        let tree = page.tree(context).await?;
        let index = tree.index_of(&self.component).or_abort(404)?;
        if !tree.usable(index, context, context.state(), true).await? {
            return Err(laravel::abort(404));
        }
        let Inner::Node(node) = &*tree.entries[index].component.as_ref().or_abort(404)?.0 else {
            return Err(laravel::abort(404));
        };
        let file = node
            .action
            .as_ref()
            .and_then(|node| node.file.clone())
            .or_abort(404)?;
        Ok((file, tree.at_method(context, index, table)))
    }
}

pub(super) async fn start(
    context: &Context,
    table: Map<String, Value>,
    payload: Value,
) -> laravel::Result<()> {
    dispatch(context, table, payload, None).await
}

#[derive(Serialize, Deserialize, Clone)]
pub(super) struct Source {
    pub(super) disk: String,
    pub(super) path: String,
}

// A standalone importer can appear under the same action name on different pages.
pub(super) fn import_identity(context: &Context, name: &str) -> laravel::Result<String> {
    let request = context.request();
    let page = &request.extension::<PageSlug>().or_abort(404)?.0;
    let url = request.uri().path_and_query().or_abort(404)?;
    let component = &context.upload_target.as_ref().or_abort(404)?.key;
    super::receipts::digest((name, page, url.as_str(), component))
}

impl Source {
    pub(super) async fn delete(&self) -> laravel::Result<()> {
        validate(&self.disk, &self.path)?;
        storage::disk(&self.disk)?.delete(&self.path).await?;
        Ok(())
    }
}

pub(super) async fn dispatch(
    context: &Context,
    table: Map<String, Value>,
    payload: Value,
    source: Option<&Source>,
) -> laravel::Result<()> {
    let request = context.request();
    // Tenant continuations have already restored the original query. Never replay a
    // transport token or silently drop a parameter that an application scope saw.
    let url = request.uri().path_and_query().or_abort(404)?;
    if form_urlencoded::parse(url.query().unwrap_or_default().as_bytes())
        .any(|(name, _)| matches!(name.as_ref(), "_filament" | "filamentFile"))
    {
        return Err(laravel::abort(404));
    }
    let origin = Origin {
        page: request.extension::<PageSlug>().or_abort(404)?.0.clone(),
        url: url.as_str().to_owned(),
        host: request.host(),
        tenant: Verified::current().map(|tenant| tenant.identity),
        component: if source.is_some() {
            context.upload_target.as_ref().or_abort(404)?.key.clone()
        } else {
            context
                .table
                .as_ref()
                .and_then(|request| request.action.as_deref())
                .or_abort(404)?
                .to_owned()
        },
    };
    Pending::invoke(
        context,
        async {
            let receipt = Action::accept().await?;
            ProcessFile {
                receipt: receipt.id.clone(),
                input: crypt::encrypt((&receipt.id, origin, table, payload))?,
                source: source.map(crypt::encrypt).transpose()?,
            }
            .dispatch()
            .await?;
            Ok(receipt)
        },
        |_, _| {},
    )
    .await
}

#[derive(Queueable)]
struct ProcessFile {
    receipt: String,
    input: String,
    source: Option<String>,
}

impl ProcessFile {
    async fn cleanup(&self) -> laravel::Result<()> {
        if let Some(source) = &self.source {
            let source: Source = crypt::decrypt(source)?;
            source.delete().await?;
        }
        Ok(())
    }
}

#[job(tries = 1)]
impl ProcessFile {
    async fn handle(self) -> laravel::Result<()> {
        let job = LaravelContext::expect("file job");
        let result = job
            // tenantquery:allow fresh: Start a new Laravel work context.
            .fresh()
            .with_locale(job.locale())
            .run_work(async {
                let Some(identity) = ActionReceipts::accepted_identity(&self.receipt).await? else {
                    return Ok(());
                };
                let (id, origin, table, payload): (String, Origin, Map<String, Value>, Value) =
                    crypt::decrypt(&self.input)?;
                if id != self.receipt || identity.target.is_some() {
                    return Err(laravel::abort(403));
                }
                // tenantquery:allow find: Look up a registered panel by its ID, not a model.
                let panel = InspectedPanels::find(identity.panel.as_deref().or_abort(403)?)
                    .await?
                    .or_abort(403)?;
                let settings = Arc::clone(&panel.settings);
                CurrentPanel::restore(Arc::clone(&settings))?;
                let caller = panel.requester(identity.requester_id.clone()).await?;
                let request = settings
                    .file_request(&origin.url, &origin.host, &caller)
                    .await?;
                let tenant = Verified::current().map(|tenant| tenant.identity);
                if super::receipts::tenant_identity(tenant.as_deref())?
                    != (identity.tenant_type, identity.tenant_id)
                {
                    return Err(laravel::abort(403));
                }
                let page = settings
                    .pages
                    .iter()
                    .find(|page| page.slug() == origin.page)
                    .or_abort(404)?;
                let context = Context::for_page(request, Arc::clone(&settings), page).await?;
                let (action, context) = origin
                    .resolve(&context, page, self.source.is_none().then_some(table))
                    .await?;
                let requester = (identity.requester_type, identity.requester_id);
                let expected = if self.source.is_some() {
                    import_identity(&context, &action.name)?
                } else {
                    action.name.clone()
                };
                if (action.owner)(context.clone()).await? != requester
                    || action.resource != identity.resource
                    || expected != identity.action
                {
                    return Err(laravel::abort(403));
                }
                let delivery = Delivery {
                    id,
                    origin,
                    requester,
                    panel: settings.id.clone(),
                    resource: action.resource,
                    action: action.name,
                };
                (action.process)(context, payload, delivery).await
            })
            .await;
        if let Err(error) = result {
            if self.source.is_none() {
                laravel::report(error);
            } else if error.status().is_server_error() {
                laravel::report(laravel::Error::msg(format!(
                    "Import job failed: {}",
                    error.type_name()
                )));
            }
            ActionReceipts::fail(&self.receipt).await?;
        }
        self.cleanup().await
    }

    async fn failed(self, _error: &laravel::Error) {
        if let Err(error) = ActionReceipts::unknown(&self.receipt).await {
            laravel::report(error);
        }
        if let Err(error) = self.cleanup().await {
            laravel::report(error);
        }
    }
}

#[derive(Serialize, Deserialize)]
pub(super) struct Delivery {
    id: String,
    origin: Origin,
    requester: (String, String),
    panel: String,
    resource: String,
    action: String,
}

impl Delivery {
    pub(super) async fn lock(&self) -> laravel::Result<bool> {
        ActionReceipts::lock_accepted(&self.id).await
    }

    pub(super) async fn publish<A: Authenticatable>(
        &self,
        context: &Context,
        user: &A,
        result: FileResult,
    ) -> laravel::Result<()> {
        self.finish(context, user, result, None, std::convert::identity)
            .await
            .map(drop)
    }

    pub(super) async fn finish<A: Authenticatable>(
        &self,
        context: &Context,
        user: &A,
        result: FileResult,
        import: Option<(usize, usize)>,
        modify: impl FnOnce(Notification) -> Notification + Send,
    ) -> laravel::Result<Option<Source>> {
        let mut data = Map::from_iter([("rows".to_owned(), json!(result.rows))]);
        let mut notification = Notification::new().title(result.title.clone());
        let outcome = if let Some((failed, skipped)) = import {
            data.insert("failed".to_owned(), json!(failed));
            data.insert("skipped".to_owned(), json!(skipped));
            if failed == 0 {
                if !ActionReceipts::complete_with_data(&self.id, &data).await? {
                    return Err(laravel::abort(409));
                }
                modify(notification.success().body(result.body))
                    .send_to_database(user, context)
                    .await?;
                return Ok(None);
            }
            if result.rows == 0 {
                notification = notification.danger();
                "failure"
            } else {
                notification = notification.warning();
                "partialSuccess"
            }
        } else {
            notification = notification.success();
            "success"
        };
        validate(&result.disk, &result.name)?;
        let path = format!("filament-files/{}/{}", str::uuid(), result.name);
        let disk = storage::disk(&result.disk)?;
        let file = tokio::fs::File::open(result.file.path()).await?;
        let published = async {
            disk.write_stream(&path, ReaderStream::new(file)).await?;
            db::transaction(async |_| {
                if !ActionReceipts::settle_accepted(&self.id, outcome, &data).await? {
                    if import.is_some() {
                        return Err(laravel::abort(409));
                    }
                    return Ok(false);
                }
                let token = crypt::encrypt((self, &result.disk, &path))?;
                let query = form_urlencoded::Serializer::new(String::new())
                    .append_pair("filamentFile", &token)
                    .finish();
                let url = format!("{}?{query}", context.request().path());
                let label = localization::get(if import.is_some() {
                    "filament-actions::import.notifications.completed.actions.download_failed_rows_csv.label"
                } else {
                    "filament-actions::files.download.label"
                });
                modify(notification.body(HtmlString::new(format!(
                    "{} <a href=\"{}\">{}</a>",
                    escape(&result.body),
                    escape(&url),
                    escape(&label)
                ))))
                .send_to_database(user, context)
                .await?;
                Ok(true)
            })
            .await
        }
        .await;
        if !matches!(published, Ok(true)) {
            disk.delete(&path).await?;
        }
        published.map(|won| {
            won.then_some(Source {
                disk: result.disk,
                path,
            })
        })
    }
}

pub(super) struct FileResult {
    pub(super) file: NamedTempFile,
    pub(super) disk: String,
    pub(super) name: String,
    pub(super) rows: usize,
    pub(super) title: String,
    pub(super) body: String,
}

pub(super) fn validate(disk: &str, name: &str) -> laravel::Result<()> {
    fn private(filesystems: &Filesystems, name: &str, parents: &mut Vec<String>) -> bool {
        if name == "public" || parents.iter().any(|parent| parent == name) {
            return false;
        }
        match filesystems.disks.get(name) {
            Some(DiskConfig::Local(disk)) => !disk.public,
            Some(DiskConfig::S3(disk)) => {
                !disk.bucket.trim().is_empty() && disk.public_url.is_none()
            }
            Some(DiskConfig::ReadThrough(disk)) if disk.promotion == Promotion::Disabled => {
                parents.push(name.to_owned());
                let allowed = private(filesystems, &disk.primary, parents)
                    && private(filesystems, &disk.fallback, parents);
                parents.pop();
                allowed
            }
            _ => false,
        }
    }
    if !private(&laravel::config().filesystems, disk, &mut Vec::new()) {
        return Err(laravel::Error::msg("file actions require a private disk"));
    }
    if name.split('/').any(|part| {
        part.is_empty()
            || part.trim_matches([' ', '.']) != part
            || part.contains(['\\', ':'])
            || part.contains(char::is_control)
    }) {
        return Err(laravel::Error::msg("invalid file name"));
    }
    Ok(())
}

#[derive(Deserialize)]
pub(crate) struct Download(Delivery, String, String);

impl Download {
    pub(crate) fn prepare(mut request: Request) -> laravel::Result<(Request, Option<Self>)> {
        let query = request.uri().query().unwrap_or_default();
        let Some((_, token)) =
            form_urlencoded::parse(query.as_bytes()).find(|(key, _)| key == "filamentFile")
        else {
            return Ok((request, None));
        };
        if query.contains('&') {
            return Err(laravel::abort(404));
        }
        let download: Self = crypt::decrypt(&token).map_err(|_| laravel::abort(404))?;

        // Keep the application query inside the encrypted link and restore it before
        // page authorization, without allowing the token to replace the matched path.
        let mut uri = request.uri().clone().into_parts();
        let url: PathAndQuery = download.0.origin.url.parse()?;
        if url.path() != request.path() {
            return Err(laravel::abort(404));
        }
        uri.path_and_query = Some(url);
        request
            .extensions_mut()
            .insert(OriginalUri(uri.try_into()?));
        Ok((request, Some(download)))
    }

    pub(crate) async fn serve(self, context: &Context, page: &Page) -> laravel::Result<Response> {
        let Self(delivery, disk, path) = self;
        if delivery.panel != context.panel.id {
            return Err(laravel::abort(404));
        }
        let (action, current) = delivery.origin.resolve(context, page, None).await?;
        if action.resource != delivery.resource
            || action.name != delivery.action
            || (action.owner)(current).await? != delivery.requester
        {
            return Err(laravel::abort(404));
        }
        validate(&disk, &path)?;
        Ok(storage::disk(&disk)?
            .download(&path)?
            .into_response()
            .with_header(header::CACHE_CONTROL, "private, no-store"))
    }
}
