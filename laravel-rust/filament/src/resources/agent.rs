use std::any::type_name;
use std::collections::HashSet;

use laravel::OrAbort;
use laravel::model::Model;
use serde::Serialize;
use serde_json::{Value, json};

use super::Resource;
use crate::agents::Source;
use crate::collaboration::audience::record_target;
use crate::forms::BoxFuture;
use crate::panel::auth::digest;
use crate::{Context, Page};

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) fn task_version(&self, access: &A, model: &M) -> laravel::Result<String> {
        // Include native columns omitted by model serialization.
        let columns = M::META
            .columns
            .iter()
            .map(|column| format!("{:?}", (column.value)(model)))
            .collect::<Vec<_>>();
        Ok(digest(serde_json::to_vec(&(
            columns,
            self.read_identifier(access, model)?,
        ))?))
    }

    pub(super) fn bind_agent<'a>(
        context: &'a Context,
        page: &'a Page,
    ) -> BoxFuture<'a, (Context, Value)> {
        Box::pin(async move {
            let slug = context.resource_slug().or_abort(404)?;
            let (context, target) = if page.slug().contains("{record}") {
                let resource = context.panel.resource::<M, A>(slug)?;
                let access =
                    resource.table_access.expect("registered resource page")(context).await?;
                let key = context.page_record_key::<M>()?;
                let record = resource
                    .find_viewable(&access, key, false)
                    .await?
                    .or_abort(404)?;
                let bound = context.for_record(Some(record));
                let target = record_target::<M>(&bound, slug)?.or_abort(404)?;
                (bound, target)
            } else {
                (context.clone(), Value::Null)
            };
            Ok((context, json!([type_name::<M>(), target])))
        })
    }

    pub(super) fn populate_agent_source<'a>(
        context: &'a Context,
        page: &'a Page,
        source: &'a mut Source,
    ) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            let slug = context.resource_slug().or_abort(404)?;
            let resource = context.panel.resource::<M, A>(slug)?;
            let record = context.subject::<M>()?;
            if let (Some(options), Some(model)) = (&mut source.tasks, &record) {
                let access =
                    resource.table_access.expect("registered resource page")(context).await?;
                options.record = Some((
                    resource.task_version(&access, model)?,
                    resource.actions.clone(),
                ));
            }
            let ancestors = resource.ancestors();
            for participants in std::iter::once(&mut source.participants).chain(
                source
                    .tasks
                    .as_mut()
                    .map(|options| &mut options.participants),
            ) {
                for member in participants.values() {
                    // Middleware access cannot be assumed to represent another participant.
                    let Some(user) = member.user.downcast_ref::<A>() else {
                        participants.clear();
                        break;
                    };
                    // Access to a nested record requires access to each of its parents.
                    if !super::parent::allows_participant(context, &ancestors, &member.user).await?
                        || !resource.can_view_any(user).await?
                        || (record.is_some()
                            && resource
                                .find_viewable(user, context.page_record_key::<M>()?, false)
                                .await?
                                .is_none())
                    {
                        participants.clear();
                        break;
                    }
                }
            }
            if let Some(settings) = &page.agent_context {
                let access =
                    resource.table_access.expect("registered resource page")(context).await?;
                if let Some(model) = record {
                    let defaults = settings.record.defaults.resolve(context).await?;
                    let mut fields = settings.record.optional.resolve(context).await?;
                    fields.extend_from_slice(&defaults);
                    if !fields.is_empty() {
                        let read = resource
                            .find(&access, M::META.key.get(&model).clone())
                            .only(fields)
                            .await?
                            .or_abort(404)?;
                        for (name, value) in read.attributes {
                            let is_default = defaults.iter().any(|field| field.name == name);
                            source.attribute("record", &name, value, is_default)?;
                        }
                    }
                }
                if let Some((keys, fields)) = &settings.selection {
                    let keys: Vec<M::Key> = serde_json::from_value(keys.resolve(context).await?)?;
                    let fields = fields.resolve(context).await?;
                    let list = resource.paginate(&access).prepare(None).await?;
                    let mut seen = HashSet::new();
                    for key in keys {
                        if !seen.insert(key.clone()) {
                            continue;
                        }
                        let Some(model) = list.query.clone().find(key.clone()).await? else {
                            continue;
                        };
                        let Some(read) = resource.find(&access, key).only(fields.clone()).await?
                        else {
                            continue;
                        };
                        list.checked(&model)?;
                        if !read.attributes.is_empty() {
                            let names = read
                                .attributes
                                .keys()
                                .cloned()
                                .collect::<Vec<_>>()
                                .join(", ");
                            let id = serde_json::to_value(read.key)?;
                            let id = id.as_str().map_or_else(|| id.to_string(), str::to_owned);
                            source.attribute(
                                "selection",
                                &format!("#{id}: {names}"),
                                Value::Object(read.attributes),
                                false,
                            )?;
                        }
                    }
                }
            }
            Ok(())
        })
    }
}
