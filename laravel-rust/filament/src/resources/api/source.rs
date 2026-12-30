use laravel::OrAbort;
use serde_json::{Map, Value, json};

use super::{
    ApiConfiguration, ApiResource, Endpoint, Exposure, Write, is_json_api_attribute, open_api,
};
use crate::Context;
use crate::forms::BoxFuture;
use crate::inspection::Inspector;
use crate::panel::inspection::ResourceExposure;
use crate::resources::Record;
use crate::resources::source::SourceResource;
use crate::tables::Caller;

impl SourceResource {
    /// Publishes authenticated JSON:API reads and explicitly enabled writes.
    #[must_use]
    pub fn api(mut self, api: impl ApiConfiguration<Context>) -> Self {
        let mut settings = api.configure(self.api.map_or_default(|exposure| exposure.settings));
        settings.reads.record &= self.query.reads.record;
        self.api = Some(Exposure {
            settings,
            access: |context| Box::pin(async move { Ok(Caller::Borrowed(context)) }),
            read: |resource, context, endpoint| Box::pin(resource.read(context, context, endpoint)),
            write: |resource, context, _, operation| {
                Box::pin(resource.write_source_api(context, operation))
            },
            describe: |resource, context, panel, _, routes| {
                Box::pin(resource.source_paths(context, panel, routes))
            },
        });
        self
    }

    pub(crate) fn source_write_fields(
        &self,
        operation: Write,
    ) -> Option<&[crate::resources::AttributeName]> {
        let api = self.enabled_api()?;
        match operation {
            Write::Create => api.create_only.as_deref(),
            Write::Update => api.update_only.as_deref(),
            Write::Delete => None,
        }
    }

    pub(crate) async fn source_result(
        &self,
        context: &Context,
        record: Record<String>,
    ) -> laravel::Result<Option<Value>> {
        let api = self.enabled_api().or_abort(404)?;
        if !api.reads.record
            || !self.can_view_any(context).await?
            || !self.can_view(context, &record).await?
        {
            return Ok(None);
        }
        let mut fields = self.source_fields(context, true).await?;
        fields.restrict(api.reads.record_fields().as_deref());
        let projected = self.project_source(context, record, &fields).await?;
        Ok(Some(serde_json::to_value(
            self.api_object(projected, None),
        )?))
    }

    async fn source_paths(
        &self,
        context: &Context,
        panel: &str,
        routes: Vec<(String, Endpoint)>,
    ) -> laravel::Result<Map<String, Value>> {
        let mut paths = Map::new();
        self.check_scope(context)?;
        if !self.can_view_any(context).await? {
            return Ok(paths);
        }
        let api = self.enabled_api().or_abort(404)?;
        for (path, endpoint) in routes {
            let (operation, fields, list) = match endpoint {
                Endpoint::Record => {
                    let mut fields = self.source_fields(context, true).await?;
                    fields.restrict(api.reads.record_fields().as_deref());
                    ("show".to_owned(), fields, None)
                }
                Endpoint::List(name) => {
                    let mut query = self.paginate(context).narrowed_by(&api.reads);
                    if let Some(name) = name {
                        query = query.list(name);
                    }
                    let selected = query.source_selection(None, None).await?;
                    (
                        name.map_or_else(|| "index".to_owned(), |name| format!("lists.{name}")),
                        selected.fields,
                        Some((selected.list, selected.mode)),
                    )
                }
            };
            let mut properties = Map::new();
            for field in fields.offered {
                let name = field.field.name;
                if is_json_api_attribute(name) {
                    let schema = match api.attribute_schemas.get(name) {
                        Some((_, schema)) => schema.clone(),
                        None => {
                            open_api::inferred_schema(field.case.as_deref(), None, context).await?
                        }
                    };
                    properties.insert(name.to_owned(), schema);
                }
            }
            let mode = list.as_ref().map(|(_, mode)| *mode);
            let grouped = list
                .as_ref()
                .is_some_and(|(list, _)| !list.grouping.groups.is_empty());
            let parameters = open_api::parameters(
                &path,
                &self.slug,
                &properties,
                list,
                |_| None,
                context,
                context,
            )
            .await?;
            let responses = open_api::responses(
                &self.slug,
                &properties,
                mode,
                grouped,
                self.version.is_some(),
            );
            paths.insert(path,json!({"get":{"operationId":format!("{panel}.{}.{operation}",self.slug),"parameters":parameters,"responses":responses}}));
        }
        Ok(paths)
    }
}

impl ApiResource for SourceResource {
    fn write_path(&self, _: &crate::actions::Action) -> String {
        format!("/{}", self.slug)
    }

    fn validate_source(&self) {
        assert!(
            self.query.has_default_list()
                || self.list.is_none() && self.lists.is_empty() && self.table.is_none(),
            "a source resource list requires records() and an enabled source list"
        );
        if let Some(api) = self.enabled_api() {
            for operation in api.writes(true) {
                assert!(
                    operation == Write::Delete || self.attributes.is_some(),
                    "API writes require source attributes"
                );
                assert!(
                    self.supports(operation),
                    "unsupported data source operation: {operation:?}"
                );
            }
        }
    }

    fn facts<'a>(
        &'a self,
        _: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>> {
        Box::pin(async move {
            let mut facts = Map::new();
            facts.insert("slug".to_owned(), json!(self.slug));
            facts.insert("source".to_owned(), json!(self.query.name));
            facts.insert(
                "scopedToTenant".to_owned(),
                json!(exposure.is_scoped_to_tenant),
            );
            Ok(facts)
        })
    }
}
