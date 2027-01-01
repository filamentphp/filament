use std::sync::{Arc, Mutex};

use filament::actions::{Action, ActionGroup, ActionGroupItem};
use filament::forms::{Form, Radio, Select, SelectOption, SelectOptions, TextInput};
use filament::infolists::TextEntry;
use filament::query_builder::{BooleanConstraint, DateConstraint, NumberConstraint};
use filament::resources::filters::{QueryBuilder, SelectFilter, TernaryFilter};
use filament::resources::{
    Attribute as ResourceAttribute, AttributeName, DataSource, Record, RecordList, Resource,
};
use filament::schemas::{Breakpoint, HeadingLevel, Method, Modal, Span, Text};
use filament::tables::{
    CheckboxColumn, ColorColumn, Column, ColumnGroup, Direction, Filters, FiltersLayout, Grid,
    Group, HeaderActions, HeaderActionsPosition, Heading, IconColumn, ImageColumn, Pagination,
    Panel, RecordActionsPosition, SelectColumn, Split, Stack, Table, TextColumn, Toolbar,
    ToolbarActions,
};
use filament::{
    Attribute, Attributes, Color, Context, FontFamily, FontWeight, HasLabel, Heroicon,
    IconPosition, IconSize, Page, TextSize,
};
use laravel::pagination::Paginator;
use laravel::str::Str;
use laravel::validation::Rule;
use laravel::{Enum, OrAbort};
use serde::de::IgnoredAny;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

pub fn countries() -> Resource<Record<String>, Context> {
    Resource::from_source(
        DataSource::new("countries")
            .list(
                RecordList::new()
                    .searchable(["name"])
                    .sorts(["name"])
                    .paginated([1, 2]),
            )
            .records(|_, options| async move {
                let mut rows: Vec<_> = [
                    ("hidden", "Australia", "Oceania"),
                    ("007", "Canada", "Americas"),
                    ("0", "Japan", "Asia"),
                ]
                .into_iter()
                .filter(|(_, name, _)| {
                    options
                        .list
                        .search
                        .as_ref()
                        .is_none_or(|term| name.contains(term))
                })
                .map(|(key, name, region)| {
                    Record::new(
                        key.to_owned(),
                        [("name", json!(name)), ("region", json!(region))],
                    )
                })
                .collect();
                if options.list.direction == Direction::Desc {
                    rows.reverse();
                }
                Ok(rows)
            }),
    )
    .attributes([
        ResourceAttribute::new("name").sortable(true),
        ResourceAttribute::new("region"),
    ])
    .authorize_record_using(|_: &Context, row: &Record<String>| row.key != "hidden")
    .table(|table| {
        table
            .columns([TextColumn::new("name"), TextColumn::new("region")])
            .poll(std::time::Duration::from_secs(10))
    })
}

struct StatusColumn<A> {
    column: Column<A>,
}

impl<A> StatusColumn<A> {
    fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "status-column"),
        }
    }
}

filament::column_builders!(StatusColumn);

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
pub(super) enum ShippingStatus {
    #[serde(rename = "pending")]
    AwaitingPickup,
    #[serde(rename = "sent")]
    Shipped,
}

impl HasLabel for ShippingStatus {
    fn label(&self) -> String {
        match self {
            Self::AwaitingPickup => "Awaiting pickup",
            Self::Shipped => "Shipped",
        }
        .to_owned()
    }

    fn color(&self) -> Option<Color> {
        matches!(self, Self::Shipped).then_some(Color::Success)
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Shipped).then(|| "heroicon-truck".to_owned())
    }

    fn description(&self) -> Option<String> {
        Some(
            match self {
                Self::AwaitingPickup => "Ready for the carrier to collect.",
                Self::Shipped => "On its way to the customer.",
            }
            .to_owned(),
        )
    }
}

struct Order {
    status: ShippingStatus,
    history: Vec<ShippingStatus>,
}

#[derive(Serialize, Deserialize, Enum)]
pub(super) enum OrderAttribute {
    Status,
    History,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Status => Attribute::field("status", |order: &Order| &order.status),
            Self::History => Attribute::field("history", |order: &Order| &order.history)
                .options(ShippingStatus::VARIANTS),
        }
    }
}

pub(super) fn enum_presentation() -> Page {
    Page::new("enum-presentation").content((
        Table::new()
            .key("orders")
            .list(RecordList::new().groups([Group::new("status").collapsible(true)]))
            .collapsed_groups_by_default(true)
            .columns([
                TextColumn::from_attribute(OrderAttribute::Status)
                    .badge(true)
                    .toggleable(true)
                    .sortable(true),
                TextColumn::from_attribute(OrderAttribute::History),
                TextColumn::new("reference")
                    .state("A42")
                    .toggleable(true)
                    .toggled_hidden_by_default(true),
            ])
            .reorderable_columns(true)
            .filters([SelectFilter::new("status").options(ShippingStatus::VARIANTS)])
            .records(|_, options| async move {
                let mut orders = vec![
                    Record::new(
                        "first".to_owned(),
                        [
                            ("status", json!(ShippingStatus::AwaitingPickup)),
                            ("history", json!([ShippingStatus::AwaitingPickup])),
                        ],
                    ),
                    Record::new(
                        "second".to_owned(),
                        [
                            ("status", json!(ShippingStatus::Shipped)),
                            ("history", json!(ShippingStatus::VARIANTS)),
                        ],
                    ),
                ];
                if let Some(status) = options.filters.get("status") {
                    orders.retain(|order| order.attributes["status"] == *status);
                }
                if options.grouping.as_deref() == Some("status") {
                    orders.sort_by_key(|order| {
                        order.attributes["status"].as_str().unwrap().to_owned()
                    });
                    if matches!(options.grouping_direction, Direction::Desc) {
                        orders.reverse();
                    }
                }
                Ok(orders)
            }),
        TextEntry::from_attribute(OrderAttribute::Status)
            .state(json!(ShippingStatus::Shipped))
            .badge(true),
        TextEntry::from_attribute(OrderAttribute::History).state(json!(ShippingStatus::VARIANTS)),
        Form::new("edit").schema((
            Radio::new("delivery").options(ShippingStatus::VARIANTS),
            Select::from_attribute(OrderAttribute::Status),
        )),
    ))
}

pub(super) fn approvals() -> Page {
    let reports = Arc::new(Mutex::new(vec![
        Record::new(
            "r7".to_owned(),
            [("name", json!("Travel")), ("approved", json!(false))],
        ),
        Record::new(
            "r9".to_owned(),
            [("name", json!("Supplies")), ("approved", json!(true))],
        ),
    ]));
    let append = |suffix: &'static str| {
        let reports = Arc::clone(&reports);
        move |context: Context, _: bool| {
            let reports = Arc::clone(&reports);
            async move {
                let record = context.subject::<Record<String>>()?.or_abort(404)?;
                let mut reports = reports.lock().unwrap();
                let report = reports
                    .iter_mut()
                    .find(|report| report.key == record.key)
                    .unwrap();
                let name = report.attributes["name"].as_str().unwrap();
                report.attributes["name"] = json!(format!("{name}{suffix}"));
                Ok(())
            }
        }
    };
    let save = Arc::clone(&reports);
    Page::new("approvals").content([Table::new()
        .key("reports")
        .columns((
            TextColumn::new("name"),
            CheckboxColumn::new("approved")
                .disabled(|context: Context| async move { Ok(context.column_state() == true) })
                .rules([Rule::accepted()])
                .before_state_updated(append(" reviewed"))
                .update_state_using(move |context, state| {
                    let reports = Arc::clone(&save);
                    async move {
                        let record = context.subject::<Record<String>>()?.or_abort(404)?;
                        let mut reports = reports.lock().unwrap();
                        let report = reports
                            .iter_mut()
                            .find(|report| report.key == record.key)
                            .unwrap();
                        report.attributes["approved"] = json!(state);
                        Ok(())
                    }
                })
                .after_state_updated(append(" and saved")),
        ))
        .records(move |_, _| {
            let records = reports.lock().unwrap().clone();
            async move { Ok(records) }
        })])
}

pub(super) fn ticket_desk() -> Page {
    const AGENTS: [(&str, &str); 3] = [("1", "Ada"), ("2", "Grace"), ("3", "Linus")];
    let tickets = Arc::new(Mutex::new(vec![
        Record::new(
            "t1".to_owned(),
            [
                ("subject", json!("Refund")),
                ("status", json!("open")),
                ("agent", json!("1")),
            ],
        ),
        Record::new(
            "t2".to_owned(),
            [
                ("subject", json!("Login")),
                ("status", json!("closed")),
                ("agent", Value::Null),
            ],
        ),
    ]));
    let save = |name: &'static str| {
        let tickets = Arc::clone(&tickets);
        move |context: Context, state: Option<String>| {
            let tickets = Arc::clone(&tickets);
            async move {
                let record = context.subject::<Record<String>>()?.or_abort(404)?;
                let mut tickets = tickets.lock().unwrap();
                let ticket = tickets
                    .iter_mut()
                    .find(|ticket| ticket.key == record.key)
                    .unwrap();
                ticket.attributes[name] = json!(state);
                Ok(())
            }
        }
    };
    Page::new("ticket-desk").content([Table::new()
        .key("tickets")
        .columns((
            TextColumn::new("subject"),
            SelectColumn::new("status")
                .options([
                    ("open", "Open"),
                    ("pending", "Pending"),
                    ("closed", "Closed"),
                ])
                .disable_option_when(|_, value, _| async move { Ok(value == "closed") })
                .selectable_placeholder(false)
                .disabled(|context: Context| async move {
                    let record = context.subject::<Record<String>>()?.or_abort(404)?;
                    Ok(record.attributes["status"] == "closed")
                })
                .update_state_using(save("status")),
            SelectColumn::new("agent")
                .searchable_options(true)
                .options(SelectOptions::remote(
                    |_, search: Option<String>| async move {
                        let search = search.map(|search| search.to_lowercase());
                        Ok(AGENTS
                            .into_iter()
                            .filter(|(_, name)| {
                                search
                                    .as_ref()
                                    .is_none_or(|search| name.to_lowercase().contains(search))
                            })
                            .map(SelectOption::from)
                            .collect())
                    },
                ))
                .get_option_labels_using(|_, values: Vec<String>| async move {
                    Ok(AGENTS
                        .into_iter()
                        .filter(|(value, _)| values.iter().any(|chosen| chosen == value))
                        .map(SelectOption::from)
                        .collect())
                })
                .update_state_using(save("agent")),
        ))
        .records(move |_, _| {
            let records = tickets.lock().unwrap().clone();
            async move { Ok(records) }
        })])
}

pub(super) fn header() -> Page {
    let create = Action::new("create")
        .schema([TextInput::new("name").required(true)])
        .action(Method::write(|context, data: Value| async move {
            assert!(context.table_filters().is_none());
            Ok(data["name"].clone())
        }));
    let refresh = Action::new("refresh")
        .access_table_filters(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            Ok(context
                .table_filters()
                .unwrap()
                .get("status")
                .cloned()
                .unwrap_or_else(|| json!("all")))
        }));
    Page::new("table-header").content([Table::new()
        .key("tasks")
        .heading("Open tasks")
        .heading_level(HeadingLevel::H3)
        .description(|_: Context| async { Ok("Tasks awaiting review.".to_owned()) })
        .columns([TextColumn::new("name"), TextColumn::new("status")])
        .records(|_, _| async {
            Ok(vec![Record::new(
                "t7".to_owned(),
                [("name", "Oak".into()), ("status", "open".into())],
            )])
        })
        .filters([SelectFilter::new("status").options([("open", "Open"), ("closed", "Closed")])])
        .header_actions([create])
        .header_actions_position(HeaderActionsPosition::Bottom)
        .toolbar_actions([ActionGroup::new("tools").actions([refresh])])
        .header(|_: Context| async {
            Ok((
                Toolbar::new((Heading::new(), HeaderActions::new())).align_between(),
                Text::new("Review queue"),
            ))
        })
        .footer([Toolbar::new((ToolbarActions::new(), Pagination::new()))])])
}

pub(super) fn record_actions() -> Page {
    let edit = Action::new("edit")
        .disabled(|context: Context| async move {
            Ok(context.subject::<Record<String>>()?.or_abort(404)?.key == "p2")
        })
        .schema([TextInput::new("name").required(true)])
        .fill_form(|context: Context| async move {
            Ok(context
                .subject::<Record<String>>()?
                .or_abort(404)?
                .attributes
                .clone())
        })
        .action(Method::write(|context, data: Value| async move {
            let record = context.subject::<Record<String>>()?.or_abort(404)?;
            Ok(format!("{}:{}", record.key, data["name"].as_str().unwrap()))
        }));
    let archive = Action::new("archive")
        .hidden(|context: Context| async move {
            Ok(context.subject::<Record<String>>()?.or_abort(404)?.key == "p2")
        })
        .requires_confirmation(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            let record = context.subject::<Record<String>>()?.or_abort(404)?;
            Ok(record.attributes["name"].clone())
        }));
    Page::new("record-actions").content([Table::new()
        .key("projects")
        .columns([TextColumn::new("name")])
        .records(|_, _| async {
            Ok(vec![
                Record::new("p.7".to_owned(), [("name", "Oak".into())]),
                Record::new("p2".to_owned(), [("name", "Ash".into())]),
            ])
        })
        .record_actions([
            ActionGroupItem::from(edit),
            ActionGroup::new("more").actions([archive]).into(),
        ])
        .record_actions_position(RecordActionsPosition::BeforeColumns)
        .record_action("edit")])
}

pub(super) fn cell_targets() -> Page {
    let change_status = Action::new("changeStatus")
        .requires_confirmation(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            let record = context.subject::<Record<String>>()?.or_abort(404)?;
            Ok(format!(
                "Changed {}",
                record.attributes["number"].as_str().unwrap()
            ))
        }));
    Page::new("cell-targets").content([Table::new()
        .key("orders")
        .columns([
            TextColumn::new("number"),
            TextColumn::new("customer")
                .url(|_, record: Record<String>| async move {
                    Ok(record
                        .attributes
                        .get("customer")
                        .and_then(Value::as_str)
                        .map(|customer| format!("/customers/{customer}")))
                })
                .open_url_in_new_tab(true),
            TextColumn::new("status")
                .hidden(|_, record: Option<Record<String>>| async move {
                    Ok(record.is_some_and(|record| record.key == "o2"))
                })
                .action(change_status),
            TextColumn::new("notes").url("/notes").disabled_click(true),
            TextColumn::new("secret")
                .url("/secret")
                .toggleable(true)
                .toggled_hidden_by_default(true),
        ])
        .records(|_, _| async {
            Ok(vec![
                Record::new(
                    "o1".to_owned(),
                    [
                        ("number", "1001".into()),
                        ("customer", "Ada".into()),
                        ("status", "Open".into()),
                        ("notes", "Rush".into()),
                        ("secret", "x".into()),
                    ],
                ),
                Record::new(
                    "o2".to_owned(),
                    [
                        ("number", "1002".into()),
                        ("customer", Value::Null),
                        ("status", "Paid".into()),
                        ("notes", "None".into()),
                        ("secret", "y".into()),
                    ],
                ),
            ])
        })
        .record_url(
            |_, record: Record<String>| async move { Ok(format!("/orders/{}", record.key)) },
        )])
}

pub(super) fn live_tasks() -> Page {
    Page::new("live-tasks").content([Table::new()
        .key("tasks")
        .subject_key("tasks.7")
        .realtime(true)
        .columns([TextColumn::new("name")])
        .paginated([1])
        .records(|_, options| async move {
            let rows = if options.page == 1 {
                vec![Record::new("a".to_owned(), [("name", "Review".into())])]
            } else {
                Vec::new()
            };
            Ok(Paginator::new(rows, 1, 1, options.page))
        })])
}

pub(super) fn record_styles() -> Page {
    Page::new("record-styles").content([Table::new()
        .key("tasks")
        .columns([TextColumn::new("name")])
        .records(|_, _| async {
            Ok(
                [("t1", "Oak", "overdue", true), ("t2", "Ash", "open", false)]
                    .into_iter()
                    .map(|(key, name, status, archived)| {
                        Record::new(
                            key.to_owned(),
                            [
                                ("name", json!(name)),
                                ("status", json!(status)),
                                ("archived", json!(archived)),
                            ],
                        )
                    })
                    .collect::<Vec<_>>(),
            )
        })
        .record_color(|_, record: Record<String>| async move {
            Ok((record.attributes["status"] == "overdue").then_some(Color::Danger))
        })
        .record_description(|_, record: Record<String>| async move {
            Ok((record.attributes["status"] == "overdue").then(|| "Overdue".to_owned()))
        })
        .record_classes(|_, record: Record<String>| async move {
            Ok([
                ("task-row", true),
                ("task-archived", record.attributes["archived"] == true),
            ])
        })
        .extra_record_attributes([("data-replaced", "true")])
        .extra_record_attributes(|_, record: Record<String>| async move {
            let status = record.attributes["status"].as_str().unwrap_or_default();
            Ok([
                ("class".to_owned(), json!(format!("row-{status}"))),
                ("data-status".to_owned(), json!(status)),
            ])
        })
        .merge_extra_record_attributes([("title", "Task")])
        .striped(true)])
}

pub(super) fn layout() -> Page {
    Page::new("table-layout").content((
        Table::new()
            .key("projects")
            .column_manager(true)
            .columns((
                Split::new((
                    Stack::new([
                        TextColumn::new("name").sortable(true),
                        TextColumn::new("owner")
                            .visible_from(Breakpoint::Sm)
                            .toggleable(true)
                            .toggled_hidden_by_default(true),
                    ])
                    .space(1)
                    .align_end(),
                    TextColumn::new("status").grow(false),
                ))
                .from(Breakpoint::Md),
                Panel::new([Grid::new([(Breakpoint::Md, 3)])
                    .schema([
                        TextColumn::new("notes").column_span([(Breakpoint::Md, Span::Count(2))]),
                        TextColumn::new("tasks"),
                    ])
                    .hidden_from(Breakpoint::Xl)])
                .collapsed(|_, record: Record<String>| async move { Ok(record.key == "p7") })
                .hidden(|_, record: Option<Record<String>>| async move {
                    Ok(record.is_some_and(|record| record.key == "p9"))
                }),
                Stack::new([TextColumn::new("secret")
                    .sortable(true)
                    .searchable(true)
                    .searchable_is_individual(true)])
                .hidden(true),
            ))
            .records(|_, _| async {
                Ok([
                    ("p7", "Oak", "Ada", "Open", "Call", 3),
                    ("p8", "Pine", "Grace", "Open", "Email", 2),
                    ("p9", "Yew", "Lin", "Closed", "Private", 1),
                ]
                .into_iter()
                .map(|(key, name, owner, status, notes, tasks)| {
                    Record::new(
                        key.to_owned(),
                        [
                            ("name", json!(name)),
                            ("owner", json!(owner)),
                            ("status", json!(status)),
                            ("notes", json!(notes)),
                            ("tasks", json!(tasks)),
                        ],
                    )
                })
                .collect::<Vec<_>>())
            })
            .record_url(|_, record: Record<String>| async move {
                Ok(format!("/projects/{}", record.key))
            }),
        Table::new()
            .key("mobile")
            .stacked_on_mobile(true)
            .columns([
                TextColumn::new("name").hidden_from(Breakpoint::Lg),
                TextColumn::new("owner").visible_from(
                    |_, record: Option<Record<String>>| async move {
                        Ok(record.is_none().then_some(Breakpoint::Md))
                    },
                ),
            ])
            .records(|_, _| async {
                Ok(vec![Record::new(
                    "p7".to_owned(),
                    [("name", json!("Oak")), ("owner", json!("Ada"))],
                )])
            }),
    ))
}

pub(super) fn filters() -> Page {
    Page::new("table-filters").content([Table::new()
        .key("orders")
        .columns([TextColumn::new("status"), TextColumn::new("channel")])
        .filters([
            SelectFilter::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .default("open"),
            SelectFilter::new("channel")
                .label("Sales channel")
                .options([("online", "Online"), ("store", "Store")]),
        ])
        .filters_layout(FiltersLayout::AboveContent)
        .filters_form_columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
        .filters_trigger_action(|action| {
            action
                .button()
                .label("Refine")
                .modal(Modal::new().slide_over(true))
        })
        .header((
            Filters::new().names(["status"]),
            Toolbar::new([Filters::new()
                .modal()
                .columns(2)
                .trigger_action(|action| action.label("Channels"))]),
        ))
        .defer_filters(false)
        .hidden_filter_indicators(true)
        .records(|_, options| async move {
            let mut orders = vec![
                Record::new(
                    "a".to_owned(),
                    [("status", "closed".into()), ("channel", "store".into())],
                ),
                Record::new(
                    "b".to_owned(),
                    [("status", "open".into()), ("channel", "online".into())],
                ),
            ];
            orders.retain(|order| {
                options
                    .filters
                    .iter()
                    .all(|(name, value)| order.attributes.get(name) == Some(value))
            });
            Ok(orders)
        })])
}

pub(super) fn select_filters() -> Page {
    Page::new("table-select-filters").content([Table::new()
        .key("orders")
        .columns([TextColumn::new("status")])
        .filters([SelectFilter::new("status").multiple(true).options([
            ("open", "Open"),
            ("closed", "Closed"),
            ("draft", "Draft"),
        ])])
        .records(|_, options| async move {
            let mut orders = vec![
                Record::new("a".to_owned(), [("status", "open".into())]),
                Record::new("b".to_owned(), [("status", "closed".into())]),
                Record::new("c".to_owned(), [("status", "draft".into())]),
            ];
            if let Some(Value::Array(statuses)) = options.filters.get("status") {
                orders.retain(|order| {
                    order
                        .attributes
                        .get("status")
                        .is_some_and(|status| statuses.contains(status))
                });
            }
            Ok(orders)
        })])
}

pub(super) fn dates() -> Page {
    Page::new("table-dates").content([Table::new()
        .key("orders")
        .columns([TextColumn::new("placed_on"), TextColumn::new("placed_at")])
        .filters([QueryBuilder::new().constraints([
            DateConstraint::new("placed_on").nullable(true),
            DateConstraint::new("placed_at")
                .time(true)
                .timezone("Europe/Chisinau"),
        ])])
        // Each record key describes one rule, including those in a nested group, as the records
        // callback receives it.
        .records(|_, options| async move {
            let rules = options
                .filters
                .get("queryBuilder")
                .and_then(|group| group["rules"].as_array())
                .into_iter()
                .flatten()
                .flat_map(|rule| match rule["rules"].as_array() {
                    Some(rules) => rules.clone(),
                    None => vec![rule.clone()],
                });
            Ok(rules
                .map(|rule| {
                    let key = if rule["month"].is_null() {
                        let bound = |side: &str| {
                            rule["range"][side].as_str().unwrap_or_default().to_owned()
                        };
                        format!("range|{}|{}", bound("from"), bound("until"))
                    } else {
                        format!("month|{}", rule["month"])
                    };
                    Record::new(key, Vec::<(String, Value)>::new())
                })
                .collect::<Vec<_>>())
        })])
}

pub(super) fn booleans() -> Page {
    Page::new("table-booleans").content([Table::new()
        .key("projects")
        .columns([
            TextColumn::new("is_archived"),
            TextColumn::new("is_featured"),
        ])
        .filters([QueryBuilder::new().constraints([
            BooleanConstraint::new("is_archived").label("Archived"),
            BooleanConstraint::new("is_featured")
                .label("Featured")
                .nullable(true),
        ])])
        // Each record key describes one rule, including those in a nested group, as the records
        // callback receives it.
        .records(|_, options| async move {
            let rules = options
                .filters
                .get("queryBuilder")
                .and_then(|group| group["rules"].as_array())
                .into_iter()
                .flatten()
                .flat_map(|rule| match rule["rules"].as_array() {
                    Some(rules) => rules.clone(),
                    None => vec![rule.clone()],
                });
            Ok(rules
                .map(|rule| {
                    let value = rule.get("value").map_or_else(String::new, Value::to_string);
                    let key = format!(
                        "{}|{}|{value}",
                        rule["attribute"].as_str().unwrap_or_default(),
                        rule["operator"].as_str().unwrap_or_default(),
                    );
                    Record::new(key, Vec::<(String, Value)>::new())
                })
                .collect::<Vec<_>>())
        })])
}

pub(super) fn numbers() -> Page {
    Page::new("table-numbers").content([Table::new()
        .key("orders")
        .columns([TextColumn::new("total"), TextColumn::new("items")])
        .filters([QueryBuilder::new().constraints([
            NumberConstraint::new("total").nullable(true),
            NumberConstraint::new("items").integer(true),
        ])])
        // Each record key describes one rule's validated numbers, including those in a nested
        // group, as the records callback receives them.
        .records(|_, options| async move {
            let rules = options
                .filters
                .get("queryBuilder")
                .and_then(|group| group["rules"].as_array())
                .into_iter()
                .flatten()
                .flat_map(|rule| match rule["rules"].as_array() {
                    Some(rules) => rules.clone(),
                    None => vec![rule.clone()],
                });
            Ok(rules
                .map(|rule| {
                    let settings: Vec<_> = rule["settings"]
                        .as_object()
                        .into_iter()
                        .flatten()
                        .map(|(_, value)| value.to_string())
                        .collect();
                    let operator = rule["operator"].as_str().unwrap_or_default();
                    let key = format!("{operator}|{}", settings.join("|"));
                    Record::new(key, Vec::<(String, Value)>::new())
                })
                .collect::<Vec<_>>())
        })])
}
pub(super) fn ternary() -> Page {
    Page::new("table-ternary").content([Table::new()
        .key("users")
        .columns([
            TextColumn::new("is_featured"),
            TextColumn::new("email_verified_at"),
        ])
        .filters([
            TernaryFilter::new("is_featured").label("Featured"),
            TernaryFilter::new("email_verified_at")
                .nullable()
                .label("Email verification")
                .placeholder("All users")
                .true_label("Verified users")
                .false_label("Not verified users"),
        ])
        // The record key lists each filter value as the records callback receives it.
        .records(|_, options| async move {
            let mut values: Vec<_> = options
                .filters
                .iter()
                .map(|(name, value)| format!("{name}={value}"))
                .collect();
            values.sort();
            let key = if values.is_empty() {
                "none".to_owned()
            } else {
                values.join("&")
            };
            Ok(vec![Record::new(key, Vec::<(String, Value)>::new())])
        })])
}

pub(super) fn page() -> Page {
    Page::new("tables").title("Tables").content([Table::new()
        .key("recent")
        .columns((
            TextColumn::new("name").label("Project"),
            StatusColumn::new("status").label(""),
            TextColumn::new("owner.name").state("Ada"),
            TextColumn::new("tasks_count").state(2),
        ))
        .records(|_, _| async {
            Ok(vec![Record::new(
                "p7".to_owned(),
                [("name", "Oak".into()), ("status", "open".into())],
            )])
        })
        .record_url(
            |_, record: Record<String>| async move { Ok(format!("/projects/{}", record.key)) },
        )])
}

pub(super) fn color_columns() -> Page {
    Page::new("color-columns").content([Table::new()
        .key("labels")
        .columns([
            ColorColumn::new("color")
                .copyable(true)
                .copy_message("Color copied")
                .copyable_state(|context: Context| async move {
                    Ok(context
                        .column_state()
                        .as_str()
                        .unwrap_or_default()
                        .to_uppercase())
                }),
            ColorColumn::new("palette")
                .separator(",")
                .wrap(true)
                .tooltip(|context: Context| async move {
                    Ok(format!(
                        "Swatch {}",
                        context.column_state().as_str().unwrap_or_default()
                    ))
                })
                .copyable(|context: Context| async move {
                    Ok(context
                        .column_state()
                        .as_str()
                        .is_some_and(|color| color.starts_with('#')))
                }),
            ColorColumn::new("accent")
                .placeholder("No accent")
                .empty_tooltip("Pick an accent"),
        ])
        .records(|_, _| async {
            Ok(vec![
                Record::new(
                    "bug".to_owned(),
                    [
                        ("color", json!(" #ef4444 ")),
                        ("palette", json!("#ef4444,rgb(0 0 0),,hsl(0 0% 100%)")),
                        ("accent", Value::Null),
                    ],
                ),
                Record::new(
                    "feature".to_owned(),
                    [
                        ("color", json!("not a color")),
                        ("palette", Value::Null),
                        ("accent", json!("oklch(70% 0.1 200)")),
                    ],
                ),
                Record::new(
                    "chore".to_owned(),
                    [
                        ("color", json!(" ")),
                        ("palette", json!(" , ")),
                        ("accent", json!(false)),
                    ],
                ),
            ])
        })])
}

pub(super) fn text_columns() -> Page {
    Page::new("text-columns").content([Table::new()
        .key("invoices")
        .columns([
            TextColumn::new("number")
                .copyable(true)
                .copy_message("Number copied")
                .font_family(FontFamily::Mono)
                .weight(FontWeight::Medium),
            TextColumn::new("customer")
                .requires(["email"])
                .description(|context: Context| async move {
                    let record = context.column_record().expect("the row");
                    Ok(record.attributes["email"]
                        .as_str()
                        .unwrap_or_default()
                        .to_owned())
                })
                .placeholder("Guest"),
            TextColumn::new("total").money("eur").money_divide_by(100),
            TextColumn::new("due_at")
                .date()
                .date_time_tooltip()
                .date_time_tooltip_format("%Y-%m-%d %H:%M")
                .timezone("America/New_York"),
            TextColumn::new("notes")
                .limit(10)
                .wrap(true)
                .line_clamp(2)
                .placeholder("No notes"),
            TextColumn::new("tags")
                .separator(",")
                .badge(true)
                .list_with_line_breaks(true)
                .limit_list(1)
                .expandable_limited_list(true)
                .color(|context: Context| async move {
                    Ok(if context.column_state() == "urgent" {
                        Color::Danger
                    } else {
                        Color::Gray
                    })
                }),
            TextColumn::new("lines").bulleted(true).limit_list(1),
            TextColumn::new("status")
                .format_state_using(|_, state: Value| async move {
                    Ok(state.as_str().unwrap_or_default().upper_first())
                })
                .copyable(true)
                .copyable_state(|context: Context| async move {
                    Ok(format!(
                        "#{}",
                        context.column_state().as_str().unwrap_or_default()
                    ))
                }),
            TextColumn::new("summary").markdown(true),
            TextColumn::new("reference")
                .state("A42")
                .icon("heroicon-o-check")
                .icon_color(Color::Success)
                .icon_position(IconPosition::After)
                .size(TextSize::Large)
                .tooltip("Reference")
                .description_above("Draft")
                .description_above("Internal")
                .description("Reviewed"),
        ])
        .records(|_, _| async {
            Ok(vec![
                Record::new(
                    "inv-1".to_owned(),
                    [
                        ("number", json!("INV-1")),
                        ("customer", json!("Northwind")),
                        ("email", json!("billing@northwind.test")),
                        ("total", json!(123_456)),
                        ("due_at", json!("2026-03-04 05:06:07")),
                        ("notes", json!("The quick brown fox jumps")),
                        ("tags", json!("urgent,net30")),
                        ("lines", json!(["Design", "Hosting"])),
                        ("status", json!("draft")),
                        ("summary", json!("**Bold**")),
                    ],
                ),
                Record::new(
                    "inv-2".to_owned(),
                    [
                        ("number", json!("INV-2")),
                        ("customer", Value::Null),
                        ("email", json!("guest@example.test")),
                        ("total", json!(0)),
                        ("due_at", Value::Null),
                        ("notes", json!("   ")),
                        ("tags", Value::Null),
                        ("lines", json!([])),
                        ("status", json!("paid")),
                        ("summary", Value::Null),
                    ],
                ),
            ])
        })])
}

pub(super) fn column_layout() -> Page {
    Page::new("column-layout").content([Table::new()
        .key("invoices")
        .columns((
            TextColumn::new("number").width(120).wrap_header(true),
            TextColumn::new("status")
                .width("1%")
                .vertically_align_start(),
            ColumnGroup::new("Amounts")
                .columns([
                    TextColumn::new("subtotal").align_end(),
                    TextColumn::new("tax")
                        .align_end()
                        .toggleable(true)
                        .toggled_hidden_by_default(true),
                    TextColumn::new("total").align_end().grow(true),
                ])
                .align_center()
                .wrap_header(true),
            TextColumn::new("risk")
                .align_center()
                .header_tooltip("Score from 0 to 100"),
            ColumnGroup::new("Internal").columns([TextColumn::new("margin").hidden(true)]),
        ))
        .reorderable_columns(true)
        .records(|_, _| async {
            Ok(vec![Record::new(
                "inv-1".to_owned(),
                [
                    ("number", json!("INV-1")),
                    ("status", json!("paid")),
                    ("subtotal", json!(100)),
                    ("tax", json!(20)),
                    ("total", json!(120)),
                    ("risk", json!(7)),
                    ("margin", json!(30)),
                ],
            )])
        })])
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
enum TaskPriority {
    High,
    Low,
}

// A color callback can't leave a value without a color, so the enum supplies it. Its labels
// are the stored values, which the shared case sends.
impl HasLabel for TaskPriority {
    fn label(&self) -> String {
        match self {
            Self::High => "high",
            Self::Low => "low",
        }
        .to_owned()
    }

    fn color(&self) -> Option<Color> {
        matches!(self, Self::High).then_some(Color::Danger)
    }
}

struct Task {
    priority: Option<TaskPriority>,
}

#[derive(Serialize, Deserialize, Enum)]
enum TaskAttribute {
    Priority,
}

impl Attributes for TaskAttribute {
    fn attribute(self) -> Attribute {
        Attribute::field("priority", |task: &Task| &task.priority).options(TaskPriority::VARIANTS)
    }
}

pub(super) fn icon_columns() -> Page {
    Page::new("icon-columns").content([Table::new()
        .key("tasks")
        .columns([
            IconColumn::new("is_done"),
            IconColumn::new("is_paid")
                .boolean(true)
                .without_true_icon()
                .false_icon(Heroicon::Clock)
                .false_color(Color::Warning),
            IconColumn::from_attribute(TaskAttribute::Priority)
                .icon(|context: Context| async move {
                    Ok(if context.column_state() == "high" {
                        Heroicon::Fire
                    } else {
                        Heroicon::Minus
                    }
                    .into())
                })
                .size(|context: Context| async move {
                    Ok(if context.column_state() == "high" {
                        IconSize::ExtraLarge
                    } else {
                        IconSize::Large
                    })
                })
                .tooltip(|context: Context| async move {
                    Ok(context
                        .column_state()
                        .as_str()
                        .unwrap_or_default()
                        .upper_first())
                })
                .placeholder("No priority"),
            IconColumn::new("checks")
                .wrap(true)
                .list_with_line_breaks(true),
            IconColumn::new("is_archived")
                .boolean(false)
                .placeholder("Never"),
        ])
        .records(|_, _| async {
            Ok(vec![
                Record::new(
                    "t-1".to_owned(),
                    [
                        ("is_done", json!(true)),
                        ("is_paid", json!(1)),
                        ("priority", json!(TaskPriority::High)),
                        ("checks", json!([true, false, null])),
                        ("is_archived", json!(false)),
                    ],
                ),
                Record::new(
                    "t-2".to_owned(),
                    [
                        ("is_done", json!(false)),
                        ("is_paid", json!("0")),
                        ("priority", json!(TaskPriority::Low)),
                        ("checks", json!([])),
                        ("is_archived", json!(true)),
                    ],
                ),
                Record::new(
                    "t-3".to_owned(),
                    [
                        ("is_done", Value::Null),
                        ("is_paid", Value::Null),
                        ("priority", Value::Null),
                        ("checks", Value::Null),
                        ("is_archived", Value::Null),
                    ],
                ),
            ])
        })])
}

pub(super) fn image_columns() -> Page {
    let team: Vec<_> = ["ada", "ben", "cy", "di"]
        .map(|name| format!("https://example.com/{name}.jpg"))
        .into();

    Page::new("image-columns").content([Table::new()
        .key("people")
        .columns((
            ImageColumn::new("avatar")
                .requires(["name"])
                .circular(true)
                .alt(|context: Context| async move {
                    let record = context.column_record().expect("the row");
                    Ok(format!(
                        "Photo of {}",
                        record.attributes["name"].as_str().unwrap_or_default()
                    ))
                })
                .tooltip("Profile photo"),
            ImageColumn::new("team")
                .circular(true)
                .stacked(true)
                .image_size(32)
                .limit(2)
                .limited_remaining_text(true)
                .limited_remaining_text_tooltip(|context: Context| async move {
                    let count = context.column_state().as_array().map_or(0, Vec::len);
                    Ok(format!("{count} people"))
                })
                .alt(|context: Context| async move {
                    let path = context.column_state().as_str().unwrap_or_default();
                    let file = path.rsplit('/').next().unwrap_or(path);
                    Ok(file.strip_suffix(".jpg").unwrap_or(file).to_owned())
                })
                .extra_img_attributes([("loading", "eager")]),
            ImageColumn::new("logo")
                .square(true)
                .wrap(true)
                .default_image_url("/images/default-logo.svg")
                .alt("Default logo"),
            ImageColumn::new("banner")
                .image_height("3rem")
                .placeholder("No banner")
                .empty_tooltip("Upload a banner"),
        ))
        .records(move |_, _| {
            let team = team.clone();
            async move {
                Ok(vec![
                    Record::new(
                        "p-1".to_owned(),
                        [
                            ("name", json!("Ada")),
                            ("avatar", json!("https://example.com/ada.jpg")),
                            ("team", json!(team)),
                            ("logo", Value::Null),
                            ("banner", Value::Null),
                        ],
                    ),
                    Record::new(
                        "p-2".to_owned(),
                        [
                            ("name", json!("Ben")),
                            ("avatar", json!("data:image/png;base64,AA==")),
                            ("team", json!([])),
                            ("logo", json!("https://example.com/logo.png")),
                            ("banner", json!(["https://example.com/a.jpg", ""])),
                        ],
                    ),
                ])
            }
        })])
}
