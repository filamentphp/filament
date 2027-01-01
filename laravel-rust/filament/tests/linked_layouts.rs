//! Independent singular relationships through the form HTTP API.
#![cfg(feature = "database")]

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::{CreateAction, EditAction};
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::persistence::{ModelPersistence, Operation};
use filament::resources::{Attribute, Resource};
use filament::schemas::{Component, Fieldset, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::Application;
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, MorphTo, MorphType, Users, model, morph};
use laravel::testing::prelude::*;
use laravel::{auth, db};
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

db::migrations!(fn migrations = "tests/fixtures/linked_layouts");

#[model]
#[derive(Default, auth::Authenticatable)]
struct User {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

#[model]
struct Individual {
    id: u64,
    name: String,
}

#[model(morph = "company")]
struct Organization {
    id: u64,
    name: Option<String>,
}

#[morph]
enum Customer {
    Individual(Individual),
    Organization(Organization),
}

#[model]
struct Order {
    id: u64,
    title: String,
    customer_id: Option<u64>,
    recipient_name: Option<String>,
    buyer_id: Option<u64>,
    buyer_type: Option<MorphType<Customer>>,
    #[belongs_to]
    customer: BelongsTo<Option<Individual>>,
    #[belongs_to(foreign_key = "recipient_name", owner_key = "name")]
    recipient: BelongsTo<Option<Individual>>,
    #[morph_to]
    buyer: MorphTo<Option<Customer>>,
}

fn form(layout: impl Into<Component>, edit: bool) -> Form {
    let layout: Component = layout.into();
    let form = Form::new("settings")
        .protect_against_conflicts(true)
        .persistence(ModelPersistence::<Order>::new().authorize_using(|_, _| async { Ok(()) }))
        .schema((TextInput::new(Order::title), layout));
    if edit {
        form.subject(
            Subject::of::<Order>()
                .resolve_using(|_| async { Order::query().first_or_fail().await }),
        )
    } else {
        form
    }
}

fn app(form: Form) -> Application {
    common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
        .with_migrations(migrations())
        .create()
}

async fn props(app: &Application) -> Value {
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.schema")
        .unwrap()[0]["props"]
        .clone()
}

fn submit(props: &Value, state: Value) -> Value {
    let mut request = common::submit(state);
    if props["editBaseline"].is_string() {
        request["editBaseline"] = props["editBaseline"].clone();
    }
    request
}

#[laravel::test]
async fn linked_layouts_follow_the_shared_cases() -> laravel::Result<()> {
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/linked-layouts.json"))?;
    for case in cases {
        let editing = case["initial"].is_string();
        let omitted = case["omitted"] == true;
        let denied = match case["case"].as_str().unwrap() {
            "deny-create" => Some(Operation::Create),
            "deny-update" => Some(Operation::Update),
            _ => None,
        };
        let policy = ModelPersistence::<Individual>::new().authorize_using(
            move |context, operation| async move {
                let order = context.parent_subject::<Order>()?.unwrap();
                if operation == Operation::Create {
                    assert_eq!(order.customer_id, None);
                    assert_eq!(Order::find_or_fail(order.id).await?.title, "Changed");
                }
                if Some(operation) == denied {
                    return Err(laravel::abort(403));
                }
                Ok(())
            },
        );
        let section = Section::new("Customer")
            .relationship(Order::customer)
            .relationship_persistence(policy)
            .hidden(case["case"] == "hidden")
            .disabled(case["case"] == "disabled")
            .schema([TextInput::new(Individual::name).submitted(case["case"] != "excluded")]);
        let section = if omitted {
            section.relationship_condition(!editing)
        } else {
            section.relationship_condition(state("customer.name").is_filled())
        };
        let app = app(form(section, editing));
        app.scope(async || {
            if let Some(name) = case["initial"].as_str() {
                let customer = Individual::create().name(name).await?;
                Order::create()
                    .title("Original")
                    .customer_id(customer.id)
                    .await?;
            }
            let initial = props(&app).await;
            if editing && case["case"] != "hidden" {
                assert_eq!(initial["state"]["customer.name"], case["initial"], "{case}");
            }
            let input = if omitted {
                json!({"title":"Changed"})
            } else {
                json!({"title":"Changed", "customer.name":case["name"], "customer_id": 77})
            };
            let request = submit(&initial, input);
            let parent_writes = Arc::new(AtomicUsize::new(0));
            let writes = Arc::clone(&parent_writes);
            db::listen(move |query| {
                if !query.read && query.sql.contains("orders") {
                    writes.fetch_add(1, Ordering::Relaxed);
                }
            });
            let response = app.post(METHODS).json(request).await;
            if case["case"] == "update" {
                assert_eq!(parent_writes.load(Ordering::Relaxed), 1);
            }
            let order = Order::query().first().await?;
            if case["denied"] == true {
                response.assert_forbidden();
                assert_eq!(
                    order.as_ref().map(|order| order.title.as_str()),
                    editing.then_some("Original")
                );
            } else {
                response.assert_submitted();
                assert_eq!(order.as_ref().unwrap().title, "Changed");
            }
            let customers = Individual::query().get().await?;
            assert_eq!(
                customers.len(),
                usize::from(case["stored"].is_string()),
                "{case}"
            );
            assert_eq!(
                customers.first().map(|record| record.name.as_str()),
                case["stored"].as_str()
            );
            assert_eq!(
                order.and_then(|order| order.customer_id),
                (case["linked"] == true).then(|| customers[0].id)
            );
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn a_belongs_to_layout_stores_the_native_owner_key() -> laravel::Result<()> {
    let layout = Section::new("Recipient")
        .relationship(Order::recipient)
        .relationship_persistence(
            ModelPersistence::<Individual>::new().authorize_using(|_, _| async { Ok(()) }),
        )
        .relationship_condition(state("recipient.name").is_filled())
        .schema([TextInput::new(Individual::name)]);
    let app = app(form(layout, true));
    app.scope(async || {
        Order::create().title("Original").await?;
        let mut recipient_id = None;
        let mut previous = "";
        for name in ["Ada", "Grace", ""] {
            let initial = props(&app).await;
            assert_eq!(initial["state"]["recipient.name"], previous);
            let request = submit(&initial, json!({"title":"Changed", "recipient.name":name}));
            app.post(METHODS).json(request).await.assert_submitted();
            assert_eq!(
                Order::query().sole().await?.recipient_name.as_deref(),
                (!name.is_empty()).then_some(name)
            );
            let recipient = Individual::query().sole().await?;
            assert_eq!(recipient.id, *recipient_id.get_or_insert(recipient.id));
            assert_eq!(
                recipient.name,
                if name.is_empty() { previous } else { name }
            );
            previous = name;
        }
        Ok(())
    })
    .await
}

fn buyer() -> Fieldset {
    let people = ModelPersistence::<Individual>::new().authorize_using(|_, _| async { Ok(()) });
    let companies =
        ModelPersistence::<Organization>::new().authorize_using(|context, _| async move {
            let _ = context.subject::<Organization>()?;
            Ok(())
        });
    Fieldset::new("Buyer")
        .relationship_persistence((people, companies))
        .relationship(Order::buyer)
        .relationship_condition(state("buyer.name").is_filled())
        .schema([TextInput::new((Individual::name, Organization::name))])
}

#[laravel::test]
async fn only_a_missing_buyer_uses_the_morph_choice_and_unlinking_keeps_the_buyer()
-> laravel::Result<()> {
    let section = buyer().relationship_related_model(|context: Context| async move {
        assert_eq!(context.get("title"), "Company");
        Ok(MorphType::<Customer>::of::<Organization>())
    });
    let app = app(form(section, true));
    app.scope(async || {
        Order::create().title("Original").await?;
        for (title, name, previous) in [
            ("Company", "Acme", ""),
            ("Other", "Updated", "Acme"),
            ("Other", "", "Updated"),
        ] {
            let initial = props(&app).await;
            assert_eq!(initial["state"]["buyer.name"], previous);
            let request = submit(
                &initial,
                json!({"title":title, "buyer.name":name, "buyer_type":"individual", "buyer_id":7}),
            );
            app.post(METHODS).json(request).await.assert_submitted();
            let order = Order::query().sole().await?;
            let company = Organization::query().sole().await?;
            assert_eq!(order.buyer_id, (!name.is_empty()).then_some(company.id));
            assert_eq!(
                order.buyer_type,
                (!name.is_empty()).then_some(MorphType::of::<Organization>())
            );
            assert_eq!(
                company.name.as_deref(),
                Some(if name.is_empty() { "Updated" } else { name })
            );
            assert_eq!(Individual::query().count().await?, 0);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_fixed_morph_choice_can_be_removed() -> laravel::Result<()> {
    let layout = buyer().relationship_related_model(MorphType::<Customer>::of::<Individual>());
    for (section, create) in [
        (layout.clone(), true),
        (layout.clone().without_relationship_related_model(), false),
        (
            layout.relationship_related_model(|_| async { Ok(None::<MorphType<Customer>>) }),
            false,
        ),
    ] {
        let app = app(form(section, false));
        app.scope(async || {
            app.post(METHODS)
                .json(common::submit(json!({"title":"Order", "buyer.name":"Ada"})))
                .await
                .assert_submitted();
            assert_eq!(Order::query().sole().await?.buyer_id.is_some(), create);
            assert_eq!(Individual::query().count().await?, u64::from(create));
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn an_excluded_layout_overrides_child_submission_opt_ins() -> laravel::Result<()> {
    for hidden in [true, false] {
        let layout = buyer()
            .hidden(hidden)
            .disabled(!hidden)
            .relationship_condition(false)
            .schema([TextInput::new(Individual::name)
                .submitted_when_hidden(true)
                .submitted_when_disabled(true)]);
        let app = app(form(layout, true));
        app.scope(async || {
            let customer = Individual::create().name("Ada").await?;
            Order::create().title("Order").buyer(&customer).await?;
            let request = submit(
                &props(&app).await,
                json!({"title":"Changed", "buyer.name":"Grace"}),
            );
            app.post(METHODS).json(request).await.assert_submitted();
            assert_eq!(Order::query().sole().await?.buyer_id, Some(customer.id));
            assert_eq!(Individual::query().sole().await?.name, "Ada");
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn create_and_edit_actions_keep_the_linked_save_with_custom_parent_savers()
-> laravel::Result<()> {
    let create = CreateAction::<Order>::new()
        .using(|_, order| async move { order.set(Order::title, "Created".to_owned()).await });
    let edit = EditAction::<Order>::new().using(|_, mut order, _| async move {
        order.update().title("Edited").await?;
        Ok(order)
    });
    let orders = Resource::<_, User>::new(Order::query)
        .form((
            TextInput::new(Order::title),
            buyer().relationship_related_model(MorphType::<Customer>::of::<Individual>()),
        ))
        .actions([&create, &edit]);
    let page = Page::route("/{record}").content([orders.action("edit").unwrap()]);
    let panel = Panel::new("admin")
        .pages([Page::new("new").content([orders.action("create").unwrap()])])
        .resources([orders.pages([("view", page)])]);
    let app = common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    let user = User {
        id: 1,
        ..User::default()
    };
    app.scope(async || {
        let mut path = "/admin/new".to_owned();
        for (action, title, name) in [("create", "Created", "Ada"), ("edit", "Edited", "Grace")] {
            let opened = app
                .post(&path)
                .acting_as(&user)
                .json(common::call(
                    action,
                    "prepareSurface",
                    json!({"surface":"modal"}),
                    json!({}),
                ))
                .await
                .assert_ok()
                .json();
            let mut request = common::call(
                "form",
                "submit",
                json!({}),
                json!({"title":"Order", "buyer.name":name}),
            );
            if action == "edit" {
                let form = &opened["result"]["schema"][0]["props"];
                assert_eq!(form["state"]["buyer.name"], "Ada");
                request["editBaseline"] = form["editBaseline"].clone();
            }
            app.post(&path)
                .acting_as(&user)
                .json(common::call(
                    action,
                    "applySurface",
                    json!({"surface":"modal", "key":"modal", "request":request}),
                    json!({}),
                ))
                .await
                .assert_ok();
            let order = Order::query().sole().await?;
            let person = Individual::query().sole().await?;
            assert_eq!(order.title, title);
            assert_eq!(order.buyer_id, Some(person.id));
            assert_eq!(person.name, name);
            path = format!("/admin/orders/{}", order.id);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_edit_action_cannot_read_a_buyer_without_both_link_columns() -> laravel::Result<()> {
    for allowed in [
        Attribute::new(Order::buyer_id),
        Attribute::new(Order::buyer_type),
    ] {
        let edit = EditAction::<Order>::new();
        let policy = ModelPersistence::<Individual>::new()
            .authorize_using(|_, _| async { Err(laravel::abort(403)) });
        let section = buyer().relationship_persistence((
            policy,
            ModelPersistence::<Organization>::new().authorize_using(|_, _| async { Ok(()) }),
        ));
        let orders = Resource::<_, User>::new(Order::query)
            .attributes([Attribute::new(Order::title), allowed])
            .form((TextInput::new(Order::title), section))
            .actions([&edit]);
        let page = Page::route("/{record}").content([orders.action("edit").unwrap()]);
        let panel = Panel::new("admin").resources([orders.pages([("view", page)])]);
        let app = common::configure([panel])
            .with_auth(|auth, _| {
                auth.session::<Users<User>>();
            })
            .with_migrations(migrations())
            .create();
        let user = User {
            id: 1,
            ..User::default()
        };
        app.scope(async || {
            let person = Individual::create().name("Ada").await?;
            let order = Order::create().title("Original").buyer(&person).await?;
            app.post(format!("/admin/orders/{}", order.id))
                .acting_as(&user)
                .json(common::call(
                    "edit",
                    "prepareSurface",
                    json!({"surface":"modal"}),
                    json!({}),
                ))
                .await
                .assert_not_found();
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn shared_fields_require_one_column_name_and_distinct_models() {
    for (field, problem) in [
        (
            TextInput::new((Individual::name, Organization::id)),
            "same column name",
        ),
        (
            TextInput::new((Individual::name, Individual::id)),
            "distinct models",
        ),
        (
            TextInput::new((Individual::name, Individual::name)),
            "distinct models",
        ),
    ] {
        let error = app(form(buyer().schema([field]), false))
            .boot()
            .await
            .expect_err("invalid shared column")
            .to_string();
        assert!(error.contains(problem), "{error}");
    }
}

#[laravel::test]
async fn a_stale_edit_cannot_follow_a_replaced_morph_link() -> laravel::Result<()> {
    let app = app(form(buyer(), true));
    app.scope(async || {
        let person = Individual::create().name("Ada").await?;
        let company = Organization::create().name("Acme").await?;
        let mut order = Order::create().title("Original").buyer(&person).await?;
        let request = submit(
            &props(&app).await,
            json!({"title":"Changed", "buyer.name":"Grace"}),
        );
        order.update().buyer(&company).await?;

        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
        assert_eq!(Order::query().sole().await?.title, "Original");
        assert_eq!(Individual::query().sole().await?.name, "Ada");
        assert_eq!(
            Organization::query().sole().await?.name.as_deref(),
            Some("Acme")
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_explicit_null_unlinks_without_deleting() -> laravel::Result<()> {
    let mapping = ModelPersistence::<Order>::new()
        .authorize_using(|_, _| async { Ok(()) })
        .mutate_data_before_save_using(|_, mut data| async move {
            data.insert("buyer".to_owned(), Value::Null);
            Ok(data)
        });
    let app = app(form(buyer(), true).persistence(mapping));
    app.scope(async || {
        let person = Individual::create().name("Ada").await?;
        Order::create().title("Original").buyer(&person).await?;
        let request = submit(
            &props(&app).await,
            json!({"title":"Changed", "buyer.name":"Grace"}),
        );
        app.post(METHODS).json(request).await.assert_submitted();
        let order = Order::query().sole().await?;
        assert_eq!(order.buyer_id, None);
        assert_eq!(order.buyer_type, None);
        assert_eq!(Individual::query().sole().await?.name, "Ada");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn linked_reads_must_pass_the_related_policy() -> laravel::Result<()> {
    let layout = Section::new("Customer")
        .relationship(Order::customer)
        .relationship_persistence(ModelPersistence::<Individual>::new().authorize_using(
            |_, operation| async move {
                assert_eq!(operation, Operation::Read);
                Err(laravel::abort(403))
            },
        ))
        .schema([TextInput::new(Individual::name)]);
    let app = app(form(layout, true));
    app.scope(async || {
        let person = Individual::create().name("Ada").await?;
        Order::create()
            .title("Original")
            .customer_id(person.id)
            .await?;
        app.get(PAGE).await.assert_forbidden();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn silently_rejected_links_roll_back_both_inserts() -> laravel::Result<()> {
    let layout = Section::new("Customer")
        .relationship(Order::customer)
        .relationship_persistence(
            ModelPersistence::<Individual>::new().authorize_using(|_, _| async { Ok(()) }),
        )
        .schema([TextInput::new(Individual::name)]);
    let app = common::configure([
        Panel::new("admin").pages([Page::new("settings").content([form(layout, false)])])
    ])
    .with_env("DATABASE_URL", "sqlite::memory:")
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        db::query!("CREATE TRIGGER ignore_link BEFORE UPDATE OF customer_id ON orders BEGIN SELECT RAISE(IGNORE); END")
            .statement()
            .await?;
        app.post(METHODS)
            .json(common::submit(json!({"title":"Order", "customer.name":"Ada"})))
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure")
            .assert_json_missing_path("submitted");
        assert_eq!(Order::query().count().await?, 0);
        assert_eq!(Individual::query().count().await?, 0);
        Ok(())
    }).await
}

#[laravel::test]
async fn linked_records_require_their_own_authorizers() {
    for section in [
        Section::new("Customer").relationship(Order::customer),
        Section::new("Customer")
            .relationship(Order::customer)
            .relationship_persistence(ModelPersistence::<Individual>::new()),
    ] {
        let error = app(form(section, false))
            .boot()
            .await
            .expect_err("missing authorization")
            .to_string();
        assert!(error.contains("explicit authorization"), "{error}");
    }
}
