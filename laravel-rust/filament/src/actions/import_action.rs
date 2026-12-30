use std::any::type_name;
use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::marker::PhantomData;
use std::sync::{Arc, Mutex};

use csv::StringRecord;
use laravel::auth::Access;
use laravel::model::Model;
use laravel::validation::{InvalidInput, Rule};
use laravel::{OrAbort, db, storage, str};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use tempfile::NamedTempFile;
use tokio_util::io::ReaderStream;

use super::exports::Spreadsheet;
use super::files::{self, Delivery, FileAction, FileLimits, FileResult, Source};
use super::imports::csv::{Csv, invalid, spool};
use super::imports::{ImportColumn, Importer, RowImportFailed, import_row, normalize};
use super::receipts::BoundReceipts;
use super::resource_action::Prebuilt;
use super::{Action, ActionGroupItem, Placement, RegisteredAction};
use crate::forms::{BoxFuture, Field, FieldBase, FileUpload, ResolvedField, Select, SelectOption};
use crate::props::{Prop, Props};
use crate::resources::Resource;
use crate::schemas::{Component, Fieldset, Method, Modal, ModalConfiguration};
use crate::{Color, Context, Heroicon, Schema, Upload, Width, localization};

type Data = Map<String, Value>;
type Resolver<M, A> = Arc<dyn Fn(&Context) -> laravel::Result<Arc<Resource<M, A>>> + Send + Sync>;

#[derive(Clone)]
struct Settings {
    action: Arc<Action>,
    upload: Upload,
    delimiter: Option<Prop<char>>,
    offset: Prop<usize>,
    chunk: Prop<usize>,
    maximum: Prop<Option<usize>>,
    options: Prop<BTreeMap<String, Value>>,
}

/// Imports CSV rows into the importer's model, independently or on a registered resource.
pub struct ImportAction<M: Model, I: Importer<M>> {
    settings: Settings,
    importer: Option<Arc<I>>,
    model: PhantomData<fn() -> M>,
}
impl<M: Model, I: Importer<M>> fmt::Debug for ImportAction<M, I> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ImportAction")
            .field("action", &self.settings.action)
            .finish_non_exhaustive()
    }
}
impl<M: Model, I: Importer<M>> Clone for ImportAction<M, I> {
    fn clone(&self) -> Self {
        Self {
            settings: self.settings.clone(),
            importer: self.importer.clone(),
            model: PhantomData,
        }
    }
}
impl<M: Model, I: Importer<M>> Default for ImportAction<M, I> {
    fn default() -> Self {
        Self::new()
    }
}
macro_rules! setting {
    ($name:ident,$field:ident,$ty:ty,$doc:literal) => {
        #[doc=$doc]
        #[must_use]
        pub fn $name(mut self, value: impl Into<Prop<$ty>>) -> Self {
            Arc::make_mut(&mut self.settings.action);
            self.settings.$field = value.into();
            self
        }
    };
}
impl<M: Model, I: Importer<M>> ImportAction<M, I> {
    /// Creates the `import` action.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("import")
            .label(Prop::translated("filament-actions::import.label"))
            .color(Color::Gray)
            .icon(Heroicon::ArrowUpTray)
            .success_notification_title(Prop::translated(
                "filament-actions::import.notifications.started.title",
            ));
        let mut upload = Upload::new("import").accepted_file_types([
            "text/csv",
            "text/plain",
            "application/csv",
            "application/vnd.ms-excel",
        ]);
        upload.csv_rules = Some(Vec::new());
        Self {
            settings: Settings {
                action: Arc::new(action),
                upload,
                delimiter: None,
                offset: 0usize.into(),
                chunk: 100usize.into(),
                maximum: Prop::fixed(None),
                options: Prop::fixed(BTreeMap::new()),
            },
            importer: None,
            model: PhantomData,
        }
    }
    /// Defines the model, column mappings and row lifecycle.
    #[must_use]
    pub fn importer(mut self, importer: I) -> Self {
        Arc::make_mut(&mut self.settings.action);
        self.importer = Some(Arc::new(importer));
        self
    }
    /// Changes the action key.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.settings.action = Arc::new((*self.settings.action).clone().key(key));
        self
    }
    /// Changes the trigger label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.action = Arc::new((*self.settings.action).clone().label(label));
        self
    }
    /// Adds an authorization requirement, also enforced by the worker.
    #[must_use]
    pub fn authorize(mut self, allowed: impl Into<Prop<bool>>) -> Self {
        self.settings.action = Arc::new((*self.settings.action).clone().authorize(allowed));
        self
    }
    /// Configures the import dialog.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.settings.action = Arc::new((*self.settings.action).clone().modal(modal));
        self
    }
    /// Sets a single-byte delimiter instead of detecting one from the header.
    #[must_use]
    pub fn csv_delimiter(mut self, delimiter: impl Into<Prop<char>>) -> Self {
        Arc::make_mut(&mut self.settings.action);
        self.settings.delimiter = Some(delimiter.into());
        self
    }
    /// Enables delimiter detection again.
    #[must_use]
    pub fn without_csv_delimiter(mut self) -> Self {
        Arc::make_mut(&mut self.settings.action);
        self.settings.delimiter = None;
        self
    }
    /// Removes the row limit.
    #[must_use]
    pub fn without_max_rows(self) -> Self {
        self.max_rows(None)
    }
    /// Adds upload validation rules without replacing the CSV checks.
    #[must_use]
    pub fn file_rules(mut self, rules: impl Into<Prop<Vec<Rule>>>) -> Self {
        Arc::make_mut(&mut self.settings.action);
        self.settings
            .upload
            .csv_rules
            .get_or_insert_default()
            .push(rules.into());
        self
    }
    setting!(
        header_offset,
        offset,
        usize,
        "The number of records before the headings."
    );
    setting!(
        chunk_size,
        chunk,
        usize,
        "The maximum number of data rows to buffer."
    );
    setting!(
        max_rows,
        maximum,
        Option<usize>,
        "Limits the number of rows before dispatch."
    );
    setting!(options,options,BTreeMap<String,Value>,"Trusted options override matching submitted values.");
}

impl<M: Model + Serialize, I: Importer<M>> RegisteredAction<Resource<M, I::User>>
    for ImportAction<M, I>
{
    fn definition(&self) -> Arc<Action> {
        self.settings.action.clone()
    }
    fn placement(&self) -> Option<Placement<Resource<M, I::User>>> {
        let import = self.clone();
        Some(Arc::new(move |resource| import.place(Some(resource))))
    }
}
impl<M: Model + Serialize, I: Importer<M>> From<ImportAction<M, I>> for Action {
    fn from(import: ImportAction<M, I>) -> Self {
        import
            .place(None)
            .expect("configure an importer before using the import action")
    }
}
impl<M: Model + Serialize, I: Importer<M>> From<ImportAction<M, I>> for Component {
    fn from(import: ImportAction<M, I>) -> Self {
        Action::from(import).into()
    }
}
impl<M: Model + Serialize, I: Importer<M>> From<ImportAction<M, I>> for ActionGroupItem {
    fn from(import: ImportAction<M, I>) -> Self {
        Action::from(import).into()
    }
}

#[derive(Serialize, Deserialize)]
struct Input {
    importer: String,
    source: Source,
    delimiter: Option<char>,
    offset: usize,
    count: usize,
    mapping: BTreeMap<String, usize>,
    limits: FileLimits,
    options: Data,
}

impl Input {
    async fn open(&self) -> laravel::Result<Csv> {
        files::validate(&self.source.disk, &self.source.path)?;
        let stream = storage::disk(&self.source.disk)?
            .read_stream(&self.source.path)
            .await?
            .stream;
        Csv::open(&spool(stream).await?, self.delimiter, self.offset)
    }
}

impl<M: Model + Serialize, I: Importer<M>> ImportAction<M, I> {
    fn resolver(
        &self,
        registered: Option<&Resource<M, I::User>>,
    ) -> (Resolver<M, I::User>, String) {
        if let Some(resource) = registered {
            return (
                Arc::new(Prebuilt::resolver(&self.settings.action, resource)),
                resource.slug.clone(),
            );
        }

        // Standalone imports use the same panel ownership and locked-record checks.
        #[expect(
            clippy::disallowed_methods,
            reason = "the importer applies panel ownership to the base model query"
        )]
        let model = Arc::new(
            Resource::<M, I::User>::new(laravel::model::__query::<M>)
                .slug(format!("import:{}", type_name::<M>())),
        );
        let slug = model.slug.clone();
        (Arc::new(move |_| Ok(model.clone())), slug)
    }

    fn place(&self, registered: Option<&Resource<M, I::User>>) -> laravel::Result<Action> {
        let definition = &self.settings.action;
        let importer = self.importer.clone().ok_or_else(|| {
            laravel::Error::msg("configure an importer before using the import action")
        })?;
        let name = definition.name().to_owned();
        let (resolve, slug) = self.resolver(registered);
        let submission = self.clone();
        let owner = resolve.clone();
        let method = Method::write(move |context: Context, data: Data| {
            let submission = submission.clone();
            let owner = owner(&context);
            async move { submission.submit(&context, &*owner?, data).await }
        });
        let action = if let Some(resource) = registered {
            let (mut action, mut defaults) = Prebuilt::bind(
                definition,
                resource,
                method,
                |_, _, _| Box::pin(async { Ok(Access::allow()) }),
                "filament-actions::import.failure_csv.system_error",
            )?;
            defaults.heading = Some(Prop::translated_with(
                "filament-actions::import.modal.heading",
                vec![("label", resource.plural_label())],
            ));
            defaults.primary_submit_for_gray_trigger = true;
            action.prebuilt = Some(Box::new(defaults));
            action
        } else {
            // The mounted page owns this definition, not the shared action registry.
            // Binding it still installs the receipt lifecycle around the handler.
            definition.bind(method, |_| true)
        };
        let owner = resolve.clone();
        let receipts = BoundReceipts::file(move |context| owner(context), name.clone(), true);
        let owner = resolve.clone();
        let worker = self.clone();
        let file = FileAction {
            bulk: false,
            resource: slug,
            name,
            owner: files::owner::<I::User>,
            process: Arc::new(move |context, payload, delivery| {
                let worker = worker.clone();
                let owner = owner(&context);
                Box::pin(async move {
                    worker
                        .process(
                            &context,
                            &*owner?,
                            serde_json::from_value(payload)?,
                            delivery,
                        )
                        .await
                })
            }),
        };
        let form = self.clone();
        let standalone = registered.is_none();
        Ok(action
            .with_upload(self.settings.upload.clone())
            .with_receipts(receipts)
            .file_action(file)
            .modal(move |mut modal: Modal| {
                modal.with_default_width(Width::Large);
                if standalone {
                    modal.with_default_heading(&Prop::from(|_: Context| async {
                        Ok(localization::replace(
                            "filament-actions::import.modal.heading",
                            &[(
                                "label",
                                localization::get(
                                    "filament-tables::table.default_plural_model_label",
                                ),
                            )],
                        ))
                    }));
                }
                modal.with_submit_defaults(
                    Prop::translated("filament-actions::import.modal.actions.import.label"),
                    None,
                );
                modal
            })
            .schema(move |context: Context| {
                let form = form.clone();
                let importer = importer.clone();
                async move { form.form(&context, importer.as_ref()).await }
            }))
    }

    async fn dialect(&self, context: &Context) -> laravel::Result<(Option<char>, usize)> {
        let offset = self.settings.offset.resolve(context).await?;
        // Each nonempty preamble record takes at least two bytes, including its newline.
        if u64::try_from(offset)? >= self.settings.upload.max_bytes() / 2 {
            return Err(laravel::Error::msg(
                "CSV header offset exceeds the upload limit",
            ));
        }
        Ok((
            match &self.settings.delimiter {
                Some(value) => Some(value.resolve(context).await?),
                None => None,
            },
            offset,
        ))
    }
    fn columns(importer: &I) -> laravel::Result<Vec<ImportColumn>> {
        let columns = importer.columns();
        let mut names = HashSet::new();
        if columns.is_empty()
            || columns.iter().any(|column| {
                column.get_name().is_empty()
                    || column.get_name().contains(['.', '/', '*'])
                    || !names.insert(column.get_name())
            })
        {
            return Err(laravel::Error::msg(
                "an importer requires unique field names",
            ));
        }
        Ok(columns)
    }
    async fn form(&self, context: &Context, importer: &I) -> laravel::Result<Schema> {
        let owner = if context.upload_target.is_none() && context.is_mounted() {
            context.mount_owner()
        } else {
            context.clone()
        };
        let context = owner.with_arguments(
            self.settings
                .options
                .resolve(&owner)
                .await?
                .into_iter()
                .collect(),
        );
        let columns = Self::columns(importer)?;
        let (delimiter, offset) = self.dialect(&context).await?;
        let headers = Arc::new(Headers {
            owner: owner.clone(),
            delimiter,
            offset,
            cache: Mutex::new(None),
        });
        let mut fields = Vec::new();
        let mut guesses = Vec::new();
        let mut examples = Vec::new();
        let mut headings = Vec::new();
        for column in &columns {
            let source = headers.clone();
            let path = format!("columnMap.{}", column.get_name());
            let mut field = Select::new(&path)
                .label(column.resolved_label(&context).await?)
                .inline_label(true)
                .placeholder(Prop::translated(
                    "filament-actions::import.modal.form.columns.placeholder",
                ))
                .required(column.required.resolve(&context).await?)
                .options(move |context: Context| {
                    let source = source.clone();
                    async move {
                        Ok(source
                            .read(&context)
                            .await
                            .into_iter()
                            .map(|name| SelectOption::new(&name, name.clone()))
                            .collect::<Vec<_>>())
                    }
                });
            if let Some(helper) = column.helper.resolve(&context).await? {
                field = field.helper_text(helper);
            }
            guesses.push((path, column.headers(&context).await?));
            fields.push(field);
            let (heading, values) = column.template(&context).await?;
            headings.push(heading);
            examples.push(values);
        }
        let file = NamedTempFile::new()?;
        let mut example = Spreadsheet::csv(delimiter.unwrap_or(','), &file, offset)?;
        example.write_protected_csv(headings)?;
        for index in 0..examples.iter().map(Vec::len).max().unwrap_or_default() {
            example.write_protected_csv(
                examples
                    .iter()
                    .map(|values| values.get(index).cloned().unwrap_or_default())
                    .collect(),
            )?;
        }
        example.finish(&file)?;

        let mut components = vec![
            ImportFile::new(
                self.settings.upload.clone(),
                headers.clone(),
                guesses,
                std::fs::read_to_string(file.path())?,
            )
            .into(),
            Fieldset::new(localization::get(
                "filament-actions::import.modal.form.columns.label",
            ))
            .columns(1usize)
            .visible(move |context: Context| {
                let source = headers.clone();
                async move { Ok(!source.read(&context).await.is_empty()) }
            })
            .schema(fields)
            .into(),
        ];
        components.extend(importer.options_form_components());
        Ok(Schema::new(components))
    }

    async fn mapping(
        &self,
        context: &Context,
        headers: &StringRecord,
        selected: &Value,
    ) -> laravel::Result<BTreeMap<String, usize>> {
        let mut mapping = BTreeMap::new();
        for column in Self::columns(self.importer.as_deref().or_abort(404)?)? {
            let name = column.get_name();
            let choice = &selected[name];
            if (choice.is_null() || choice == "") && !column.required.resolve(context).await? {
                continue;
            }
            let index = headers
                .iter()
                .position(|header| choice == header)
                .ok_or_else(|| {
                    InvalidInput::new().with(
                        format!("columnMap.{name}"),
                        localization::get("filament-actions::import.validation.mapping"),
                    )
                })?;
            mapping.insert(name.to_owned(), index);
        }
        if mapping.is_empty() {
            return Err(InvalidInput::new()
                .with(
                    "file",
                    localization::get("filament-actions::import.validation.columns"),
                )
                .into());
        }
        Ok(mapping)
    }

    async fn submit(
        &self,
        context: &Context,
        resource: &Resource<M, I::User>,
        mut data: Data,
    ) -> laravel::Result<()> {
        let user = context.request().user::<I::User>().await?.or_abort(403)?;
        resource.authorize_view_any(&user).await?;
        let file = data.remove("file").ok_or_else(invalid)?;
        let reference = file["reference"]
            .as_str()
            .filter(|reference| reference.starts_with("tmp:"))
            .ok_or_else(invalid)?;
        if !file["name"].as_str().is_some_and(|name| {
            matches!(
                name.rsplit_once('.')
                    .map(|(_, extension)| extension.to_ascii_lowercase())
                    .as_deref(),
                Some("csv" | "txt")
            )
        }) {
            return Err(invalid());
        }
        let selected = data.remove("columnMap").unwrap_or_default();
        data.extend(self.settings.options.resolve(context).await?);
        let context = context.with_arguments(data.clone());
        let (delimiter, offset) = self.dialect(&context).await?;
        let (_, stream) = context
            .current_upload()?
            .open(reference, true)
            .await
            .map_err(|_| invalid())?;
        let file = spool(stream).await?;
        let csv = Csv::open(&file, delimiter, offset)?;
        let mapping = self.mapping(&context, &csv.headers, &selected).await?;
        let limits = FileLimits::new(
            self.settings.chunk.resolve(&context).await?,
            self.settings.maximum.resolve(&context).await?,
        )?;
        let mut count = 0;
        for row in csv {
            row?;
            count += 1;
            limits.check(count, "file")?;
        }
        if count == 0 {
            return Err(invalid());
        }
        let disk = match laravel::config().filesystems.default.as_str() {
            "public" => "local",
            name => name,
        }
        .to_owned();
        let source = Source {
            disk,
            path: format!("filament-imports/{}.csv", str::uuid()),
        };
        files::validate(&source.disk, &source.path)?;
        let input = Input {
            importer: type_name::<I>().to_owned(),
            source: source.clone(),
            delimiter,
            offset,
            count,
            mapping,
            limits,
            options: data,
        };
        let result = async {
            storage::disk(&source.disk)?
                .write_stream(
                    &source.path,
                    ReaderStream::new(tokio::fs::File::open(file.path()).await?),
                )
                .await?;
            files::dispatch(
                &context,
                Data::new(),
                serde_json::to_value(input)?,
                Some(&source),
            )
            .await
        }
        .await;
        if result.is_err() {
            source.delete().await?;
        }
        result
    }

    async fn process(
        &self,
        context: &Context,
        resource: &Resource<M, I::User>,
        input: Input,
        delivery: Delivery,
    ) -> laravel::Result<()> {
        if input.importer != type_name::<I>()
            || u64::try_from(input.offset)? >= self.settings.upload.max_bytes() / 2
            || M::META
                .connection
                .is_some_and(|name| name != db::manager().default_connection_name())
            || !self.settings.action.is_authorized(context).await?
        {
            return Err(laravel::abort(403));
        }
        let user = context.request().user::<I::User>().await?.or_abort(403)?;
        resource.authorize_view_any(&user).await?;
        let importer = self.importer.as_deref().or_abort(404)?;
        let mut csv = input.open().await?;
        let context = context.with_arguments(input.options);
        let columns = Self::columns(importer)?;
        let mapping =
            ColumnMap::resolve(&context, &columns, input.mapping, csv.headers.clone()).await?;
        let failures = NamedTempFile::new()?;
        let mut writer = Spreadsheet::csv(input.delimiter.unwrap_or(','), &failures, input.offset)?;
        writer.write_protected_csv(mapping.visible(&mapping.headers, mapping.error.clone()))?;

        let mut pending = None;
        let result = db::transaction(async |transaction| {
            if !delivery.lock().await? {
                return Ok(());
            }
            let (mut rows, mut failed, mut skipped) = (0, 0, 0);
            loop {
                let chunk = csv
                    .by_ref()
                    .take(input.limits.size)
                    .collect::<laravel::Result<Vec<_>>>()?;
                if chunk.is_empty() {
                    break;
                }
                for row in chunk {
                    let (original, mapped) = mapping.values(&row);
                    match db::transaction(async |_| {
                        import_row(
                            &context, resource, &user, importer, &columns, original, mapped,
                        )
                        .await
                    })
                    .await
                    {
                        Ok(true) => rows += 1,
                        Ok(false) => skipped += 1,
                        Err(error) => {
                            if !db::default_connection()?.in_transaction() {
                                return Err(error);
                            }
                            failed += 1;
                            writer.write_protected_csv(mapping.failure(
                                &row,
                                &error,
                                rows + failed + skipped,
                            ))?;
                        }
                    }
                }
            }
            if rows + failed + skipped != input.count {
                return Err(invalid());
            }
            writer.finish(&failures)?;
            let report = delivery
                .finish(
                    &context,
                    &user,
                    FileResult {
                        file: failures,
                        disk: input.source.disk,
                        name: localization::get("filament-actions::import.failure_csv.file_name"),
                        rows,
                        title: importer.completed_notification_title(),
                        body: importer.completed_notification_body(rows, failed, skipped),
                    },
                    Some((failed, skipped)),
                    |notification| {
                        importer.modify_completed_notification(notification, rows, failed, skipped)
                    },
                )
                .await?;
            pending = report.map(|file| (transaction.observe(), file));
            Ok(())
        })
        .await;
        // A failed after-commit callback must not invalidate an already published link.
        if let Some((transaction, file)) = pending
            && transaction.outcome() == Some(db::TransactionOutcome::RolledBack)
        {
            file.delete().await?;
        }
        result
    }
}

struct ColumnMap {
    headers: StringRecord,
    mapping: BTreeMap<String, usize>,
    sensitive: HashSet<usize>,
    error: String,
}

impl ColumnMap {
    async fn resolve(
        context: &Context,
        columns: &[ImportColumn],
        mapping: BTreeMap<String, usize>,
        headers: StringRecord,
    ) -> laravel::Result<Self> {
        for (name, index) in &mapping {
            if !columns.iter().any(|column| column.get_name() == name) || *index >= headers.len() {
                return Err(laravel::abort(403));
            }
        }

        let mut sensitive = HashSet::new();
        for column in columns {
            let mapped = mapping.get(column.get_name());
            if mapped.is_none() && column.required.resolve(context).await? {
                return Err(laravel::abort(403));
            }
            if column.private.resolve(context).await? {
                let names = column.headers(context).await?;
                sensitive.extend(mapped.copied());
                sensitive.extend(
                    headers
                        .iter()
                        .enumerate()
                        .filter(|(_, name)| names.contains(&normalize(name)))
                        .map(|(index, _)| index),
                );
            }
        }
        let error = localization::get("filament-actions::import.failure_csv.error_header");
        Ok(Self {
            headers,
            mapping,
            sensitive,
            error,
        })
    }

    fn values(&self, row: &StringRecord) -> (Data, Data) {
        let original = self
            .headers
            .iter()
            .zip(row)
            .map(|(name, cell)| (name.to_owned(), json!(cell)))
            .collect();
        let mapped = self
            .mapping
            .iter()
            .map(|(name, index)| (name.clone(), json!(row[*index])))
            .collect();
        (original, mapped)
    }

    fn visible(&self, row: &StringRecord, last: String) -> Vec<String> {
        row.iter()
            .enumerate()
            .filter(|(index, _)| {
                self.headers[*index] != self.error && !self.sensitive.contains(index)
            })
            .map(|(_, value)| value.to_owned())
            .chain([last])
            .collect()
    }

    fn failure(&self, row: &StringRecord, error: &laravel::Error, number: usize) -> Vec<String> {
        let mut message = if let Some(error) = error.downcast_ref::<RowImportFailed>() {
            error.to_string()
        } else if let Some(errors) = error.downcast_ref::<InvalidInput>() {
            errors
                .errors()
                .values()
                .flatten()
                .cloned()
                .collect::<Vec<_>>()
                .join(" ")
        } else {
            if error.status().is_server_error() {
                laravel::report(laravel::Error::msg(format!(
                    "Import row {number} failed: {}",
                    error.type_name()
                )));
            }
            localization::get("filament-actions::import.failure_csv.system_error")
        };
        for index in &self.sensitive {
            let value = row[*index].trim();
            if !value.is_empty() {
                message = message.replace(value, "***");
            }
        }
        self.visible(row, message)
    }
}

struct Headers {
    owner: Context,
    offset: usize,
    delimiter: Option<char>,
    cache: Mutex<Option<(String, Vec<String>)>>,
}
impl Headers {
    async fn read(&self, context: &Context) -> Vec<String> {
        let file = context.get("/file");
        let Some(reference) = file["reference"].as_str() else {
            return Vec::new();
        };
        if let Some((previous, headers)) = &*self.cache.lock().unwrap()
            && previous == reference
        {
            return headers.clone();
        }
        let result: laravel::Result<Vec<String>> = async {
            let (_, stream) = self.owner.current_upload()?.open(reference, true).await?;
            let file = spool(stream).await?;
            Ok(Csv::open(&file, self.delimiter, self.offset)?
                .headers
                .iter()
                .map(str::to_owned)
                .collect())
        }
        .await;
        let headers = result.unwrap_or_default();
        *self.cache.lock().unwrap() = Some((reference.to_owned(), headers.clone()));
        headers
    }
}

#[derive(Debug)]
struct ImportFile {
    field: FileUpload,
    owner: Context,
    example: String,
}

impl ImportFile {
    fn new(
        upload: Upload,
        source: Arc<Headers>,
        guesses: Vec<(String, Vec<String>)>,
        example: String,
    ) -> Self {
        let owner = source.owner.clone();
        let field = FileUpload::new("file")
            .upload(upload)
            .with_file_names(true)
            .store_files(false)
            .live(true)
            .required(true)
            .label(Prop::translated(
                "filament-actions::import.modal.form.file.label",
            ))
            .placeholder(Prop::translated(
                "filament-actions::import.modal.form.file.placeholder",
            ))
            .after_state_updated(move |context| {
                let source = source.clone();
                let guesses = guesses.clone();
                async move {
                    let headers = source.read(&context).await;
                    for (path, names) in guesses {
                        let matched = headers
                            .iter()
                            .find(|header| names.contains(&normalize(header)));
                        context.set(&path, json!(matched));
                    }
                    Ok(())
                }
            });
        Self {
            field,
            owner,
            example,
        }
    }
}

impl Field for ImportFile {
    fn base(&self) -> &FieldBase {
        self.field.base()
    }
    fn base_mut(&mut self) -> &mut FieldBase {
        self.field.base_mut()
    }
    fn props<'a>(&'a self, _: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Ok(self
                .field
                .props(&self.owner, field)
                .await?
                .insert(
                    "uploadTarget",
                    &self.owner.upload_target.as_ref().or_abort(404)?.key,
                )
                .insert("exampleCsv", &self.example))
        })
    }
    fn validates_protected_state(&self) -> bool {
        true
    }
    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        self.field.validate_state(&self.owner, value, field)
    }
}
