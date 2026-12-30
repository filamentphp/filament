use std::any::type_name;
use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::Builder;
use laravel::model::Model;
use laravel::str::Str;
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use tempfile::NamedTempFile;

use super::exports::{ExportColumn, ExportFormat, Exporter, Spreadsheet};
use super::files::{self, Delivery, FileAction, FileLimits, FileResult};
use super::receipts::BoundReceipts;
use super::resource_action::{ActionAccess, Prebuilt};
use super::{Action, ActionGroup, Placement, RegisteredAction};
use crate::expression::state;
use crate::forms::{Checkbox, Radio, SelectOption, TextInput, get_path};
use crate::localization;
use crate::props::Prop;
use crate::resources::{
    Destinations, DisplayPlan, ListQuery, Relationships, Resource, Targets, matches_keys,
};
use crate::schemas::{
    Breakpoint, Component, Fieldset, Flex, Method, Modal, ModalConfiguration, Responsive,
};
use crate::tables::{PaginationMode, Table};
use crate::{Color, Context, Heroicon, Schema, VerticalAlignment, Width};

type Data = Map<String, Value>;
type Modify<M> = dyn Fn(&Context, Builder<M>) -> Builder<M> + Send + Sync;

/// Exports a model query or the filtered and sorted table across all pages.
pub type ExportAction<M> = Export<M, false>;
/// Exports the verified selection from a table's toolbar.
pub type ExportBulkAction<M> = Export<M, true>;

/// An export action for the exporter's model.
#[derive(Clone)]
pub struct Export<M: Model, const BULK: bool> {
    action: Arc<Action>,
    exporter: Option<Arc<dyn Exporter<M>>>,
    exporter_type: Option<&'static str>,
    mapping: Prop<bool>,
    columns: Prop<usize>,
    visible: Prop<bool>,
    formats: Option<Prop<Vec<ExportFormat>>>,
    disk: Prop<Option<String>>,
    name: Prop<Option<String>>,
    delimiter: Option<Prop<char>>,
    maximum: Prop<Option<usize>>,
    size: Prop<usize>,
    options: Prop<BTreeMap<String, Value>>,
    modify: Option<Arc<Modify<M>>>,
}

impl<M: Model, const BULK: bool> fmt::Debug for Export<M, BULK> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Export")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

impl<M: Model, const BULK: bool> Default for Export<M, BULK> {
    fn default() -> Self {
        Self::new()
    }
}

impl<const N: usize> From<[ExportFormat; N]> for Prop<Vec<ExportFormat>> {
    fn from(formats: [ExportFormat; N]) -> Self {
        Self::fixed(Vec::from(formats))
    }
}

impl From<Vec<ExportFormat>> for Prop<Vec<ExportFormat>> {
    fn from(formats: Vec<ExportFormat>) -> Self {
        Self::fixed(formats)
    }
}

macro_rules! setting {
    ($method:ident, $field:ident, $type:ty, $description:literal) => {
        #[doc = $description]
        #[must_use]
        pub fn $method(mut self, value: impl Into<Prop<$type>>) -> Self {
            Arc::make_mut(&mut self.action);
            self.$field = value.into();
            self
        }
    };
}

macro_rules! reset {
    ($method:ident, $field:ident, $value:expr, $description:literal) => {
        #[doc = $description]
        #[must_use]
        pub fn $method(mut self) -> Self {
            Arc::make_mut(&mut self.action);
            self.$field = $value;
            self
        }
    };
}

impl<M: Model, const BULK: bool> Export<M, BULK> {
    /// Creates the `export` or `exportSelected` action.
    #[must_use]
    pub fn new() -> Self {
        let (name, label) = if BULK {
            ("exportSelected", "filament-actions::export.bulk_label")
        } else {
            ("export", "filament-actions::export.label")
        };
        let action = Action::new(name)
            .label(Prop::translated(label))
            .color(Color::Gray)
            .icon(Heroicon::ArrowDownTray)
            .resource_action(false);
        Self {
            action: Arc::new(action),
            exporter: None,
            exporter_type: None,
            mapping: true.into(),
            columns: 1usize.into(),
            visible: false.into(),
            formats: None,
            disk: Prop::fixed(None),
            name: Prop::fixed(None),
            delimiter: None,
            maximum: Prop::fixed(None),
            size: 100usize.into(),
            options: Prop::fixed(BTreeMap::new()),
            modify: None,
        }
    }

    /// Changes the registered action name.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = Arc::new((*self.action).clone().key(key));
        self
    }

    /// Changes the trigger label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.action = Arc::new((*self.action).clone().label(label));
        self
    }

    /// Configures the dialog or slide-over.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.action = Arc::new((*self.action).clone().modal(modal));
        self
    }

    /// Sets the exporter and its model.
    #[must_use]
    pub fn exporter<E: Exporter<M>>(mut self, exporter: E) -> Self {
        Arc::make_mut(&mut self.action);
        self.exporter = Some(Arc::new(exporter));
        self.exporter_type = Some(type_name::<E>());
        self
    }

    /// Replaces the exporter's available formats.
    #[must_use]
    pub fn formats(mut self, formats: impl Into<Prop<Vec<ExportFormat>>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.formats = Some(formats.into());
        self
    }

    /// Replaces the exporter's CSV delimiter.
    #[must_use]
    pub fn csv_delimiter(mut self, delimiter: impl Into<Prop<char>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.delimiter = Some(delimiter.into());
        self
    }

    /// Further restricts the exporter's query.
    #[must_use]
    pub fn modify_query_using(
        mut self,
        modify: impl Fn(&Context, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.modify = Some(Arc::new(modify));
        self
    }

    reset!(
        without_formats,
        formats,
        None,
        "Uses the exporter's formats."
    );
    reset!(
        without_csv_delimiter,
        delimiter,
        None,
        "Uses the exporter's CSV delimiter."
    );
    reset!(
        without_modify_query_using,
        modify,
        None,
        "Removes the action's query modifier."
    );
    reset!(
        without_file_disk,
        disk,
        Prop::fixed(None),
        "Uses the exporter's private disk."
    );
    reset!(
        without_file_name,
        name,
        Prop::fixed(None),
        "Uses the exporter's file name."
    );
    reset!(
        without_max_rows,
        maximum,
        Prop::fixed(None),
        "Removes the row limit."
    );

    setting!(
        column_mapping,
        mapping,
        bool,
        "Allows choosing columns and editing headings."
    );
    setting!(
        column_mapping_columns,
        columns,
        usize,
        "Sets the number of mapping columns on large screens."
    );
    setting!(
        enable_visible_table_columns_by_default,
        visible,
        bool,
        "Initially selects only columns shown on the table."
    );
    setting!(
        file_disk,
        disk,
        Option<String>,
        "Overrides the private destination disk."
    );
    setting!(
        file_name,
        name,
        Option<String>,
        "Overrides the file name without its extension."
    );
    setting!(
        max_rows,
        maximum,
        Option<usize>,
        "Limits matching records before per-record access checks."
    );
    setting!(
        chunk_size,
        size,
        usize,
        "Sets the number of records loaded at once."
    );
    setting!(options, options, BTreeMap<String, Value>, "Adds trusted options, overriding matching submitted values.");
}

impl<M: Model + Serialize, A: Authenticatable + Model, const BULK: bool>
    RegisteredAction<Resource<M, A>> for Export<M, BULK>
{
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let export = self.clone();
        Some(Arc::new(move |resource| {
            export.place::<A, A>(Some(resource))
        }))
    }
}

struct Resolved<M: Model, A> {
    list: Option<ListQuery<M, A>>,
    table: Option<Data>,
    columns: Vec<ExportColumn>,
    relationships: Relationships<M>,
    visible: Option<Vec<&'static str>>,
    formats: Vec<ExportFormat>,
}

impl<M: Model, A> Resolved<M, A> {
    fn validate_input<const BULK: bool>(
        &mut self,
        context: &Context,
        input: &Input<M::Key>,
    ) -> laravel::Result<()> {
        self.columns
            .retain(|column| input.headers.contains_key(column.name()));
        if self.columns.is_empty()
            || !self.formats.contains(&input.format)
            || BULK != input.targets.is_some()
            || self.table.as_ref() != context.table.as_ref().map(|request| &request.input)
            || self
                .list
                .as_ref()
                .is_some_and(|query| !query.list.keeps_destinations(&input.destinations))
            || input.limits.size == 0
        {
            return Err(laravel::abort(403));
        }
        Ok(())
    }
}

#[derive(Serialize, Deserialize)]
struct Input<K> {
    format: ExportFormat,
    headers: BTreeMap<String, String>,
    options: Data,
    targets: Option<Targets<K>>,
    destinations: Destinations,
    limits: FileLimits,
}

impl<M: Model + Serialize, const BULK: bool> Export<M, BULK> {
    /// Places the action on a page or table, inheriting a matching resource's access rules.
    ///
    /// # Errors
    /// Returns an error if the exporter is missing.
    pub fn for_user<User: Authenticatable + Model>(self) -> laravel::Result<Action> {
        self.ensure_exporter()?;
        Ok((*self.action)
            .clone()
            .inline_file::<M, User>(move |action, resource| {
                let mut export = self.clone();
                export.action = Arc::new(action);
                let Some(resource) = resource else {
                    return export.place::<User, Context>(None);
                };
                export.place::<User, User>(Some(resource))
            }))
    }

    fn ensure_exporter(&self) -> laravel::Result<()> {
        if self.exporter.is_none() {
            return Err(laravel::Error::msg(
                "configure an exporter before using the export action",
            ));
        }
        Ok(())
    }

    fn place<User: Authenticatable + Model, A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Action> {
        self.ensure_exporter()?;
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        let submit = self.clone();
        let owner = resolve.clone();
        let method = Method::write(move |context, data: Data| {
            let resource = owner(&context);
            let submit = submit.clone();
            async move { submit.submit(&context, resource?.as_deref(), data).await }
        });
        let (mut action, mut defaults) = Prebuilt::bind_form(
            &self.action,
            resource,
            method,
            |_, _, _| Box::pin(async { Ok(Access::from(true)) }),
            "filament-actions::export.notifications.failed.title",
        )?;
        defaults.heading = Some(Prop::translated_with(
            "filament-actions::export.modal.heading",
            vec![(
                "label",
                resource.map_or_else(
                    || M::META.name.kebab().replace('-', " ").plural(),
                    Resource::plural_label,
                ),
            )],
        ));
        defaults.primary_submit_for_gray_trigger = true;
        action.prebuilt = Some(Box::new(defaults));
        let name = self.action.name().to_owned();
        let worker = self.clone();
        let owner = resolve.clone();
        let file = FileAction {
            bulk: BULK,
            resource: resource.map(|resource| resource.slug.clone()),
            definition: super::receipts::digest((
                type_name::<User>(),
                type_name::<M>(),
                M::META.table,
                M::META.connection,
                self.exporter_type,
            ))?,
            name,
            owner: files::owner::<User>,
            process: Arc::new(move |context, payload, delivery| {
                let resource = owner(&context);
                let worker = worker.clone();
                Box::pin(async move {
                    worker
                        .process::<User, A>(
                            &context,
                            resource?.as_deref(),
                            serde_json::from_value(payload)?,
                            delivery,
                        )
                        .await
                })
            }),
        };
        let receipts = BoundReceipts::file::<User, M, A>(resolve.clone(), file.clone());
        let form = self.clone();
        let columns = self.columns.clone();
        Ok(action
            .with_receipts(receipts)
            .file_action(file)
            .modal(move |mut modal: Modal| {
                modal.with_submit_defaults(
                    Prop::translated("filament-actions::export.modal.actions.export.label"),
                    None,
                );
                modal.with_default_width(move |context: Context| {
                    let columns = columns.clone();
                    async move {
                        Ok(match columns.resolve(&context).await? {
                            1 => Width::Medium,
                            2 => Width::ThreeExtraLarge,
                            3 => Width::FiveExtraLarge,
                            _ => Width::SevenExtraLarge,
                        })
                    }
                });
                modal
            })
            .schema(move |context: Context| {
                let resource = resolve(&context);
                let form = form.clone();
                async move { form.form(&context, resource?.as_deref()).await }
            }))
    }

    fn definition(&self) -> &dyn Exporter<M> {
        self.exporter.as_deref().expect("registered exporter")
    }

    async fn resolve<A: ActionAccess>(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
        user: &A,
    ) -> laravel::Result<Resolved<M, A>> {
        let (_, on_table) = context.file_component.as_ref().or_abort(404)?;
        let read;
        let (list, table, visible, layers, only) = if *on_table {
            let request = context.table.as_ref().or_abort(404)?;
            let visible_only = self.visible.resolve(context).await?;
            let (query, table, visible, layers, only) = request
                .export_query(resource, user, BULK, visible_only)
                .await?;
            (
                Some(query),
                Some(table),
                visible_only.then_some(visible),
                Some(layers),
                only,
            )
        } else if BULK || context.table.is_some() {
            return Err(laravel::abort(404));
        } else if let Some(resource) = resource.filter(|resource| resource.list.is_some()) {
            read = resource.paginate(user).with_context(context);
            let query = read.prepare(None).await?.order(user)?;
            (Some(query), None, None, Some(read.layers()?), None)
        } else {
            if let Some(resource) = resource {
                resource.authorize_view_any(user).await?;
            }
            (None, None, None, None, None)
        };
        let (columns, relationships) = DisplayPlan::export_columns(
            context,
            resource,
            user,
            layers,
            only,
            self.definition().columns(),
        )
        .await?;
        let formats = match &self.formats {
            Some(formats) => formats.resolve(context).await?,
            None => self.definition().formats(),
        };
        if formats.is_empty() {
            return Err(laravel::Error::msg("configure at least one export format"));
        }
        Ok(Resolved {
            list,
            table,
            columns,
            relationships,
            visible,
            formats,
        })
    }

    async fn form<A: ActionAccess>(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Schema> {
        let user = A::caller(context).await?.or_abort(401)?;
        let resolved = self.resolve(context, resource, &user).await?;
        let options: Vec<_> = resolved
            .formats
            .iter()
            .map(|format| SelectOption::new(format, format.extension().to_uppercase()))
            .collect();
        let mut fields: Vec<Component> = vec![
            Radio::new("format")
                .label(localization::get(
                    "filament-actions::export.modal.form.format.label",
                ))
                .options(options)
                .default(resolved.formats[0].extension())
                .inline(true)
                .required(true)
                .into(),
        ];
        if self.mapping.resolve(context).await? {
            let columns: Responsive<usize> = match self.columns.resolve(context).await? {
                0 => {
                    return Err(laravel::Error::msg(
                        "the number of mapping columns must be positive",
                    ));
                }
                1 => 1.into(),
                count @ (2 | 3) => [(Breakpoint::Sm, 2), (Breakpoint::Lg, count)].into(),
                count => [
                    (Breakpoint::Sm, 2),
                    (Breakpoint::Md, 3),
                    (Breakpoint::Lg, count),
                ]
                .into(),
            };
            let mut paths = Vec::new();
            let mut choices: Vec<Component> = Vec::new();
            for column in resolved.columns {
                let name = column.name();
                let label = column.column.cell.label(context).await?;
                let replacements = [("column", label.clone())];
                let path = format!("columnMap.{name}.isEnabled");
                paths.push(path.clone());
                let enabled = resolved
                    .visible
                    .as_ref()
                    .is_none_or(|names| names.contains(&name))
                    && column.enabled.resolve(context).await?;
                choices.push(
                    Flex::new((
                        Checkbox::new(path.clone())
                            .label(localization::replace(
                                "filament-actions::export.modal.form.columns.form.is_enabled.label",
                                &replacements,
                            ))
                            .hidden_label(true)
                            .default(enabled)
                            .grow(false),
                        TextInput::new(format!("columnMap.{name}.label"))
                            .label(localization::replace(
                                "filament-actions::export.modal.form.columns.form.label.label",
                                &replacements,
                            ))
                            .hidden_label(true)
                            .default(label)
                            .extra_input_attributes([("dir", "auto")])
                            .disabled(state(path).is_not(true))
                            .required(true)
                            .max_length(255),
                    ))
                    .vertical_alignment(VerticalAlignment::Center)
                    .into(),
                );
            }
            let columns_label =
                localization::get("filament-actions::export.modal.form.columns.label");
            choices.insert(
                0,
                Self::column_actions(&paths, columns_label.clone()).into(),
            );
            fields.push(
                Fieldset::new(columns_label)
                    .columns(columns)
                    .schema(choices)
                    .into(),
            );
        }
        fields.extend(self.definition().options_form_components());
        Ok(Schema::new(fields))
    }

    fn column_actions(paths: &[String], label: String) -> ActionGroup {
        let toggle = |enabled: bool| {
            let paths = paths.to_vec();
            Method::write(move |context, _: Data| {
                for path in &paths {
                    context.set(path, enabled);
                }
                async { Ok(()) }
            })
        };
        ActionGroup::new("columns")
            .label(label)
            .without_dropdown()
            .column_span_full()
            .hidden(paths.len() < 2)
            .actions([
                Action::new("selectAll")
                    .label(localization::get(
                        "filament-actions::export.modal.form.columns.actions.select_all.label",
                    ))
                    .link()
                    .action(toggle(true)),
                Action::new("deselectAll")
                    .label(localization::get(
                        "filament-actions::export.modal.form.columns.actions.deselect_all.label",
                    ))
                    .link()
                    .action(toggle(false)),
            ])
    }

    fn query<A>(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
        user: &A,
        list: Option<&ListQuery<M, A>>,
        targets: Option<&Targets<M::Key>>,
    ) -> laravel::Result<Builder<M>> {
        let mut query = match (list, resource) {
            (Some(list), _) => list.query.clone(),
            (None, Some(resource)) => resource
                .scoped(user, None)?
                .order_by(M::META.key.expr().asc()),
            (None, None) => context.new_query::<M>()?.order_by(M::META.key.expr().asc()),
        };
        if let Some(targets) = targets {
            query = query.filter(
                M::META
                    .key
                    .expr()
                    .is_in(targets.keys.values().map(|(key, _)| key.clone())),
            );
        }
        let mut scope = self.definition().modify_query(query.clone());
        if let Some(modify) = &self.modify {
            scope = modify(context, scope);
        }
        Ok(query.filter(matches_keys(scope, PaginationMode::Default, None)?))
    }

    async fn submit<A: ActionAccess>(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
        mut data: Data,
    ) -> laravel::Result<()> {
        let user = A::caller(context).await?.or_abort(401)?;
        let resolved = self.resolve(context, resource, &user).await?;
        let (targets, destinations) = if BULK {
            let (targets, destinations) =
                Table::<A>::export_targets(context.table.as_ref().or_abort(404)?, resource, &user)
                    .await?;
            (Some(targets), destinations)
        } else {
            let mut destinations = Destinations::default();
            if let Some(query) = &resolved.list {
                destinations.include(&query.list, &query.list.selection_values());
            }
            (None, destinations)
        };
        let format = serde_json::from_value(data.remove("format").unwrap_or_default())
            .ok()
            .filter(|format| resolved.formats.contains(format))
            .ok_or_else(|| {
                InvalidInput::new().with(
                    "format",
                    localization::get("filament-actions::export.validation.format"),
                )
            })?;
        let mapping = self.mapping.resolve(context).await?;
        let mut headers = BTreeMap::new();
        for column in resolved.columns {
            let name = column.name();
            if !mapping {
                if resolved.visible.is_none()
                    || resolved
                        .visible
                        .as_ref()
                        .is_some_and(|names| names.contains(&name))
                        && column.enabled.resolve(context).await?
                {
                    headers.insert(name.to_owned(), column.column.cell.label(context).await?);
                }
            } else if let Some(choice) = get_path(&data, &format!("columnMap.{name}"))
                && choice["isEnabled"] == true
                && let Some(label) = choice["label"]
                    .as_str()
                    .filter(|label| !label.trim().is_empty())
            {
                headers.insert(name.to_owned(), label.to_owned());
            }
        }
        if headers.is_empty() {
            return Err(InvalidInput::new()
                .with(
                    if mapping { "columnMap" } else { "format" },
                    localization::get("filament-actions::export.validation.columns"),
                )
                .into());
        }
        data.remove("columnMap");
        data.extend(self.options.resolve(context).await?);
        let query = self.query(
            &context.with_arguments(data.clone()),
            resource,
            &user,
            resolved.list.as_ref(),
            targets.as_ref(),
        )?;
        let limits = FileLimits::new(
            self.size.resolve(context).await?,
            self.maximum.resolve(context).await?,
        )?;
        if limits.maximum.is_some() {
            limits.check(query.unordered().count().await?.try_into()?, "format")?;
        }
        let input = Input {
            format,
            headers,
            targets,
            destinations,
            options: data,
            limits,
        };
        files::start(context, resolved.table, serde_json::to_value(input)?).await
    }

    async fn file_destination(
        &self,
        context: &Context,
        format: ExportFormat,
    ) -> laravel::Result<(String, String)> {
        let exporter = self.definition();
        let disk = self
            .disk
            .resolve(context)
            .await?
            .unwrap_or_else(|| exporter.file_disk_name());
        let base = self
            .name
            .resolve(context)
            .await?
            .unwrap_or_else(|| exporter.file_name());
        let name = format!("{base}.{}", format.extension());
        files::validate(&disk, &name)?;
        Ok((disk, name))
    }

    async fn process<User: Authenticatable, A: ActionAccess>(
        &self,
        context: &Context,
        resource: Option<&Resource<M, A>>,
        input: Input<M::Key>,
        delivery: Delivery,
    ) -> laravel::Result<()> {
        let user = A::caller(context).await?.or_abort(401)?;
        let mut resolved = self.resolve(context, resource, &user).await?;
        let request = context.table.as_ref();
        resolved.validate_input::<BULK>(context, &input)?;
        let context = context.with_arguments(input.options);
        let query = self.query(
            &context,
            resource,
            &user,
            resolved.list.as_ref(),
            input.targets.as_ref(),
        )?;
        let plan = DisplayPlan::export(
            &context,
            resource,
            &user,
            &resolved.columns,
            resolved.relationships,
        )?;
        let (disk, name) = self.file_destination(&context, input.format).await?;
        let exporter = self.definition();
        let delimiter = match &self.delimiter {
            Some(value) => value.resolve(&context).await?,
            None => exporter.csv_delimiter(),
        };
        let file = NamedTempFile::new()?;
        let mut writer = Spreadsheet::new(input.format, delimiter, &file)?;
        let headings = resolved
            .columns
            .iter()
            .map(|column| (column, Some(input.headers[column.name()].clone())))
            .collect();
        writer.write(&context, 0, headings).await?;
        let mut rows = 0;
        let mut chunks = query.chunk(input.limits.size.try_into()?);
        while let Some(chunk) = chunks.try_next().await? {
            let mut allowed = Vec::new();
            for model in chunk {
                if let Some(resource) = resource
                    && !resource.can_view(&user, &model).await?
                {
                    continue;
                }
                if let Some(targets) = &input.targets {
                    let key = M::META.key.get(&model);
                    let Some((original, identifier)) = targets.keys.get(&key.to_string()) else {
                        continue;
                    };
                    if key != original
                        || model.__connection().name() != targets.connection.as_deref()
                        || resource
                            .map(|resource| resource.read_identifier(&user, &model))
                            .transpose()?
                            .flatten()
                            != *identifier
                        || !request
                            .or_abort(404)?
                            .selectable(resolved.list.as_ref().or_abort(404)?, &model)
                            .await?
                    {
                        continue;
                    }
                }
                allowed.push(model);
            }
            let records = plan.export_records(&allowed).await?;
            for (model, mut record) in allowed.into_iter().zip(records) {
                rows += 1;
                input.limits.check(rows, "format")?;
                let current = context.for_record(Some(model.clone()));
                let mut row = Vec::with_capacity(resolved.columns.len());
                for column in &resolved.columns {
                    let value = record.attributes.remove(column.name());
                    row.push((column, column.formatted(&current, &model, value).await?));
                }
                writer.write(&current, rows, row).await?;
            }
        }
        writer.finish(&file)?;
        let recipient = context.request().user::<User>().await?.or_abort(401)?;
        delivery
            .publish(
                &context,
                &recipient,
                FileResult {
                    file,
                    disk,
                    name,
                    rows,
                    title: exporter.completed_notification_title(),
                    body: exporter.completed_notification_body(rows),
                },
            )
            .await
    }
}
