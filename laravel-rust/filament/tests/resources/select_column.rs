use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::forms::{SelectOption, SelectOptions};
use filament::tables::{Column, SelectColumn, Table, TextColumn};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::auth::Access;
use laravel::db;
use laravel::model::{BelongsTo, model};
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use laravel::{Enum, OrAbort};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::{common, table_app};

#[model]
struct Agent {
    id: u64,
    name: String,
    team: String,
    active: bool,
}

#[model]
struct Ticket {
    id: u64,
    subject: String,
    status: String,
    /// A dependency that responses leave out still fills the cell's state.
    #[serde(skip)]
    team: String,
    agent: Option<String>,
    assignee_id: Option<u64>,
    locked: bool,
    #[belongs_to]
    assignee: BelongsTo<Option<Agent>>,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum TicketAttribute {
    Status,
    Agent,
}

impl Attributes for TicketAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Status => Attribute::new(Ticket::status)
                .label("Ticket status")
                .options([
                    ("open", "Open"),
                    ("pending", "Pending"),
                    ("closed", "Closed"),
                ])
                .authorize_update(|context: Context| async move {
                    let ticket = context.subject::<Ticket>()?.or_abort(404)?;
                    Ok(if ticket.locked {
                        Access::deny("Locked.")
                    } else {
                        Access::allow()
                    })
                }),
            Self::Agent => Attribute::new(Ticket::agent)
                .depends_on([Ticket::team])
                .options(|context: Context| async move {
                    let team = context.state().get_string("team").unwrap_or_default();
                    Ok(Agent::query()
                        .filter(Agent::team.eq(team))
                        .get()
                        .await?
                        .into_iter()
                        .map(|agent| SelectOption::new(agent.id.to_string(), agent.name))
                        .collect())
                }),
        }
    }
}

async fn seed() -> laravel::Result<()> {
    for (id, name, team, active) in [
        (1, "Ada", "billing", true),
        (2, "Grace", "billing", false),
        (3, "Linus", "support", true),
    ] {
        db::table("agents")
            .insert(db::values! { id: id, name: name, team: team, active: active })
            .await?;
    }
    for (id, subject, status, team, agent, assignee) in [
        (7, "Refund", "open", "billing", "1", Some(1)),
        (8, "Login", "pending", "support", "3", None),
    ] {
        db::table("tickets")
            .insert(db::values! {
                id: id,
                subject: subject,
                status: status,
                team: team,
                agent: agent,
                assignee_id: assignee,
                locked: false,
            })
            .await?;
    }
    Ok(())
}

fn tickets<const N: usize>(columns: [Column; N]) -> Application {
    let mut all: Vec<Column> = vec![TextColumn::new(Ticket::subject).into()];
    all.extend(columns);
    let table = Table::new()
        .key("tickets")
        .query(Ticket::query())
        .columns(all);
    table_app(Panel::new("admin").pages([Page::new("settings").content([table])]))
}

fn call(app: &Application, method: &str, arguments: Value) -> TestRequest {
    app.post(common::PAGE)
        .json(common::call("tickets", method, arguments, json!({})))
}

#[laravel::test]
async fn saves_a_permitted_option_and_rejects_other_values() -> laravel::Result<()> {
    let app = tickets([SelectColumn::new(Ticket::status)
        .options([
            ("open", "Open"),
            ("pending", "Pending"),
            ("closed", "Closed"),
        ])
        .disable_option_when(|_, value, _| async move { Ok(value == "closed") })
        .into()]);
    app.scope(seed).await?;
    call(&app, "getRecords", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.cells.1.type", "select-column")
        .assert_json_path("result.records.0.cells.1.props.state", "open")
        .assert_json_path(
            "result.records.0.cells.1.props.options.2",
            json!({"value": "closed", "label": "Closed", "disabled": true}),
        )
        .assert_json_path(
            "result.records.0.cells.1.props.placeholder",
            "Select an option",
        );
    let edit = |input: &str| {
        call(
            &app,
            "updateTableColumnState",
            json!({"key": "7", "column": "status", "input": input}),
        )
    };
    edit("archived").await.assert_status(422);
    edit("closed").await.assert_status(422);
    app.scope(async || {
        assert_eq!(Ticket::find_or_fail(7).await?.status, "open");
        Ok::<_, laravel::Error>(())
    })
    .await?;
    edit("pending")
        .await
        .assert_ok()
        .assert_json_path("result.record.cells.1.props.state", "pending");
    app.scope(async || {
        assert_eq!(Ticket::find_or_fail(7).await?.status, "pending");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn loads_options_once_for_the_column() -> laravel::Result<()> {
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let searches = Arc::new(Mutex::new(Vec::new()));
    let recorded = Arc::clone(&searches);
    let lookups = Arc::new(Mutex::new(Vec::new()));
    let looked_up = Arc::clone(&lookups);
    let app = tickets([
        SelectColumn::new(Ticket::status)
            .options(move |_: Context| {
                counted.fetch_add(1, Ordering::Relaxed);
                async {
                    Ok(vec![
                        SelectOption::new("open", "Open"),
                        SelectOption::new("pending", "Pending"),
                    ])
                }
            })
            .into(),
        SelectColumn::new(Ticket::agent)
            .searchable_options(true)
            .options(SelectOptions::remote(move |_, search: Option<String>| {
                recorded.lock().unwrap().push(search.clone());
                async move {
                    Ok(Agent::query()
                        .get()
                        .await?
                        .into_iter()
                        .filter(|agent| {
                            search
                                .as_ref()
                                .is_none_or(|search| agent.name.starts_with(search.as_str()))
                        })
                        .map(|agent| SelectOption::new(agent.id.to_string(), agent.name))
                        .collect())
                }
            }))
            .get_option_labels_using(move |_, values: Vec<String>| {
                looked_up.lock().unwrap().push(values.clone());
                async move {
                    Ok(Agent::query()
                        .get()
                        .await?
                        .into_iter()
                        .filter(|agent| values.contains(&agent.id.to_string()))
                        .map(|agent| SelectOption::new(agent.id.to_string(), agent.name))
                        .collect())
                }
            })
            .into(),
    ]);
    app.scope(seed).await?;
    call(&app, "getRecords", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.records.1.cells.1.props.options.1.value", "pending")
        .assert_json_path("result.records.1.cells.2.props.options.2.label", "Linus");
    assert_eq!(calls.load(Ordering::Relaxed), 1);
    assert_eq!(*searches.lock().unwrap(), [None]);
    // The rows' chosen labels load together.
    assert_eq!(*lookups.lock().unwrap(), [["1", "3"]]);
    call(
        &app,
        "searchTableColumnOptions",
        json!({"key": "7", "column": "agent", "arguments": {"search": "Li"}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.0.label", "Linus");
    assert_eq!(*searches.lock().unwrap(), [None, Some("Li".to_owned())]);
    Ok(())
}

#[laravel::test]
async fn searches_and_saves_relationship_options_from_a_cell() -> laravel::Result<()> {
    let app = tickets([SelectColumn::new(Ticket::assignee_id)
        .options_relationship(Ticket::assignee, Agent::name)
        .authorize_option_using(|_, agent: Agent| async move { Ok(agent.active) })
        .searchable_options(true)
        .into()]);
    let queries = Arc::new(AtomicUsize::new(0));
    app.scope(async || {
        seed().await?;
        Ticket::find_or_fail(8)
            .await?
            .update()
            .assignee_id(Some(3))
            .await?;
        let counted = Arc::clone(&queries);
        db::listen(move |query| {
            if query.sql.contains("agents") {
                counted.fetch_add(1, Ordering::Relaxed);
            }
        });
        call(&app, "getRecords", json!({}))
            .await
            .assert_ok()
            .assert_json_path(
                "result.records.0.cells.1.props.optionLabels",
                json!({"1": "Ada"}),
            )
            .assert_json_path(
                "result.records.1.cells.1.props.optionLabels",
                json!({"3": "Linus"}),
            )
            .assert_json_path("result.records.0.cells.1.props.searchesServer", true);
        Ok::<(), laravel::Error>(())
    })
    .await?;
    // Both rows' labels load with one query.
    assert_eq!(queries.load(Ordering::Relaxed), 1);
    let labels = call(
        &app,
        "searchTableColumnOptions",
        json!({"key": "7", "column": "assignee_id", "arguments": {"search": "a", "page": 1}}),
    )
    .await
    .assert_ok()
    .json();
    let labels: Vec<_> = labels["result"]["options"]
        .as_array()
        .unwrap()
        .iter()
        .map(|option| option["label"].clone())
        .collect();
    assert_eq!(labels, [json!("Ada")]);
    let edit = |input: &str| {
        call(
            &app,
            "updateTableColumnState",
            json!({"key": "7", "column": "assignee_id", "input": input}),
        )
    };
    edit("2").await.assert_status(422);
    edit("3").await.assert_ok();
    app.scope(async || {
        assert_eq!(Ticket::find_or_fail(7).await?.assignee_id, Some(3));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn takes_options_dependencies_and_update_access_from_an_attribute() -> laravel::Result<()> {
    let app = tickets([
        SelectColumn::from_attribute(TicketAttribute::Status).into(),
        SelectColumn::from_attribute(TicketAttribute::Agent).into(),
    ]);
    app.scope(seed).await?;
    let page = call(&app, "getRecords", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.columns.1.label", "Ticket status")
        .json();
    let labels = |row: usize| -> Vec<Value> {
        page["result"]["records"][row]["cells"][2]["props"]["options"]
            .as_array()
            .unwrap()
            .iter()
            .map(|option| option["label"].clone())
            .collect()
    };
    assert_eq!(labels(0), [json!("Ada"), json!("Grace")]);
    assert_eq!(labels(1), [json!("Linus")]);
    let edit = |column: &str, input: &str| {
        call(
            &app,
            "updateTableColumnState",
            json!({"key": "7", "column": column, "input": input}),
        )
    };
    edit("agent", "3").await.assert_status(422);
    edit("agent", "2").await.assert_ok();

    app.scope(async || {
        for id in [7, 8] {
            let mut ticket = Ticket::find_or_fail(id).await?;
            ticket.update().locked(true).await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    call(&app, "getRecords", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.cells.1.props.disabled", true);
    edit("status", "closed").await.assert_forbidden();
    Ok(())
}
