use std::any::TypeId;
use std::collections::{BTreeMap, BTreeSet};
use std::marker::PhantomData;
use std::pin::Pin;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::crypt::Encrypter;
use laravel::str::Str;
use laravel_core::crypt::hmac;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::data_source::{
    DataRequest, DataSourceConfiguration, Exposure, data_record, label, options,
};
use super::pages::ListTabs;
use super::{
    Attribute, AttributeName, Attributes, DataSource, Find, Record, RegisteredResource,
    Registration, Resource, ResourceRecord, Write, invalid_selection, valid_segment,
};
use crate::actions::SourceWrite;
use crate::panel::{Public, tenancy::Verified};
use crate::tables::Table;
use crate::{Context, Schema};

impl ResourceRecord for Record<String> {
    type Id = String;
    type Provider = Arc<DataSource>;
    type Mapping = SourceWrite;

    fn hooks(mapping: &mut Self::Mapping) -> &mut crate::actions::WriteHooks<Self> {
        &mut mapping.hooks
    }

    fn default_attributes<A>(provider: &Self::Provider) -> Option<Attributes<A>> {
        provider.attributes.as_ref().map(|attributes| {
            attributes
                .cases()
                .map(|case| {
                    let mut attribute = Attribute::new(case.column_name().name);
                    attribute.case = Some(Arc::clone(case));
                    attribute
                })
                .collect::<Vec<_>>()
                .into()
        })
    }

    fn allows_lookup(provider: &Self::Provider) -> bool {
        provider.has_record()
    }

    fn allows_create(provider: &Self::Provider) -> bool {
        provider.create.is_some()
    }

    fn allows_edit(provider: &Self::Provider) -> bool {
        provider.has_record() && provider.update.is_some()
    }

    fn allows_delete(provider: &Self::Provider) -> bool {
        provider.has_record() && provider.delete.is_some()
    }
}

pub(crate) type SourceResource = Resource<Record<String>, Context>;

pub(crate) struct SourceFields {
    pub declared: BTreeSet<&'static str>,
    pub offered: Vec<Attribute<Context>>,
}

impl SourceFields {
    pub fn names(&self) -> impl Iterator<Item = &'static str> + '_ {
        self.offered.iter().map(|field| field.field.name)
    }

    pub fn restrict(&mut self, only: Option<&[AttributeName<&str>]>) {
        if let Some(only) = only {
            self.offered
                .retain(|field| only.iter().any(|item| item.name == field.field.name));
        }
    }
}

impl SourceResource {
    /// Uses the named data source's attributes, list and optional writes without a model.
    ///
    /// # Panics
    /// Panics if the source name isn't a valid route segment.
    #[must_use]
    pub fn from_source(source: impl Into<Arc<DataSource>>) -> Self {
        let source = source.into();
        let name = source.name.clone().unwrap_or_default();
        assert!(valid_segment(&name), "invalid data source name [{name}]");
        let mut resource = Self::with_provider(source, name.clone(), &name.singular());
        resource.record_title_attribute = resource.query.record_title_attribute;
        if !resource.query.has_default_list() {
            resource.list = None;
        }
        resource
    }

    /// Returns the provider shared by the resource's reads and writes.
    #[must_use]
    pub fn get_source(&self) -> &DataSource {
        &self.query
    }

    /// Configures a table that reads the registered resource's list.
    #[must_use]
    pub fn table(mut self, configure: impl Fn(Table) -> Table + Send + Sync + 'static) -> Self {
        let table = configure(Table::new());
        table.validate_definition();
        self.table = Some((Arc::new(table), Arc::new(configure)));
        self.embedded_table = Some(|resource, context| {
            Box::pin(async move {
                resource.authorize_view_any(context).await?;
                resource.list.as_ref().or_abort(404)?;
                let table = resource.get_table();
                if !table.is_embeddable(context).await? {
                    return Err(laravel::abort(404));
                }
                Ok(Schema::new([table]))
            })
        });
        self
    }

    /// Builds a table for the default list.
    #[must_use]
    pub fn get_table(&self) -> Table {
        self.source_table(None, None)
    }

    /// Builds a table for one of the resource's named lists.
    #[must_use]
    pub fn get_table_for_list(&self, name: &str) -> Table {
        self.source_table(Some(name), None)
    }

    pub(super) fn source_table(&self, name: Option<&str>, tabs: Option<&ListTabs>) -> Table {
        let mut table = self
            .table
            .as_ref()
            .map_or_else(Table::new, |(_, configure)| configure(Table::new()));
        table.validate_definition();
        table.component.key.get_or_insert_with(|| {
            name.map_or_else(|| self.slug.clone(), |name| format!("{}:{name}", self.slug))
        });
        table.plural_model_label = Some(self.plural_label());
        table.read_source(self, name, tabs.filter(|tabs| !tabs.items.is_empty()))
    }

    /// Issues scoped read identifiers using a string or integer revision of each record.
    #[must_use]
    pub fn read_identifier_using<V: Serialize>(
        mut self,
        version: impl Fn(&Record<String>) -> V + Send + Sync + 'static,
    ) -> Self {
        self.version = Some(Box::new(move |_, record| {
            let revision = serde_json::to_value(version(record))?;
            if !revision.is_string() && !revision.is_u64() && !revision.is_i64() {
                return Err(laravel::Error::msg(
                    "expected a string or integer record version",
                ));
            }
            Ok(revision)
        }));
        self
    }

    pub(crate) fn check_scope(&self, context: &Context) -> laravel::Result<()> {
        self.require_parent()?;
        if self.is_scoped_to_tenant
            && (context.panel.has_tenancy()
                || self.registration.get().is_some_and(|(_, scoped)| *scoped))
        {
            let tenant = context.request().extension::<Verified>().or_abort(403)?;
            if !Arc::ptr_eq(&tenant.panel, &context.panel)
                || self.registration.get().is_some()
                    && !context.panel.resources.iter().any(|entry| {
                        (entry.definition.as_ref() as &dyn std::any::Any)
                            .downcast_ref::<Self>()
                            .is_some_and(|registered| {
                                Arc::ptr_eq(&registered.identity, &self.identity)
                            })
                    })
            {
                return Err(laravel::abort(403));
            }
        }
        Ok(())
    }

    pub(crate) fn supports(&self, operation: Write) -> bool {
        match operation {
            Write::Create => Record::allows_create(&self.query),
            Write::Update => Record::allows_edit(&self.query),
            Write::Delete => Record::allows_delete(&self.query),
        }
    }

    pub(crate) async fn source_identifier(
        &self,
        context: &Context,
        record: &Record<String>,
    ) -> laravel::Result<Option<String>> {
        let Some(version) = &self.version else {
            return Ok(None);
        };
        let mut payload = serde_json::to_value((
            "filament.readIdentifier",
            &context.panel.id,
            context
                .request()
                .extension::<Verified>()
                .map(|tenant| &tenant.identity),
            context.viewer_key().await?,
            &self.slug,
            &self.query.name,
            &record.key,
            version(context, record)?,
        ))?;
        // An identifier read under one parent doesn't authorize a write under another.
        if self.parent.is_some()
            && let Value::Array(items) = &mut payload
        {
            items.push(serde_json::to_value(self.parent_route_keys())?);
        }
        let payload = serde_json::to_vec(&payload)?;
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        Ok(Some(hmac::sign(encrypter.key(), [payload])))
    }

    pub(crate) fn declared_source_fields(
        &self,
        context: &Context,
        writing: bool,
    ) -> laravel::Result<SourceFields> {
        let mut offered = Vec::new();
        let declared = Attributes::visit_declared::<Record<String>>(
            self.attributes.as_ref(),
            context,
            |attribute, name, readable| {
                if name.contains('.') {
                    return Err(laravel::Error::msg(
                        "data sources do not support relationships",
                    ));
                }
                if writing || readable && (attribute.readable.0)(context) {
                    let mut field = Attribute::new(attribute.field);
                    field.case = if let Some(attributes) = &self.query.attributes {
                        let case = attributes
                            .cases()
                            .find(|case| case.column_name().name == name)
                            .ok_or_else(|| {
                                laravel::Error::msg(format!("unknown source attribute [{name}]"))
                            })?;
                        Some(Arc::clone(case))
                    } else {
                        attribute.case.clone()
                    };
                    field.sortable.clone_from(&attribute.sortable);
                    field.searchable.clone_from(&attribute.searchable);
                    offered.push(field);
                }
                Ok(())
            },
        )?;
        Ok(SourceFields { declared, offered })
    }

    pub(crate) async fn source_fields(
        &self,
        context: &Context,
        record: bool,
    ) -> laravel::Result<SourceFields> {
        let mut fields = self.declared_source_fields(context, false)?;
        let empty = context.for_record(None::<Record<String>>);
        for field in std::mem::take(&mut fields.offered) {
            if let Some(case) = &field.case
                && !case.view_access(&empty).await?.allowed()
            {
                continue;
            }
            fields.offered.push(field);
        }
        fields.restrict(self.query.reads.only.as_deref());
        if record {
            fields.restrict(self.query.reads.record_only.as_deref());
        }
        Ok(fields)
    }

    pub(crate) async fn raw_record(
        &self,
        context: &Context,
        key: &str,
        require_view: bool,
    ) -> laravel::Result<Option<Record<String>>> {
        self.check_scope(context)?;
        if !self.can_view_any(context).await? {
            return Ok(None);
        }
        let Some(record) = self.query.find(context, key).await? else {
            return Ok(None);
        };
        Ok((!require_view || self.can_view(context, &record).await?).then_some(record))
    }

    pub(crate) async fn project_source(
        &self,
        context: &Context,
        mut record: Record<String>,
        fields: &SourceFields,
    ) -> laravel::Result<Record<String>> {
        record.read_identifier = self.source_identifier(context, &record).await?;
        record.group = None;
        let mut attributes = Map::new();
        let mut bound = None;
        for field in &fields.offered {
            let name = field.field.name;
            if let Some(value) = record.attributes.get(name) {
                if let Some(case) = &field.case
                    && !case
                        .view_access(
                            bound.get_or_insert_with(|| context.for_record(Some(record.clone()))),
                        )
                        .await?
                        .allowed()
                {
                    continue;
                }
                attributes.insert(name.to_owned(), value.clone());
            }
        }
        record.attributes = attributes;
        Ok(record)
    }

    /// Publishes authenticated reads to browser views, optionally narrowing the source.
    ///
    /// # Panics
    /// Panics if the settings define another standalone source.
    #[must_use]
    pub fn data_source(mut self, source: impl DataSourceConfiguration<Context>) -> Self {
        let settings = source.configure(
            self.data_source
                .map_or_default(|exposure| exposure.settings),
        );
        assert!(
            settings.name.is_none()
                && settings.attributes.is_none()
                && settings.list.is_none()
                && settings.records.is_none()
                && settings.record_title_attribute.is_none()
                && settings.create.is_none()
                && settings.update.is_none()
                && settings.delete.is_none(),
            "configure the provider on the resource"
        );
        self.data_source = Some(Exposure {
            settings,
            read: |resource, context| Box::pin(resource.source_data(context)),
        });
        self
    }

    async fn source_data(&self, context: &Context) -> laravel::Result<Value> {
        if !context.request().authenticated().await? {
            return Err(laravel::abort(401));
        }
        self.check_scope(context)?;
        let request = DataRequest::from_request(context.request())?;
        let reads = &self.enabled_data_source().or_abort(404)?.reads;
        if let Some(key) = &request.key {
            if !reads.record || !self.query.has_record() {
                return Err(laravel::abort(404));
            }
            let mut fields = self.source_fields(context, true).await?;
            fields.restrict(reads.record_fields().as_deref());
            let selected = request.select_attributes(&fields.names().collect::<Vec<_>>())?;
            fields
                .offered
                .retain(|field| selected.contains(&field.field.name));
            let record = self.raw_record(context, key, true).await?.or_abort(404)?;
            return Ok(
                json!({"record":data_record(&self.project_source(context,record,&fields).await?)}),
            );
        }
        let name = request.list.as_deref();
        if !name.map_or(self.list.is_some() && reads.has_default_list(), |name| {
            reads.lists.contains(&name)
        }) {
            return Err(laravel::abort(404));
        }
        let mut query = self.paginate(context).narrowed_by(reads);
        if let Some(name) = name {
            query = query.list(name);
        }
        let selection = query.source_selection(Some(&request), None).await?;
        let fields = &selection.fields;
        let title = self
            .record_title_attribute
            .map(|field| field.name)
            .filter(|name| fields.names().any(|field| field == *name));
        if let Some(keys) = request.option_labels {
            let size = selection.list.sizes.iter().copied().max().unwrap_or(10);
            if keys.len() as u64 > size {
                return Err(invalid_selection("optionLabels"));
            }
            let mut input = options(1, size, Some(keys));
            input.list_name = request.list;
            let (rows, _) = self.query.load(context, input, Some(self)).await?;
            let mut labels = Map::new();
            for record in rows {
                let row = self.project_source(context, record, fields).await?;
                labels.insert(row.key.clone(), label(&row, title).into());
            }
            return Ok(json!({"optionLabels":labels}));
        }
        if request.has_options && request.option_search.is_some() && title.is_none() {
            return Ok(json!({"options":[],"hasMore":false}));
        }
        let selected = request.select_attributes(&fields.names().collect::<Vec<_>>())?;
        let page = selection
            .load(
                self,
                context,
                json!(["data", self.slug]),
                request.has_options,
                None,
            )
            .await?;
        if request.has_options {
            let choices: Vec<_> = page
                .items()
                .iter()
                .map(|record| json!({"value":record.key,"label":label(record,title)}))
                .collect();
            return Ok(json!({"options":choices,"hasMore":page.has_more_pages()}));
        }
        let mut result = json!({});
        page.pagination.append_to(&mut result, page.page, page.size);
        if selection.list.grouping.id.is_some() {
            selection.list.grouping.append_to(&mut result);
        }
        result["records"] = Value::Array(
            page.into_items()
                .into_iter()
                .map(|mut row| {
                    row.attributes
                        .retain(|name, _| selected.contains(&name.as_str()));
                    data_record(&row)
                })
                .collect(),
        );
        Ok(result)
    }
}

impl<'a> IntoFuture for Find<'a, Record<String>, Context> {
    type Output = laravel::Result<Option<Record<String>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let Some(record) = self
                .resource
                .raw_record(self.access, &self.key, true)
                .await?
            else {
                return Ok(None);
            };
            let mut fields = self.resource.source_fields(self.access, true).await?;
            fields.restrict(self.only.as_deref());
            self.resource
                .project_source(self.access, record, &fields)
                .await
                .map(Some)
        })
    }
}

impl<T: 'static> From<Arc<SourceResource>> for RegisteredResource<T> {
    fn from(resource: Arc<SourceResource>) -> Self {
        let scoped = resource.is_scoped_to_tenant && TypeId::of::<T>() != TypeId::of::<Public>();
        assert_eq!(
            resource
                .registration
                .get_or_init(|| (Arc::downgrade(&resource), scoped))
                .1,
            scoped,
            "use separate resources for tenant-scoped and non-tenant panels"
        );
        resource.validate_parent();
        Self {
            registration: Registration {
                identity: Arc::clone(&resource.identity),
                slug: resource.slug.clone(),
                route_path: resource.route_path(),
                ancestors: resource.ancestors(),
                model: TypeId::of::<Record<String>>(),
                observe_creates: None,
                #[cfg(feature = "agents")]
                record_target: |_, _| Ok(None),
                participants: BTreeMap::new(),
                register_list: |_, _, _| {},
                // A data source has no list signals; its tables poll instead.
                list_channel: None,
                pages: resource.register_pages(),
                panels: Arc::clone(&resource.pages.panels),
                global_search: None,
                is_scoped_to_tenant: resource.is_scoped_to_tenant,
                tenant_scope: None,
                definition: resource,
            },
            tenant: PhantomData,
        }
    }
}
