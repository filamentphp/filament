use std::any::type_name;

use laravel::auth::Access;
use laravel::model::Model;
use serde_json::{Map, Value, json};

use super::api::{Api, Endpoint, action_path, action_results_path, is_json_api_attribute};
use super::{AttributeName, Attributes, DataSource, Resource, Rule};
use crate::actions::{ActionExposure, Exposed, HandlerKind, ResourceAbility};
use crate::forms::BoxFuture;
use crate::inspection::{Inspector, dynamic, fixed, none, resolved, unknown};
use crate::panel::inspection::ResourceExposure;
use crate::{History, Realtime};

impl<M: Model, A: 'static> Resource<M, A> {
    #[expect(
        clippy::too_many_lines,
        reason = "each fact reads a different part of the resource"
    )]
    pub(super) async fn inspection_facts(
        &self,
        inspector: &Inspector,
        exposure: &ResourceExposure<'_>,
    ) -> laravel::Result<Map<String, Value>> {
        let view_any = match (&self.view_any, inspector.caller::<A>()) {
            (Some(authorize), Some(caller)) => Some(authorize(caller)),
            _ => None,
        };
        let mut access = Map::new();
        access.insert(
            "viewAny".to_owned(),
            decided(
                "authorize_resource_using() callback",
                self.view_any.is_some(),
                view_any,
            )
            .await,
        );
        access.insert(
            "view".to_owned(),
            decided(
                "authorize_record_using() callback",
                self.view.is_some(),
                None,
            )
            .await,
        );
        access.insert("query".to_owned(), self.query_fact());
        if inspector.panel.has_tenancy() {
            access.insert(
                "tenant".to_owned(),
                if exposure.is_scoped_to_tenant {
                    fixed("scoped")
                } else {
                    none()
                },
            );
        }

        let api = self.enabled_api();
        let base = format!("/{}", self.slug);
        let endpoints = api.map_or_else(Vec::new, |api| api.routes(&base, self.list.is_some()));
        let placements = exposure.placements;
        // The panel registers the data route only for an enabled data source.
        let data = self
            .enabled_data_source()
            .zip(exposure.routes.data_source(&self.slug));
        let read = |endpoint, ui| {
            let mut facts = self.read_fact(inspector, exposure, api, &endpoints, endpoint, ui);
            if let Some((source, route)) = &data
                && let Some(data) = self.data_fact(inspector, source, route, endpoint)
            {
                facts["data"] = data;
            }
            facts
        };
        let mut reads = Map::new();
        reads.insert(
            "record".to_owned(),
            // Record pages come from routes, so callbacks can't add more.
            read(
                Endpoint::Record,
                if exposure.record_pages.is_empty() {
                    placements.ui(&[])
                } else {
                    Some(json!({"pages": exposure.record_pages}))
                },
            ),
        );
        if self.list.is_some() {
            let mut ui = placements.ui(&placements.read_pages(&self.slug, None));
            // A resource table with a default list is served to the panel without a page.
            if let Some(when) = self
                .table
                .as_ref()
                .and_then(|(table, _)| table.inspect_embeddable())
                && let Some(route) = exposure.routes.embedded_table(&self.slug)
            {
                let ui = ui.get_or_insert_with(|| json!({}));
                ui["embedded"] = json!({"route": route, "when": when});
            }
            reads.insert("list".to_owned(), read(Endpoint::List(None), ui));
        }
        let mut lists = Map::new();
        for &name in self.lists.keys() {
            lists.insert(
                name.to_owned(),
                read(
                    Endpoint::List(Some(name)),
                    placements.ui(&placements.read_pages(&self.slug, Some(name))),
                ),
            );
        }
        if !lists.is_empty() {
            reads.insert("lists".to_owned(), Value::Object(lists));
        }

        let mut facts = Map::new();
        facts.insert("model".to_owned(), json!(type_name::<M>()));
        facts.insert("access".to_owned(), Value::Object(access));
        facts.insert("reads".to_owned(), Value::Object(reads));
        facts.insert(
            "readIdentifier".to_owned(),
            if self.version.is_some() {
                dynamic("read_identifier_using() callback", None)
            } else {
                none()
            },
        );
        let (live_updates, history) = observer_facts::<M>().await;
        facts.insert("liveUpdates".to_owned(), live_updates);
        facts.insert("history".to_owned(), history);

        let actions = self.action_facts(inspector, exposure, &base).await;
        if !actions.is_empty() {
            facts.insert("actions".to_owned(), Value::Object(actions));
        }
        Ok(facts)
    }

    /// The facts of each registered action, with its routes when the API exposes it.
    async fn action_facts(
        &self,
        inspector: &Inspector,
        exposure: &ResourceExposure<'_>,
        base: &str,
    ) -> Map<String, Value> {
        let placements = exposure.placements;
        let has_api = self.enabled_api().is_some();
        let mut actions = Map::new();
        for (name, action) in self.actions.iter() {
            let ui = placements.ui(&placements.action_pages(action));
            let exposed = action
                .api
                .as_ref()
                .and_then(|api| api.downcast_ref::<Exposed<M, A>>())
                .filter(|_| has_api);
            let api = exposed.map(|exposed| ActionExposure {
                route: exposure.routes.find("POST", &action_path(base, name)),
                results: action.result_guard.as_ref().and_then(|_| {
                    exposure
                        .routes
                        .find("GET", &action_results_path(base, name))
                }),
                input: exposed.description.input_fact(action),
            });
            let policy = match action.handler_kind {
                Some(HandlerKind::BuiltIn(_, ability) | HandlerKind::Using(ability)) => {
                    Some(self.policy_fact(ability, inspector).await)
                }
                _ => None,
            };
            let facts = action
                .inspection_facts(inspector, ui, api, policy, self.version.is_some())
                .await;
            actions.insert(name.clone(), Value::Object(facts));
        }
        actions
    }

    /// Compares the resource's query with the model's own, compiling both without running them.
    fn query_fact(&self) -> Value {
        #[expect(
            clippy::disallowed_methods,
            reason = "inspection compiles the model's own query to compare it, without running it"
        )]
        let model = laravel::model::__query::<M>();
        let restricted = match ((self.query)().to_sql(), model.to_sql()) {
            (Ok(query), Ok(model)) => {
                query.text() != model.text() || query.bindings() != model.bindings()
            }
            _ => true,
        };
        if restricted {
            return unknown(format!(
                "The query function of [{}] restricts records in code.",
                self.slug
            ));
        }
        if self.scopes.is_empty() {
            none()
        } else {
            dynamic("modify_query_using() callback", None)
        }
    }

    fn read_fact(
        &self,
        inspector: &Inspector,
        exposure: &ResourceExposure<'_>,
        api: Option<&Api<A>>,
        endpoints: &[(String, Endpoint)],
        read: Endpoint,
        ui: Option<Value>,
    ) -> Value {
        let mut facts = Map::new();
        if let Some(ui) = ui {
            facts.insert("ui".to_owned(), ui);
        }
        if let Some(api) = api
            && let Some((path, _)) = endpoints.iter().find(|(_, endpoint)| *endpoint == read)
            && let Some(route) = exposure.routes.find("GET", path)
        {
            let mut facts_api = Map::new();
            facts_api.insert("route".to_owned(), json!(route));
            facts_api.insert(
                "attributes".to_owned(),
                self.attribute_facts(inspector, api, read),
            );
            if let Endpoint::List(name) = read
                && api.reads.has_list_modifier(name)
            {
                let source = if name.is_some() {
                    "modify_list_using() callback"
                } else {
                    "default_list() callback"
                };
                facts_api.insert("modifyList".to_owned(), dynamic(source, None));
            }
            facts.insert("api".to_owned(), Value::Object(facts_api));
        }
        Value::Object(facts)
    }

    /// The attributes a read can return over the API, each with the rule that may allow reading
    /// it, without running the rules unless they resolve for the caller.
    fn attribute_facts(&self, inspector: &Inspector, api: &Api<A>, read: Endpoint) -> Value {
        let (attributes, table) = self.readable_attributes();
        let Some(declared) = attributes.map_or_else(|| Some(Vec::new()), Attributes::declared::<M>)
        else {
            return unknown("attributes() selects the attributes in a callback.");
        };
        let (only, caps) = match read {
            Endpoint::Record => (
                api.record_fields::<M>()
                    .map_or_else(|_| Some(Vec::new()), |fields| fields.as_deref().map(names)),
                [None, None],
            ),
            Endpoint::List(name) => (
                self.list_only(api, name),
                [api.reads.only.as_deref(), api.reads.route_only(name)],
            ),
        };
        let allows = |fields: Option<&Vec<&str>>, name: &str| {
            fields.is_none_or(|fields| fields.contains(&name))
        };
        let caller = inspector.caller::<A>();
        let mut facts = Map::new();
        for (name, group, attribute) in declared {
            if name.contains('.')
                || table.is_some_and(|table| table.has_aggregate(name))
                || !is_json_api_attribute(name)
                || !allows(only.as_ref(), name)
                || !caps.iter().all(|cap| allows(cap.map(names).as_ref(), name))
            {
                continue;
            }
            if let Some(readable) = readable_fact(group, attribute, caller) {
                facts.insert(name.to_owned(), json!({"readable": readable}));
            }
        }
        Value::Object(facts)
    }

    /// The `data` fact of a read the data source publishes: its route, the values it may
    /// return and whether a callback adjusts its list. Runs no list or attribute callbacks.
    fn data_fact(
        &self,
        inspector: &Inspector,
        source: &DataSource<A>,
        route: &str,
        read: Endpoint,
    ) -> Option<Value> {
        let published = match read {
            Endpoint::Record => source.reads.record,
            Endpoint::List(None) => source.reads.has_default_list(),
            Endpoint::List(Some(name)) => source.reads.lists.contains(&name),
        };
        if !published {
            return None;
        }
        let mut facts = Map::new();
        facts.insert("route".to_owned(), json!(route));
        facts.insert(
            "attributes".to_owned(),
            self.data_attribute_facts(inspector, source, read),
        );
        if let Endpoint::List(name) = read
            && source.reads.has_list_modifier(name)
        {
            facts.insert(
                "modifyList".to_owned(),
                dynamic("data source list callback", None),
            );
        }
        Some(Value::Object(facts))
    }

    /// The values a data source read may return, each with the rule that may allow reading it:
    /// the attribute cases and related `only()` values the resource lets callers read, narrowed
    /// by the list's own `only()` and then the source's.
    fn data_attribute_facts(
        &self,
        inspector: &Inspector,
        source: &DataSource<A>,
        read: Endpoint,
    ) -> Value {
        let declared = match &self.attributes {
            Some(attributes) => match attributes.declared::<M>() {
                Some(declared) => Some(declared),
                None => return unknown("attributes() selects the attributes in a callback."),
            },
            None => None,
        };
        let only = match read {
            Endpoint::Record => source.reads.record_fields(),
            Endpoint::List(_) => source.reads.only.clone(),
        };
        let only = only.as_deref().map(names);
        let paths: Vec<_> = only
            .iter()
            .flatten()
            .copied()
            .filter(|name| name.contains('.'))
            .collect();
        // Related values need the relationships, which inspection doesn't resolve from a callback.
        let relationships = match &self.relationships {
            Some(rule) => rule.1.as_ref(),
            None => None,
        };
        if !paths.is_empty() && self.relationships.is_some() && relationships.is_none() {
            return unknown("relationships() lists the relationships in a callback.");
        }
        let paths = paths.into_iter().filter(|path| {
            relationships.is_some_and(|relationships| relationships.allows_path(path))
        });
        let cases = self
            .attribute_cases
            .as_ref()
            .map_or(&[][..], |cases| cases.names());
        // A data source ignores the selection a list infers from the table.
        let list_only = match read {
            Endpoint::Record => None,
            Endpoint::List(name) => self.list_layers(name).ok().and_then(|(named, default)| {
                named
                    .into_iter()
                    .chain(default)
                    .find_map(|list| list.only.as_deref())
                    .map(names)
            }),
        };
        // A fixed default list narrows its values, as it does a request's.
        let route_only = match read {
            Endpoint::List(None) => source.reads.route_only(None).map(names),
            _ => None,
        };
        let allows = |fields: Option<&Vec<&str>>, name: &str| {
            fields.is_none_or(|fields| fields.contains(&name))
        };
        let (_, table) = self.readable_attributes();
        let caller = inspector.caller::<A>();
        let mut facts = Map::new();
        for name in cases.iter().copied().chain(paths) {
            if facts.contains_key(name)
                || table.is_some_and(|table| table.has_aggregate(name))
                || !allows(list_only.as_ref(), name)
                || !allows(route_only.as_ref(), name)
                || !allows(only.as_ref(), name)
            {
                continue;
            }
            // Without declared attributes, the resource doesn't restrict any value.
            let readable = match &declared {
                None => Some(none()),
                Some(declared) => declared
                    .iter()
                    .find(|(declared, ..)| *declared == name)
                    .and_then(|(_, group, attribute)| readable_fact(group, attribute, caller)),
            };
            if let Some(readable) = readable {
                facts.insert(name.to_owned(), json!({"readable": readable}));
            }
        }
        Value::Object(facts)
    }

    /// The fields a list selects, as the list's own settings or its table's columns choose them.
    fn list_only(&self, api: &Api<A>, name: Option<&str>) -> Option<Vec<&'static str>> {
        let (named, default) = self.list_layers(name).ok()?;
        if let Some(only) = named
            .into_iter()
            .chain(default)
            .find_map(|list| list.only.as_deref())
        {
            return Some(names(only));
        }
        let (table, _) = default.and(self.table.as_ref())?;
        let mut fields = names(table.defaults.only.as_deref()?);
        if let Some(route) = api.reads.route_only(name) {
            fields.extend(names(route));
        }
        Some(fields)
    }

    async fn policy_fact(&self, ability: ResourceAbility, inspector: &Inspector) -> Value {
        match ability {
            ResourceAbility::Create => {
                let decision = match (&self.create, inspector.caller::<A>()) {
                    (Some(authorize), Some(caller)) => Some(authorize(caller)),
                    _ => None,
                };
                decided(
                    "authorize_create_using() callback",
                    self.create.is_some(),
                    decision,
                )
                .await
            }
            ResourceAbility::Delete => {
                decided(
                    "authorize_delete_using() callback",
                    self.delete.is_some(),
                    None,
                )
                .await
            }
        }
    }
}

/// The `liveUpdates` and `history` facts: whether realtime and record history observe the model.
async fn observer_facts<M: Model>() -> (Value, Value) {
    let observed = laravel::container::resolve::<Realtime>()
        .await
        .is_ok_and(|realtime| realtime.is_observing::<M>());
    let history = laravel::container::resolve::<History>().await.ok();
    let history = match history.as_ref().and_then(|history| history.tracking::<M>()) {
        Some(tracking) => json!({
            "fields": tracking.get_fields(),
            "withoutValues": tracking.fields_without_values(),
            "when": if tracking.has_condition() {
                dynamic("when() callback", None)
            } else {
                none()
            },
        }),
        None => none(),
    };
    (if observed { fixed(true) } else { none() }, history)
}

/// Describes an `authorize_*_using()` policy, resolved when its decision doesn't need a record.
async fn decided(source: &str, configured: bool, decision: Option<BoxFuture<'_, Access>>) -> Value {
    if !configured {
        return none();
    }
    let resolved = match decision {
        Some(decision) => resolved(decision.await.map(|access| access.allowed())),
        None => None,
    };
    dynamic(source, resolved)
}

/// The `readable` fact of an attribute and its group, or `None` when one is never readable.
/// Both must allow the read.
fn readable_fact<A>(
    group: &Rule<A, bool>,
    attribute: &Rule<A, bool>,
    caller: Option<&A>,
) -> Option<Value> {
    let fact = |rule: &Rule<A, bool>| match rule.1 {
        Some(true) => Some(none()),
        Some(false) => None,
        None => Some(dynamic(
            "readable() callback",
            caller.map(|caller| Value::Bool((rule.0)(caller))),
        )),
    };
    let group = fact(group)?;
    let attribute = fact(attribute)?;
    if group == none() {
        return Some(attribute);
    }
    if attribute == none() {
        return Some(group);
    }
    let resolved = match (group.get("resolved"), attribute.get("resolved")) {
        (Some(group), Some(attribute)) => Some(Value::Bool(
            group == &Value::Bool(true) && attribute == &Value::Bool(true),
        )),
        _ => None,
    };
    Some(dynamic(
        format!(
            "{} and {}",
            group["source"].as_str()?,
            attribute["source"].as_str()?
        ),
        resolved,
    ))
}

fn names(fields: &[AttributeName]) -> Vec<&'static str> {
    fields.iter().map(|field| field.name).collect()
}
