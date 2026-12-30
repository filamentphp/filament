#[cfg(feature = "s3")]
mod multipart;

use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::future::ready;
use std::io::Read;
use std::slice;
use std::sync::Arc;
use std::time::Duration;

use laravel::config::filesystems::{DiskConfig, Filesystems, Promotion};
use laravel::http::middleware::Throttle;
use laravel::http::{
    HeaderValue, IntoResponse, Json, Middleware, Next, Request, Response, UploadedFile, header,
};
use laravel::storage::{self, ByteStream, Bytes, ReadFile};
use laravel::stream::{self, StreamExt, TryStreamExt};
use laravel::time::Timestamp;
use laravel::validation::{Rule, Rules, Validate, ValidatesRequest};
use laravel::{OrAbort, crypt, str};
use laravel_http::http::identity::Identify;
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use crate::forms::CallbackFuture;
use crate::panel::{
    MAX_ADDRESS_BYTES, MAX_METHOD_BODY, Settings, limit_body, limit_multipart_text,
};
use crate::props::Prop;
use crate::schemas::{Component, Inner};
use crate::{Context, Page};

const TEMPORARY_DIRECTORY: &str = "filament-uploads";
const STAGING_LIFETIME: Duration = Duration::from_secs(300);
const MAX_PARTS: u16 = 1000;
const MAX_PUT_BYTES: u64 = 5 * 1024 * 1024 * 1024;
const SIGNATURE_BYTES: usize = 8192;
pub(crate) const FORM_OVERHEAD: usize = 64 * 1024;

type Scope = Arc<dyn Fn(Context) -> CallbackFuture<Option<String>> + Send + Sync>;
type Accept = Arc<dyn Fn(Context, Bytes, String) -> CallbackFuture<bool> + Send + Sync>;
type Resolver = Arc<dyn Fn(Context, String) -> CallbackFuture<Option<String>> + Send + Sync>;
pub(crate) type FileName = Arc<dyn Fn(Context, UploadFile) -> CallbackFuture<String> + Send + Sync>;
pub(crate) type Url =
    Arc<dyn Fn(Context, UploadFile) -> CallbackFuture<Option<String>> + Send + Sync>;

#[derive(Clone)]
pub(crate) struct SaveFile(Arc<dyn Fn(Context, String) -> CallbackFuture<String> + Send + Sync>);

impl SaveFile {
    pub(crate) fn new<F, Fut>(save: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        Self(Arc::new(move |context, reference| {
            Box::pin(save(context, reference))
        }))
    }

    pub(crate) async fn save(&self, context: &Context, reference: &str) -> laravel::Result<String> {
        let id = (self.0)(context.for_upload(), reference.to_owned()).await?;
        if id.trim().is_empty() || id.starts_with("tmp:") || id.starts_with("stage:") {
            return Err(laravel::Error::msg(
                "upload storage callback must return a durable file ID",
            ));
        }
        Ok(id)
    }
}

impl fmt::Debug for SaveFile {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("SaveFile")
    }
}

/// A reusable component upload policy. Without [`Self::scope_using`], it authorizes signed-in
/// users and denies guests. Accepts JPEG and PNG files up to 12 MB by default.
#[derive(Clone)]
pub struct Upload {
    pub(crate) name: String,
    scope: Option<Scope>,
    pub(crate) min_size: Option<u64>,
    pub(crate) max_size: u64,
    chunk_size: Option<u64>,
    pub(crate) accepted_file_types: Vec<String>,
    pub(crate) csv_rules: Option<Vec<Prop<Vec<Rule>>>>,
    accept: Option<Accept>,
    temporary_disk: String,
    direct: bool,
    rate_limit: u32,
    metadata_rate_limit: u32,
    expires_after: Duration,
    pub(crate) disk: Prop<String>,
    pub(crate) directory: Prop<String>,
    pub(crate) file_name: Option<FileName>,
    resolve_existing: Option<Resolver>,
    pub(crate) attachments: bool,
    preview_url: Option<Url>,
    pub(crate) open_url: Option<Url>,
    thumbnail_url: Option<Url>,
    pub(crate) download_url: Option<Url>,
}

impl Upload {
    /// Names a policy for temporary storage, references and per-panel rate limits.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            scope: None,
            min_size: None,
            max_size: 12 * 1024,
            chunk_size: None,
            accepted_file_types: vec!["image/jpeg".to_owned(), "image/png".to_owned()],
            csv_rules: None,
            accept: None,
            temporary_disk: "local".to_owned(),
            direct: false,
            rate_limit: 60,
            metadata_rate_limit: 60,
            expires_after: Duration::from_secs(3600),
            disk: "local".into(),
            directory: "".into(),
            file_name: None,
            resolve_existing: None,
            attachments: false,
            preview_url: None,
            open_url: None,
            thumbnail_url: None,
            download_url: None,
        }
    }

    /// Authorizes each operation. Check that the field is still editable for this user,
    /// record and row. Return their stable scope, or `None` to deny. Never trust browser state.
    /// Without it, signed-in users each get their own scope and guests are denied.
    #[must_use]
    pub fn scope_using<F, Fut>(mut self, scope: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.scope = Some(Arc::new(move |context| Box::pin(scope(context))));
        self
    }

    /// Sets the minimum size of uploaded and resolved files in kilobytes. Without one, any
    /// nonempty file is accepted.
    #[must_use]
    pub fn min_size(mut self, kilobytes: u64) -> Self {
        self.min_size = Some(kilobytes);
        self
    }

    /// Sets the size limit of uploaded and resolved files in kilobytes, 12,288 (12 MB) by
    /// default. Explicit reads and `accept_using()` buffer up to this limit. Direct uploads over
    /// 5 GiB require `chunk_size()`.
    #[must_use]
    pub fn max_size(mut self, kilobytes: u64) -> Self {
        self.max_size = kilobytes;
        self
    }

    /// Enables direct S3 multipart transfers above this size in kilobytes. Requires Filament's
    /// `s3` feature, `direct(true)` and a private S3 temporary disk. Choose 5,120 to 5,242,880
    /// below `max_size()` and allow at most 1,000 parts. Without one, files transfer whole.
    #[must_use]
    pub fn chunk_size(mut self, kilobytes: u64) -> Self {
        self.chunk_size = Some(kilobytes);
        self
    }

    /// Replaces the exact MIME types to accept, detected from file signatures.
    ///
    /// # Panics
    ///
    /// Panics for an empty list.
    #[must_use]
    pub fn accepted_file_types(
        mut self,
        types: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.accepted_file_types = types.into_iter().map(Into::into).collect();
        assert!(
            !self.accepted_file_types.is_empty(),
            "accepted_file_types() needs at least one MIME type"
        );
        if self.attachments {
            return self.for_attachments();
        }
        self
    }

    /// Checks the bytes and detected MIME type after the size and type checks, on receipt and
    /// every read. Return `false` to reject the file. The context belongs to the component.
    #[must_use]
    pub fn accept_using<F, Fut>(mut self, accept: F) -> Self
    where
        F: Fn(Context, Bytes, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.accept = Some(Arc::new(move |context, bytes, mime_type| {
            Box::pin(accept(context, bytes, mime_type))
        }));
        self
    }

    /// Sets the private local or S3 disk used until submission, `local` by default. Enable
    /// Laravel's `s3` feature and enforce a private bucket policy for S3.
    #[must_use]
    pub fn temporary_disk(mut self, disk: impl Into<String>) -> Self {
        self.temporary_disk = disk.into();
        self
    }

    /// Allows signed PUTs to private S3 in addition to whole-file uploads through the panel.
    /// Off by default. The bucket may accept more than `max_size()` before Filament checks it.
    #[must_use]
    pub fn direct(mut self, direct: bool) -> Self {
        self.direct = direct;
        self
    }

    /// Limits whole-file intake, completion and abort requests per client per minute, 60 by
    /// default. Starting transfers and signing PUTs share a separate budget of the same size.
    #[must_use]
    pub fn rate_limit(mut self, requests: u32) -> Self {
        self.rate_limit = requests;
        self
    }

    /// Limits metadata requests per client per minute, 60 by default.
    #[must_use]
    pub fn metadata_rate_limit(mut self, requests: u32) -> Self {
        self.metadata_rate_limit = requests;
        self
    }

    /// Sets how long a temporary reference works, one hour by default. Schedule cleanup of
    /// expired files separately, including after successful submissions.
    #[must_use]
    pub fn expires_after(mut self, duration: Duration) -> Self {
        self.expires_after = duration;
        self
    }

    /// Sets the disk for permanent files, including existing references. The disk determines
    /// visibility. Defaults to `local`. Use a fixed name or a closure, not an expression.
    #[must_use]
    pub fn disk(mut self, disk: impl Into<Prop<String>>) -> Self {
        self.disk = disk.into();
        self
    }

    /// Sets the directory for new permanent files, the disk's root by default. Use a fixed
    /// path or a closure, not an expression.
    #[must_use]
    pub fn directory(mut self, directory: impl Into<Prop<String>>) -> Self {
        self.directory = directory.into();
        self
    }

    /// Replaces the random name of new permanent copies. Return 1–128 ASCII letters, digits,
    /// hyphens or underscores starting with a letter or digit. Filament adds the detected
    /// extension. Choose unique names: the destination check and write aren't atomic.
    #[must_use]
    pub fn get_uploaded_file_name_for_storage_using<F, Fut>(mut self, name: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.file_name = Some(file_name(name));
        self
    }

    /// Denies existing files by default. Return a trusted disk-relative path only if the current
    /// user may use this file, or `None`. Never return the input as a path. The callback can
    /// read the upload [scope](Self::scope_using) with [`Context::upload_scope`].
    #[must_use]
    pub fn resolve_existing_using<F, Fut>(mut self, resolve: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.resolve_existing = Some(Arc::new(move |context, reference| {
            Box::pin(resolve(context, reference))
        }));
        self
    }

    /// Supplies the full-size URL for previewing, opening and editing an authorized file.
    /// Return `None` to omit it.
    #[must_use]
    pub fn preview_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.preview_url = Some(link(url));
        self
    }

    /// Supplies a separate link for opening an authorized file. The browser falls back to
    /// [`Self::preview_url_using`] without one.
    #[must_use]
    pub fn get_openable_file_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.open_url = Some(link(url));
        self
    }

    /// Supplies an authorized file's display-only thumbnail. Return `None` to let the browser
    /// display the full-size [`Self::preview_url_using`] image instead.
    #[must_use]
    pub fn thumbnail_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.thumbnail_url = Some(link(url));
        self
    }

    /// Supplies a download URL for an authorized file, or `None` to omit it.
    #[must_use]
    pub fn get_downloadable_file_url_using<F, Fut>(mut self, url: F) -> Self
    where
        F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.download_url = Some(link(url));
        self
    }

    /// The minimum size of one upload or existing file in kilobytes, or `None` for any
    /// nonempty file.
    #[must_use]
    pub fn size_minimum(&self) -> Option<u64> {
        self.min_size
    }

    /// The maximum size of one upload or existing file in kilobytes.
    #[must_use]
    pub fn size_limit(&self) -> u64 {
        self.max_size
    }

    /// The browser's part size in kilobytes, or `None` for whole-file transfers only.
    #[must_use]
    pub fn chunk_size_kilobytes(&self) -> Option<u64> {
        self.chunk_size
    }

    /// The exact content types accepted by this policy.
    #[must_use]
    pub fn file_types(&self) -> &[String] {
        &self.accepted_file_types
    }

    /// Whether the browser can upload directly to S3.
    #[must_use]
    pub fn is_direct(&self) -> bool {
        self.direct
    }

    pub(crate) fn min_bytes(&self) -> u64 {
        self.min_size
            .map_or(1, |kilobytes| kilobytes.saturating_mul(1024))
    }

    pub(crate) fn max_bytes(&self) -> u64 {
        self.max_size.saturating_mul(1024)
    }

    #[cfg(feature = "s3")]
    pub(crate) fn chunk_bytes(&self) -> Option<u64> {
        self.chunk_size
            .map(|kilobytes| kilobytes.saturating_mul(1024))
    }

    pub(crate) fn problems(&self, filesystems: &Filesystems) -> Vec<&'static str> {
        let mut problems = Vec::new();
        if !simple_name(&self.name) {
            problems.push("use a simple upload name with letters, digits, hyphens or underscores");
        }
        let max_bytes = usize::try_from(self.max_bytes()).unwrap_or(usize::MAX);
        if self.max_size == 0 || max_bytes.checked_add(FORM_OVERHEAD).is_none() {
            problems.push("set a positive max_size() with room for multipart headers");
        }
        if self
            .min_size
            .is_some_and(|minimum| minimum == 0 || minimum > self.max_size)
        {
            problems.push("min_size() must be positive and must not exceed max_size()");
        }
        if let Some(chunk) = self.chunk_size {
            if !self.direct || !cfg!(feature = "s3") {
                problems.push("chunk_size() needs direct(true) and Filament's s3 feature");
            }
            if !(5 * 1024..=MAX_PUT_BYTES / 1024).contains(&chunk)
                || chunk >= self.max_size
                || self.max_size.div_ceil(chunk) > u64::from(MAX_PARTS)
            {
                problems.push("chunk_size() must be between 5120 and 5242880 kilobytes, less than max_size() and allow at most 1000 parts");
            }
        } else if self.direct && self.max_bytes() > MAX_PUT_BYTES {
            problems.push("direct() uploads above 5 GiB require chunk_size()");
        }
        if self.csv_rules.is_none()
            && (self.accepted_file_types.is_empty()
                || !self
                    .accepted_file_types
                    .iter()
                    .all(|mime| infer::is_mime_supported(mime)))
        {
            problems.push("set accepted_file_types() to explicit, detectable MIME types");
        }
        if self.expires_after.as_secs() == 0 {
            problems.push("expires_after() needs at least one second");
        }
        if self.rate_limit == 0 {
            problems.push("rate_limit() must be positive");
        }
        if self.metadata_rate_limit == 0 {
            problems.push("metadata_rate_limit() must be positive");
        }
        match filesystems.disks.get(&self.temporary_disk) {
            Some(DiskConfig::S3(disk))
                if !disk.bucket.trim().is_empty() && disk.public_url.is_none() => {}
            _ if self.direct => problems.push("direct() needs a private S3 temporary_disk()"),
            Some(DiskConfig::Local(disk)) if !disk.public => {}
            _ => problems.push("temporary_disk() needs a private local or S3 disk"),
        }
        if self.disk.is_expression() || self.directory.is_expression() {
            problems.push("disk() and directory() take fixed values or closures, not expressions");
        }
        if let Some(disk) = self.disk.value()
            && let Some(problem) = Self::disk_problem(filesystems, disk)
        {
            problems.push(problem);
        }
        if self
            .directory
            .value()
            .is_some_and(|path| !valid_directory(path))
        {
            problems.push("directory() needs a safe path outside the temporary directory");
        }
        problems
    }

    /// Restricts the policy to raster images and requires `resolve_existing_using()` for
    /// every permanent ID, even in filled documents. Override `Field::can_upload()` to
    /// control new uploads separately from reads of existing images.
    #[must_use]
    pub fn for_attachments(mut self) -> Self {
        self.attachments = true;
        self.accepted_file_types.retain(|mime| {
            matches!(
                mime.as_str(),
                "image/avif"
                    | "image/bmp"
                    | "image/gif"
                    | "image/jpeg"
                    | "image/png"
                    | "image/webp"
                    | "image/x-icon"
                    | "image/vnd.microsoft.icon"
            )
        });
        self
    }

    pub(crate) async fn attachment_url(
        &self,
        context: &Context,
        reference: &str,
    ) -> laravel::Result<Option<String>> {
        if !self.attachments || self.preview_url.is_none() || reference.starts_with("tmp:") {
            return Ok(None);
        }
        if let Some(problem) = self.problems(&laravel::config().filesystems).first() {
            return Err(laravel::Error::msg(*problem));
        }
        // Saved documents have no upload target. Only resolve permanent IDs through the policy.
        let request = UploadRequest {
            context,
            upload: self,
            key: "",
        };
        let file = request.inspect(reference).await?;
        request.link(self.preview_url.as_ref(), &file).await
    }

    fn disk_problem(filesystems: &Filesystems, disk: &str) -> Option<&'static str> {
        if !filesystems.disks.contains_key(disk) {
            Some("disk() needs a configured disk")
        } else if promotes_on_read(filesystems, disk) {
            Some("existing files need without_promotion() on every read-through disk")
        } else {
            None
        }
    }
}

impl fmt::Debug for Upload {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Upload")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

pub(crate) fn file_name<F, Fut>(name: F) -> FileName
where
    F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<String>> + Send + 'static,
{
    Arc::new(move |context, file| Box::pin(name(context, file)))
}

pub(crate) fn link<F, Fut>(url: F) -> Url
where
    F: Fn(Context, UploadFile) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
{
    Arc::new(move |context, file| Box::pin(url(context, file)))
}

enum Operation {
    Receive(UploadedFile),
    Metadata,
    Sign,
    Finish,
    #[cfg(feature = "s3")]
    Multipart(multipart::Operation),
}

pub(crate) struct UploadThrottle {
    pub(crate) panel: Arc<Settings>,
    pub(crate) page: Arc<Page>,
}

impl UploadThrottle {
    fn action(request: &Request) -> laravel::Result<String> {
        if request.header("x-inertia").is_some() {
            return Err(laravel::abort(400));
        }
        let mut actions = request.headers().get_all("x-filament-upload").iter();
        let action = actions
            .next()
            .and_then(|value| value.to_str().ok())
            .or_abort(404)?
            .to_owned();
        if actions.next().is_some() {
            return Err(laravel::abort(422));
        }
        let expected = match action.as_str() {
            "upload" => "multipart/form-data",
            "metadata" | "sign" | "finish" => "application/json",
            #[cfg(feature = "s3")]
            "start" | "sign-part" | "complete" | "abort" => "application/json",
            _ => return Err(laravel::abort(404)),
        };
        let media_type = request
            .header("content-type")
            .and_then(|value| value.split(';').next())
            .unwrap_or_default()
            .trim()
            .to_ascii_lowercase();
        if media_type != expected {
            return Err(laravel::abort(415));
        }
        Ok(action)
    }
}

impl Middleware for UploadThrottle {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        if !request.headers().contains_key("x-filament-upload") {
            return Ok(next.run(request).await);
        }
        let action = Self::action(&request)?;
        request.load_input().await.map_err(|error| {
            if error.status() == 400 && !matches!(action.as_str(), "metadata" | "upload") {
                laravel::abort(422)
            } else {
                error
            }
        })?;
        let (operation, mut body) = Operation::parse(&action, &mut request).await?;
        limit_body(&body)?;
        let state = match body.remove("state") {
            None => Map::new(),
            Some(Value::Object(state)) => state,
            _ => return Err(laravel::abort(422)),
        };
        if serde_json::to_vec(&body)?.len() > FORM_OVERHEAD {
            return Err(laravel::abort(413));
        }
        let component = body
            .get("component")
            .and_then(Value::as_str)
            .filter(|key| !key.trim().is_empty() && key.len() <= MAX_ADDRESS_BYTES)
            .or_abort(422)?;
        let form = match body.get("form") {
            None | Some(Value::Null) => None,
            Some(Value::String(key)) => Some(key.as_str()),
            _ => return Err(laravel::abort(422)),
        };

        // Laravel's throttle needs the owned request. Share the already loaded input with
        // the component callbacks without consuming the stream or resolving the tree twice.
        let loaded = request.into_http().map(|_| Bytes::new());
        let context = Context::for_page(
            Request::from_http(loaded.clone().map(Into::into)),
            Arc::clone(&self.panel),
            &self.page,
        )
        .await?;
        let context = self
            .page
            .upload_context(
                context,
                component,
                form,
                &state,
                !matches!(operation, Operation::Metadata),
            )
            .await?;
        let upload = context.current_upload()?.definition();
        let (bucket, limit) = match &operation {
            Operation::Receive(_) => ("intake", upload.rate_limit),
            Operation::Metadata => ("metadata", upload.metadata_rate_limit),
            Operation::Finish if upload.direct => ("intake", upload.rate_limit),
            Operation::Sign if upload.direct => ("sign", upload.rate_limit),
            #[cfg(feature = "s3")]
            Operation::Multipart(action) if upload.chunk_size.is_some() => {
                (action.bucket(), upload.rate_limit)
            }
            _ => return Err(laravel::abort(404)),
        };
        let throttle = Throttle::per_minute(limit).bucket(format!(
            "filament:uploads:{}:{}:{bucket}",
            self.panel.id, upload.name
        ));
        let mut request = Request::from_http(loaded.map(Into::into));
        if matches!(operation, Operation::Receive(_))
            && let Some(rules) = &upload.csv_rules
            && !rules.is_empty()
        {
            let mut resolved = Vec::new();
            for settings in rules {
                resolved.extend(settings.resolve(&context).await?);
            }
            request.extensions_mut().insert(FileRules(resolved));
            request.validate::<Multipart>().await?;
        }
        request.extensions_mut().insert(Arc::new(PendingUpload {
            context,
            operation,
            input: Value::Object(body),
        }));
        throttle.handle(request, next).await
    }
}

impl Operation {
    async fn parse(
        action: &str,
        request: &mut Request,
    ) -> laravel::Result<(Self, Map<String, Value>)> {
        if action == "upload" {
            limit_multipart_text(&request.parse()?)?;
            let input = request
                .validate::<Multipart>()
                .await
                .map_err(|_| laravel::abort(422))?;
            let mut body = Map::new();
            if let Some(state) = input.state {
                // A multipart string doesn't expose its nested values to Laravel's input
                // middleware. Decode just `state` through the same JSON input pipeline,
                // including this request's transforms, exceptions and size limits.
                body.insert(
                    "state".to_owned(),
                    serde_json::from_str(&state).map_err(|_| laravel::abort(422))?,
                );
                #[expect(
                    clippy::default_trait_access,
                    reason = "Laravel doesn't re-export the underlying HTTP request type"
                )]
                let mut json = Request::from_http(Default::default()).into_http();
                json.extensions_mut().clone_from(request.extensions_mut());
                json.headers_mut().insert(
                    header::CONTENT_TYPE,
                    HeaderValue::from_static("application/json"),
                );
                *json.body_mut() = serde_json::to_vec(&body)?.into();
                let mut json = Request::from_http(json);
                json.load_input().await?;
                body = json.parse()?;
            }
            body.insert("component".to_owned(), Value::String(input.component));
            if let Some(key) = input.form {
                body.insert("form".to_owned(), Value::String(key));
            }
            return Ok((Self::Receive(input.file), body));
        }
        let operation = match action {
            "metadata" => Self::Metadata,
            "sign" => Self::Sign,
            "finish" => Self::Finish,
            #[cfg(feature = "s3")]
            _ => Self::Multipart(multipart::Operation::parse(action)?),
            #[cfg(not(feature = "s3"))]
            _ => return Err(laravel::abort(404)),
        };
        // Use method input semantics for the component and state, but never let
        // `TrimStrings` turn a reference or ticket into a different identifier.
        let content = request.content().or_abort(422)?;
        if content.len() > MAX_METHOD_BODY {
            return Err(laravel::abort(413));
        }
        let mut body: Map<String, Value> =
            serde_json::from_slice(content).map_err(|_| laravel::abort(422))?;
        let mut parsed: Map<String, Value> = request.parse()?;
        for key in ["component", "form", "state"] {
            body.remove(key);
            if let Some(value) = parsed.remove(key) {
                body.insert(key.to_owned(), value);
            }
        }
        Ok((operation, body))
    }
}

pub(crate) struct PendingUpload {
    context: Context,
    operation: Operation,
    input: Value,
}

impl PendingUpload {
    pub(crate) async fn handle(&self) -> laravel::Result<Response> {
        let upload = self.context.current_upload()?;
        match &self.operation {
            Operation::Receive(file) => Ok(Json(upload.receive(file).await?).with_status(201)),
            Operation::Metadata => {
                let reference = self.input["reference"].as_str().unwrap_or_default();
                Ok(Json(upload.resolve(reference).await?).with_status(200))
            }
            Operation::Sign => upload.sign(&self.input).await,
            Operation::Finish => Ok(Json(upload.finish(&self.input).await?).with_status(201)),
            #[cfg(feature = "s3")]
            Operation::Multipart(action) => upload.multipart(*action, &self.input).await,
        }
    }
}

impl Context {
    /// Looks up a component by its absolute key in the form being submitted.
    ///
    /// # Errors
    /// Fails when the component is absent, hidden, disabled or has no upload policy.
    pub fn upload(&self, component: &str) -> laravel::Result<UploadRequest<'_>> {
        let target = self
            .form_uploads
            .as_ref()
            .and_then(|uploads| uploads.get(component))
            .or_abort(404)?;
        if target.disabled_outside() {
            return Err(laravel::abort(403));
        }
        target.bound_upload()
    }

    /// The upload bound to this field or editor, for example during field validation.
    ///
    /// # Errors
    /// Fails without a keyed component and a valid policy. During submission the
    /// same visibility and disabled checks apply as for [`Self::upload`].
    pub fn current_upload(&self) -> laravel::Result<UploadRequest<'_>> {
        if self.form_uploads.is_some() {
            let target = self.upload_target.as_deref().or_abort(404)?;
            return self.upload(&target.key);
        }
        self.bound_upload()
    }

    fn bound_upload(&self) -> laravel::Result<UploadRequest<'_>> {
        let UploadTarget { key, component, .. } = self.upload_target.as_deref().or_abort(404)?;
        let upload = component.upload_policy().or_abort(404)?;
        // A schema callback can supply a field and policy not seen at startup.
        if let Inner::Field(field) = &*component.0
            && let Some(problem) = crate::forms::validate_field(&**field)
                .err()
                .into_iter()
                .flatten()
                .next()
        {
            return Err(laravel::Error::msg(problem));
        }
        if let Some(problem) = upload.problems(&laravel::config().filesystems).first() {
            return Err(laravel::Error::msg(*problem));
        }
        Ok(UploadRequest {
            context: self,
            upload,
            key,
        })
    }
}

/// The component an upload belongs to, and where the form fills its field.
#[derive(Debug)]
pub(crate) struct UploadTarget {
    pub(crate) key: String,
    pub(crate) component: Component,
    /// The levels of the field's state path, with `None` for the key of each item around it, or
    /// `None` for a component that isn't a field.
    pub(crate) filled_path: Option<Vec<Option<String>>>,
    /// How many of those levels belong to the field's container.
    pub(crate) container: usize,
}

/// Operations on an upload in the current request, from [`Context::upload`].
#[derive(Debug)]
pub struct UploadRequest<'a> {
    context: &'a Context,
    upload: &'a Upload,
    key: &'a str,
}

impl<'a> UploadRequest<'a> {
    /// The policy attached to this component.
    #[must_use]
    pub fn definition(&self) -> &'a Upload {
        self.upload
    }

    /// Authorizes and checks a temporary or existing reference without copying the file.
    ///
    /// # Errors
    /// Fails when access is denied, the file is unavailable, or a callback fails.
    pub async fn resolve(&self, reference: &str) -> laravel::Result<UploadFile> {
        self.links(self.inspect(reference).await?).await
    }

    /// Reads the authorized, checked bytes and metadata without generating links or writing files.
    ///
    /// # Errors
    /// Fails when access is denied, the file is unavailable, or a callback fails.
    pub async fn read(&self, reference: &str) -> laravel::Result<(UploadFile, Bytes)> {
        let (file, bytes) = self.read_if(reference, |_| true).await?;
        Ok((file, bytes.or_abort(404)?))
    }

    /// Checks a file like [`Self::read`], but buffers its bytes only when `buffer` accepts its
    /// detected MIME type.
    pub(crate) async fn read_if(
        &self,
        reference: &str,
        buffer: impl Fn(&str) -> bool,
    ) -> laravel::Result<(UploadFile, Option<Bytes>)> {
        let (file, mut stream) = self.open(reference, false).await?;
        if !buffer(&file.mime_type) {
            drain(stream).await?;
            return Ok((file, None));
        }
        let first = stream.try_next().await?.or_abort(404)?;
        if first.len() as u64 == file.size {
            drain(stream).await?;
            return Ok((file, Some(first)));
        }
        let mut bytes = first.to_vec();
        while let Some(chunk) = stream.try_next().await? {
            bytes.extend_from_slice(&chunk);
        }
        Ok((file, Some(bytes.into())))
    }

    /// Hands a temporary file to your application for processing without making a permanent copy.
    ///
    /// # Errors
    /// Fails as [`Self::resolve`] does and also rejects existing files.
    pub async fn temporary(&self, reference: &str) -> laravel::Result<UploadFile> {
        self.checked_file(reference, true).await
    }

    /// Checks an existing ID or temporary reference without generating links or copying files.
    /// Mounted forms can check permanent attachment IDs but cannot use temporary uploads.
    ///
    /// # Errors
    /// Fails when access is denied, the file is unavailable, or a callback fails.
    pub async fn inspect(&self, reference: &str) -> laravel::Result<UploadFile> {
        self.checked_file(reference, false).await
    }

    async fn checked_file(
        &self,
        reference: &str,
        temporary_only: bool,
    ) -> laravel::Result<UploadFile> {
        let (file, stream) = self.open(reference, temporary_only).await?;
        drain(stream).await?;
        Ok(file)
    }

    /// Copies a temporary file to a fresh permanent path or returns the authorized existing path.
    /// Neither operation deletes the original.
    ///
    /// # Errors
    /// Fails as [`Self::resolve`] does, or if the copy fails.
    pub async fn store(&self, reference: &str) -> laravel::Result<String> {
        self.persist(reference, Store::Copy).await
    }

    /// Like [`Self::store`], but deletes the authorized temporary source after copying it.
    /// An existing file is never moved or deleted.
    ///
    /// # Errors
    /// Fails as [`Self::store`] does, or if deletion fails after the permanent copy is written.
    pub async fn r#move(&self, reference: &str) -> laravel::Result<String> {
        self.persist(reference, Store::Move).await
    }

    pub(crate) async fn persist(
        &self,
        reference: &str,
        mode: Store<'_>,
    ) -> laravel::Result<String> {
        let (source, stream) = self.open(reference, false).await?;
        if !source.is_temporary() {
            drain(stream).await?;
            return Ok(source.path);
        }

        let context = self.context.for_upload();
        let destination = self.permanent_disk(&context).await?;
        let directory = self
            .storage_setting(&self.upload.directory, &context)
            .await?;
        if !valid_directory(&directory) {
            return Err(storage_failure(laravel::Error::msg(
                "invalid upload directory",
            )));
        }

        let stem = if let Some(name) = &self.upload.file_name {
            let stem = name(self.context.for_upload(), source.clone()).await?;
            if !simple_name(&stem) {
                return Err(laravel::Error::msg(
                    "invalid get_uploaded_file_name_for_storage_using() name",
                ));
            }
            stem
        } else {
            str::random(40)
        };
        let name = format!("{stem}{}", extension(&source.mime_type));
        let path = if directory.is_empty() {
            name
        } else {
            format!("{directory}/{name}")
        };
        // A name at the disk's root must not address the temporary directory.
        if !permanent_path(&path) {
            return Err(laravel::Error::msg(
                "invalid get_uploaded_file_name_for_storage_using() name",
            ));
        }
        let disk = storage::disk(&destination).map_err(storage_failure)?;
        if disk.exists(&path).await.map_err(storage_failure)? {
            return Err(laravel::abort(500));
        }
        // The disk commits only after consuming the same stream that passed signature and size checks.
        disk.write_stream(&path, stream)
            .await
            .map_err(storage_failure)?;
        match mode {
            Store::Copy => {}
            Store::Move => storage::disk(&source.disk)
                .map_err(storage_failure)?
                .delete(&source.path)
                .await
                .map_err(storage_failure)?,
            Store::Stage(moves) => moves.push(UploadMove {
                source: (source.disk, source.path),
                destination: (destination, path.clone()),
            }),
        }
        Ok(path)
    }

    async fn storage_setting(
        &self,
        setting: &Prop<String>,
        context: &Context,
    ) -> laravel::Result<String> {
        if let Some(value) = setting.value() {
            return Ok(value.clone());
        }
        setting.resolve(context).await
    }

    async fn permanent_disk(&self, context: &Context) -> laravel::Result<String> {
        let disk = self.storage_setting(&self.upload.disk, context).await?;
        if self.upload.disk.value().is_none()
            && let Some(problem) = Upload::disk_problem(&laravel::config().filesystems, &disk)
        {
            return Err(storage_failure(laravel::Error::msg(problem)));
        }
        Ok(disk)
    }

    async fn scope(&self) -> laravel::Result<String> {
        let scope = if let Some(authorize) = &self.upload.scope {
            authorize(self.context.for_upload()).await?
        } else {
            // The key names the user's type as well as their ID, so users of different types
            // never share files.
            laravel::container::resolve::<dyn Identify>()
                .await?
                .user_key(self.context.request())
                .await?
                .map(|user| format!("user:{user}"))
        };
        scope.filter(|scope| !scope.trim().is_empty()).or_abort(403)
    }

    fn issue(&self, scope: String, size: u64, expires: Timestamp) -> Temporary {
        Temporary {
            panel: self.context.panel.id.clone(),
            page: self.context.request().path().to_owned(),
            tenant_viewer: self.context.tenant_viewer().map(str::to_owned),
            form: self.context.form_key.as_deref().map(str::to_owned),
            component: self.key.to_owned(),
            policy: self.upload.name.clone(),
            disk: self.upload.temporary_disk.clone(),
            scope,
            expires: expires.as_second(),
            key: str::random(40),
            size,
        }
    }

    fn verify(&self, file: &Temporary, scope: &str) -> laravel::Result<()> {
        if file.scope != scope
            || file.panel != self.context.panel.id
            || file.page != self.context.request().path()
            || file.tenant_viewer.as_deref() != self.context.tenant_viewer()
            || file.form.as_deref() != self.context.form_key.as_deref()
            || file.component != self.key
            || file.policy != self.upload.name
            || file.disk != self.upload.temporary_disk
            || file.expires <= laravel::now().timestamp().as_second()
            || !file.key.split('.').all(simple_name)
        {
            return Err(laravel::abort(404));
        }
        Ok(())
    }

    fn temporary_path(&self, file: &Temporary) -> String {
        format!("{TEMPORARY_DIRECTORY}/{}/{}", self.upload.name, file.key)
    }

    pub(crate) async fn open(
        &self,
        reference: &str,
        temporary_only: bool,
    ) -> laravel::Result<(UploadFile, ByteStream)> {
        let scope = self.scope().await?;
        if reference.trim().is_empty() {
            return Err(laravel::abort(422));
        }

        let (disk, path, size) = if let Some(token) = reference.strip_prefix("tmp:") {
            if self.upload.attachments {
                if self.context.is_mounted() || self.context.disabled_outside() {
                    return Err(laravel::abort(403));
                }
                if let Some(target) = &self.context.upload_target
                    && let Inner::Field(field) = &*target.component.0
                    && !field.can_upload(self.context).await?
                {
                    return Err(laravel::abort(403));
                }
            }
            let file: Temporary = crypt::decrypt(token).map_err(|_| laravel::abort(404))?;
            self.verify(&file, &scope)?;
            (
                self.upload.temporary_disk.clone(),
                self.temporary_path(&file),
                Some(file.size),
            )
        } else {
            if temporary_only || reference.starts_with("stage:") {
                return Err(laravel::abort(404));
            }
            // A filled value is a disk path, unless the field saves files itself and stores
            // their IDs.
            let (context, path) = match self.filled_context(reference).await? {
                Some(filled) if !self.saves_file_ids() => (filled, Some(reference.to_owned())),
                _ => {
                    let resolve = self.upload.resolve_existing.as_ref().or_abort(404)?;
                    let context = self.context.for_upload().with_upload_scope(scope);
                    let path = resolve(context.clone(), reference.to_owned()).await?;
                    (context, path)
                }
            };
            let path = path.filter(|path| permanent_path(path)).or_abort(404)?;
            (self.permanent_disk(&context).await?, path, None)
        };

        let (mime_type, file) = self.checked_stream(&disk, &path, size, 404).await?;
        Ok((
            UploadFile {
                reference: reference.to_owned(),
                disk,
                path,
                mime_type: mime_type.to_owned(),
                size: file.metadata.size,
                preview_url: None,
                open_url: None,
                thumbnail_url: None,
                download_url: None,
            },
            file.stream,
        ))
    }

    /// Whether the form filled the field with the existing file `reference` itself, so it needs
    /// no check, as Classic doesn't check saved files.
    pub(crate) async fn is_filled(&self, reference: &str) -> laravel::Result<bool> {
        Ok(!reference.starts_with("tmp:")
            && !reference.starts_with("stage:")
            && self.filled_context(reference).await?.is_some())
    }

    /// The context of the item the server filled with `reference`, when the browser didn't
    /// supply it alone. Items match in any order, as only this field's own filled values can
    /// move between them.
    async fn filled_context(&self, reference: &str) -> laravel::Result<Option<Context>> {
        // Even a server-filled document can contain IDs supplied by an untrusted author.
        if self.upload.attachments {
            return Ok(None);
        }
        let Some(target) = self.context.upload_target.as_deref() else {
            return Ok(None);
        };
        // Prefer the filled state, so a `disk()` callback reads the server's values.
        if let (Some(filled), Some(levels)) = (&self.context.filled, &target.filled_path) {
            let values = (filled.0)().await?;
            let mut path = Vec::new();
            if filled_at(&values, levels, reference, &mut path) {
                path.truncate(target.container);
                return Ok(Some(self.context.filled_at(values, &path)));
            }
        }

        let is_default = match &*target.component.0 {
            Inner::Field(field) => {
                field.base().fill_using.is_none()
                    && field
                        .base()
                        .default
                        .as_deref()
                        .and_then(Prop::value)
                        .is_some_and(|default| {
                            references(default).any(|filled| filled == reference)
                        })
            }
            _ => false,
        };
        Ok(is_default.then(|| self.context.for_upload()))
    }

    fn saves_file_ids(&self) -> bool {
        self.context
            .upload_target
            .as_deref()
            .is_some_and(|target| match &*target.component.0 {
                Inner::Field(field) => field.base().saves_file_ids,
                _ => false,
            })
    }

    // Callers must consume the stream to EOF: metadata alone doesn't prove the byte count.
    async fn checked_stream(
        &self,
        disk: &str,
        path: &str,
        expected: Option<u64>,
        rejection: u16,
    ) -> laravel::Result<(&'static str, ReadFile)> {
        let mut file = storage::disk(disk)
            .map_err(storage_failure)?
            .read_stream(path)
            .await
            .map_err(|error| {
                if error.is::<storage::NotFound>() {
                    laravel::abort(404)
                } else {
                    storage_failure(error)
                }
            })?;
        let size = file.metadata.size;
        if size < self.upload.min_bytes()
            || size > self.upload.max_bytes()
            || expected.is_some_and(|expected| expected != size)
        {
            return Err(laravel::abort(rejection));
        }

        let mut input = file.stream;
        let mut checked: ByteStream = Box::pin(stream::try_stream! {
            let mut remaining = size;
            while let Some(bytes) = input.try_next().await.map_err(storage_failure)? {
                remaining = remaining.checked_sub(bytes.len() as u64).or_abort(rejection)?;
                yield bytes;
            }
            if remaining != 0 {
                Err(laravel::abort(rejection))?;
            }
        });
        let mut prefix = Vec::new();
        while let Some(chunk) = checked.try_next().await? {
            prefix.extend_from_slice(&chunk);
            if self.upload.accept.is_none() && prefix.len() >= SIGNATURE_BYTES {
                break;
            }
        }
        let prefix = Bytes::from(prefix);
        let mime_type = if self.upload.accept.is_some() {
            self.checked_mime_type(&prefix, rejection).await?
        } else {
            self.signature(&prefix, rejection)?
        };
        file.stream = Box::pin(stream::iter([Ok(prefix)]).chain(checked));
        Ok((mime_type, file))
    }

    fn accepts(&self, mime_type: &str) -> bool {
        self.upload
            .accepted_file_types
            .iter()
            .any(|accepted| accepted == mime_type)
    }

    fn signature(&self, bytes: &[u8], rejection: u16) -> laravel::Result<&'static str> {
        // Use the same signature window as Laravel's `UploadedFile`, never the disk's extension.
        let prefix = &bytes[..bytes.len().min(SIGNATURE_BYTES)];
        if self.upload.csv_rules.is_some() {
            // CSV has no magic number. The importer checks every UTF-8 record before dispatch.
            let text = std::str::from_utf8(prefix)
                .err()
                .is_none_or(|error| error.error_len().is_none());
            return (text && !prefix.contains(&0) && infer::get(prefix).is_none())
                .then_some("text/csv")
                .or_abort(rejection);
        }
        infer::get(prefix)
            .map(|kind| kind.mime_type())
            .filter(|mime| self.accepts(mime))
            .or_abort(rejection)
    }

    async fn checked_mime_type(
        &self,
        bytes: &Bytes,
        rejection: u16,
    ) -> laravel::Result<&'static str> {
        if (bytes.len() as u64) < self.upload.min_bytes() {
            return Err(laravel::abort(rejection));
        }
        let mime_type = self.signature(bytes, rejection)?;
        if let Some(accept) = &self.upload.accept
            && !accept(
                self.context.for_upload(),
                bytes.clone(),
                mime_type.to_owned(),
            )
            .await?
        {
            return Err(laravel::abort(rejection));
        }
        Ok(mime_type)
    }

    async fn receive(&self, file: &UploadedFile) -> laravel::Result<UploadFile> {
        if file.size() > self.upload.max_bytes().saturating_add(FORM_OVERHEAD as u64) {
            return Err(laravel::abort(413));
        }
        let scope = self.scope().await?;
        if file.size() < self.upload.min_bytes() || file.size() > self.upload.max_bytes() {
            return Err(laravel::abort(422));
        }
        let mime_type = if self.upload.csv_rules.is_some() {
            let mut prefix = Vec::new();
            std::fs::File::open(file.path())?
                .take(SIGNATURE_BYTES as u64)
                .read_to_end(&mut prefix)?;
            self.signature(&prefix, 422)?
        } else {
            file.content_type()
                .filter(|mime| self.accepts(mime))
                .or_abort(422)?
        };
        if let Some(accept) = &self.upload.accept {
            let bytes = file.bytes().await.map_err(|_| laravel::abort(500))?;
            if !accept(
                self.context.for_upload(),
                bytes.into(),
                mime_type.to_owned(),
            )
            .await?
            {
                return Err(laravel::abort(422));
            }
        }

        let source = self.new_temporary(scope, file.size(), mime_type)?;
        file.store_as("", &source.path)
            .disk(&source.disk)
            .await
            .map_err(storage_failure)?;
        self.links(source).await
    }

    fn new_temporary(
        &self,
        scope: String,
        size: u64,
        mime_type: &str,
    ) -> laravel::Result<UploadFile> {
        let expires = laravel::now()
            .checked_add(self.upload.expires_after)
            .map_err(|_| laravel::abort(500))?;
        let mut temporary = self.issue(scope, size, expires.timestamp());
        temporary.key.push_str(extension(mime_type));
        self.temporary_file(&temporary, mime_type)
    }

    fn temporary_file(
        &self,
        temporary: &Temporary,
        mime_type: &str,
    ) -> laravel::Result<UploadFile> {
        let token = crypt::encrypt(temporary).map_err(storage_failure)?;
        Ok(UploadFile {
            reference: format!("tmp:{token}"),
            disk: self.upload.temporary_disk.clone(),
            path: self.temporary_path(temporary),
            size: temporary.size,
            mime_type: mime_type.to_owned(),
            preview_url: None,
            open_url: None,
            thumbnail_url: None,
            download_url: None,
        })
    }

    fn checked_size(&self, size: u64) -> laravel::Result<u64> {
        if size < self.upload.min_bytes() {
            return Err(laravel::abort(422));
        }
        if size > self.upload.max_bytes() {
            return Err(laravel::abort(413));
        }
        Ok(size)
    }

    async fn sign(&self, input: &Value) -> laravel::Result<Response> {
        let scope = self.scope().await?;
        let size = self.checked_size(input["size"].as_u64().or_abort(422)?)?;
        if size > MAX_PUT_BYTES {
            return Err(laravel::abort(413));
        }
        let expires = laravel::now()
            .checked_add(STAGING_LIFETIME)
            .map_err(|_| laravel::abort(500))?;
        let ticket = Ticket {
            staging: self.issue(scope, size, expires.timestamp()),
            transfer: (),
        };
        let signed = storage::disk(&self.upload.temporary_disk)
            .map_err(storage_failure)?
            .temporary_upload_url(&ticket.path(), expires)
            .await
            .map_err(storage_failure)?;
        let mut headers = BTreeMap::new();
        for (name, value) in &signed.headers {
            if name != header::HOST && name != header::CONTENT_LENGTH {
                headers.insert(
                    name.as_str(),
                    value.to_str().map_err(|_| laravel::abort(500))?,
                );
            }
        }
        Ok(
            Json(json!({ "ticket": ticket.token()?, "url": signed.url, "headers": headers }))
                .with_status(200),
        )
    }

    fn verify_ticket<T: DeserializeOwned>(
        &self,
        value: &Value,
        scope: &str,
    ) -> laravel::Result<Ticket<T>> {
        let token = value
            .as_str()
            .filter(|token| !token.trim().is_empty())
            .or_abort(422)?
            .strip_prefix("stage:")
            .or_abort(404)?;
        let ticket: Ticket<T> = crypt::decrypt(token).map_err(|_| laravel::abort(404))?;
        self.verify(&ticket.staging, scope)?;
        self.checked_size(ticket.staging.size)?;
        Ok(ticket)
    }

    async fn finish(&self, input: &Value) -> laravel::Result<UploadFile> {
        let scope = self.scope().await?;
        let ticket = self.verify_ticket::<()>(&input["ticket"], &scope)?;
        let disk = storage::disk(&self.upload.temporary_disk).map_err(storage_failure)?;
        let bytes = ticket.read(&ticket.path(), self.upload.max_bytes()).await?;
        let mime_type = self.checked_mime_type(&bytes, 422).await?;

        // A signed PUT may be replayed. Never expose the staging key or re-read it to copy.
        let source = self.new_temporary(scope, bytes.len() as u64, mime_type)?;
        disk.put(&source.path, bytes)
            .await
            .map_err(storage_failure)?;
        self.links(source).await
    }

    async fn links(&self, mut file: UploadFile) -> laravel::Result<UploadFile> {
        file.preview_url = self.link(self.upload.preview_url.as_ref(), &file).await?;
        file.open_url = self.link(self.upload.open_url.as_ref(), &file).await?;
        file.thumbnail_url = self.link(self.upload.thumbnail_url.as_ref(), &file).await?;
        file.download_url = self.link(self.upload.download_url.as_ref(), &file).await?;
        Ok(file)
    }

    async fn link(&self, url: Option<&Url>, file: &UploadFile) -> laravel::Result<Option<String>> {
        let Some(url) = url else {
            return Ok(None);
        };
        // JavaScript's `trim()` removes U+FEFF but keeps U+0085.
        let whitespace = |character: char| {
            character == '\u{feff}' || (character != '\u{85}' && character.is_whitespace())
        };
        Ok(url(self.context.for_upload(), file.clone())
            .await?
            .filter(|url| !url.trim_matches(whitespace).is_empty()))
    }
}

pub(crate) enum Store<'a> {
    Copy,
    Move,
    Stage(&'a mut Vec<UploadMove>),
}

pub(crate) struct UploadMove {
    source: (String, String),
    destination: (String, String),
}

impl UploadMove {
    pub(crate) async fn finish(self, saved: bool) {
        let (disk, path) = if saved { self.source } else { self.destination };
        if let Err(error) = async { storage::disk(&disk)?.delete(&path).await }.await {
            tracing::warn!(%error, "Could not clean up a file upload.");
        }
    }
}

/// Authorized file metadata. The disk and path are server-only and never serialized.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct UploadFile {
    /// The opaque reference, unchanged from the browser on resolution.
    pub reference: String,
    /// The storage disk name.
    #[serde(skip)]
    pub disk: String,
    /// The path relative to that disk's root.
    #[serde(skip)]
    pub path: String,
    /// The signature detected from the file's bytes.
    pub mime_type: String,
    /// The file's size in bytes.
    pub size: u64,
    /// An optional application-provided preview link.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub preview_url: Option<String>,
    /// An optional link for opening the file separately from its preview.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub open_url: Option<String>,
    /// An optional display-only thumbnail link.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub thumbnail_url: Option<String>,
    /// An optional application-provided download link.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub download_url: Option<String>,
}

impl UploadFile {
    /// Whether this is a temporary upload rather than an existing file.
    #[must_use]
    pub fn is_temporary(&self) -> bool {
        self.reference.starts_with("tmp:")
    }
}

#[derive(Deserialize, Validate)]
#[serde(deny_unknown_fields)]
struct Multipart {
    file: UploadedFile,
    component: String,
    form: Option<String>,
    state: Option<String>,
}

#[derive(Clone)]
struct FileRules(Vec<Rule>);

impl ValidatesRequest for Multipart {
    fn authorize(_: &Request) -> impl Future<Output = laravel::Result<bool>> + Send {
        ready(Ok(true))
    }

    fn rules(
        &self,
        request: &Request,
        rules: Rules,
    ) -> impl Future<Output = laravel::Result<Rules>> + Send {
        ready(Ok(match request.extension::<FileRules>() {
            Some(extra) => rules.field("file", extra.0.clone()),
            None => rules,
        }))
    }
}

#[derive(Deserialize, Serialize)]
struct Temporary {
    panel: String,
    page: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    tenant_viewer: Option<String>,
    form: Option<String>,
    component: String,
    policy: String,
    disk: String,
    scope: String,
    expires: i64,
    key: String,
    size: u64,
}

// Nest the grant so a decrypted ticket can never deserialize as a `tmp:` reference.
#[derive(Deserialize, Serialize)]
struct Ticket<T> {
    staging: Temporary,
    transfer: T,
}

impl Ticket<()> {
    fn path(&self) -> String {
        // Keep uninspected bytes separate even for an upload named `staging`.
        format!("{TEMPORARY_DIRECTORY}/staging/single/{}", self.staging.key)
    }
}

impl<T: Serialize> Ticket<T> {
    fn token(&self) -> laravel::Result<String> {
        let token = crypt::encrypt(self).map_err(storage_failure)?;
        Ok(format!("stage:{token}"))
    }

    async fn read(&self, path: &str, limit: u64) -> laravel::Result<Bytes> {
        let bytes = storage::disk(&self.staging.disk)
            .map_err(storage_failure)?
            .get_with_limit(path, limit)
            .await
            .map_err(|error| {
                if error.is::<storage::TooLarge>() {
                    laravel::abort(413)
                } else {
                    laravel::abort(404)
                }
            })?;
        if bytes.len() as u64 != self.staging.size {
            return Err(laravel::abort(422));
        }
        Ok(bytes)
    }
}

/// Whether `values` hold `reference` at the state path `levels`, where `None` matches any item
/// key, collecting the keys of the path it was found at in `path`.
fn filled_at(
    values: &Map<String, Value>,
    levels: &[Option<String>],
    reference: &str,
    path: &mut Vec<String>,
) -> bool {
    let Some((level, rest)) = levels.split_first() else {
        return false;
    };
    for (key, value) in values {
        if level.as_ref().is_some_and(|level| level != key) {
            continue;
        }
        path.push(key.clone());
        let found = match value {
            _ if rest.is_empty() => references(value).any(|filled| filled == reference),
            Value::Object(values) => filled_at(values, rest, reference, path),
            _ => false,
        };
        if found {
            return true;
        }
        path.pop();
    }
    false
}

/// The references in a field's value: a reference, a list of them, or files with names.
fn references(value: &Value) -> impl Iterator<Item = &str> {
    let files = match value {
        Value::Array(files) => files.as_slice(),
        file => slice::from_ref(file),
    };
    files
        .iter()
        .filter_map(|file| file.get("reference").unwrap_or(file).as_str())
}

async fn drain(mut stream: ByteStream) -> laravel::Result<()> {
    while stream.try_next().await?.is_some() {}
    Ok(())
}

fn simple_name(name: &str) -> bool {
    name.as_bytes()
        .first()
        .is_some_and(u8::is_ascii_alphanumeric)
        && name.len() <= 128
        && name
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_'))
}

fn valid_directory(path: &str) -> bool {
    path.is_empty() || (permanent_path(path) && path.split('/').all(simple_name))
}

// Laravel's disks infer the content type from the path, not from the bytes passed to `put()`.
fn extension(mime_type: &str) -> &'static str {
    match mime_type {
        "image/avif" => ".avif",
        "image/bmp" => ".bmp",
        "image/x-icon" | "image/vnd.microsoft.icon" => ".ico",
        "image/png" => ".png",
        "image/jpeg" => ".jpg",
        "image/gif" => ".gif",
        "image/webp" => ".webp",
        "application/pdf" => ".pdf",
        "text/plain" => ".txt",
        _ => "",
    }
}

fn permanent_path(path: &str) -> bool {
    !path.contains(['\\', ':'])
        && !path.chars().any(char::is_control)
        && !path
            .split('/')
            .any(|segment| matches!(segment, "" | "." | ".."))
        && !path
            .split('/')
            .next()
            .is_some_and(|root| root.eq_ignore_ascii_case(TEMPORARY_DIRECTORY))
}

// A read must not publish fallback bytes to the primary before we can even inspect them.
fn promotes_on_read(filesystems: &Filesystems, disk: &str) -> bool {
    let mut pending = vec![disk];
    let mut seen = BTreeSet::new();
    while let Some(name) = pending.pop() {
        if seen.insert(name)
            && let Some(DiskConfig::ReadThrough(disk)) = filesystems.disks.get(name)
        {
            if disk.promotion != Promotion::Disabled {
                return true;
            }
            pending.extend([disk.primary.as_str(), disk.fallback.as_str()]);
        }
    }
    false
}

fn storage_failure(error: laravel::Error) -> laravel::Error {
    laravel::report(error);
    laravel::abort(500)
}
