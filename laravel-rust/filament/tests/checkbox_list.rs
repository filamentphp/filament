//! Checkbox lists, including those that link records through a belongs-to-many relationship.
#![cfg(feature = "database")]

use crate::common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{CheckboxList, Field, Form, Repeater, SelectOption, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Breakpoint, Modal};
use filament::{
    Attribute, Attributes, Context, GridDirection, HtmlString, Page, Panel, Schema, Subject,
};
use laravel::db::{self, Builder};
use laravel::model::{BelongsToMany, model};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

db::migrations!(fn migrations = "tests/fixtures/checkbox_list");

#[model]
struct Member {
    id: u64,
    #[default]
    name: String,
    #[belongs_to_many(filter = Role::deleted_at.is_null())]
    roles: BelongsToMany<Role>,
}

#[model]
struct Role {
    id: u64,
    name: String,
    description: Option<String>,
    allowed: bool,
    active: bool,
    deleted_at: Option<Timestamp>,
}

#[model(table = "member_role")]
struct Link {
    id: u64,
    member_id: u64,
    role_id: u64,
    source: String,
}

#[model]
struct Task {
    id: u64,
    labels: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum TaskAttribute {
    Labels,
}

impl Attributes for TaskAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new(Task::labels)
            .label("Task labels")
            .options([("bug", "Bug"), ("feature", "Feature")])
    }
}

fn fixture() -> Value {
    serde_json::from_str(include_str!(
        "../../../conformance/relationship-checkbox-list.json"
    ))
    .unwrap()
}

async fn seed() -> laravel::Result<()> {
    for role in fixture()["roles"].as_array().unwrap() {
        db::table("roles")
            .insert(db::values! {
                id: role["id"].as_u64().unwrap(),
                name: role["name"].as_str().unwrap(),
                description: role["description"].as_str(),
                allowed: role["allowed"].as_bool().unwrap(),
                active: role["active"].as_bool().unwrap(),
            })
            .await?;
    }
    Ok(())
}

async fn add_roles(count: u64, allowed: bool) -> laravel::Result<()> {
    let start = Role::query().count().await? + 1;
    for id in start..start + count {
        db::table("roles")
            .insert(db::values! {
                id: id,
                name: format!("Role {id}"),
                allowed: allowed,
                active: true,
            })
            .await?;
    }
    Ok(())
}

async fn link(member_id: u64, role_ids: &[u64], source: &str) -> laravel::Result<()> {
    for id in role_ids {
        Link::create()
            .member_id(member_id)
            .role_id(*id)
            .source(source)
            .await?;
    }
    Ok(())
}

async fn links() -> Value {
    json!(
        Link::query()
            .order_by(Link::role_id.asc())
            .get()
            .await
            .unwrap()
            .into_iter()
            .map(|link| (link.role_id, link.source))
            .collect::<Vec<_>>()
    )
}

fn roles() -> CheckboxList {
    CheckboxList::new("roles")
        .relationship(Member::roles, Role::name)
        .relationship_modify_query_using(|_, query: Builder<Role>| async move {
            Ok(query.filter(Role::active.eq(true)))
        })
        .authorize_option_using(|_, record: Role| async move { Ok(record.allowed) })
        .get_option_description_from_record_using(|_, record: Role| async move {
            Ok(record.description.unwrap_or_default())
        })
        .pivot_data(fixture()["pivotData"].clone())
}

fn persistence() -> ModelPersistence<Member> {
    ModelPersistence::new().authorize_using(|_, _| async { Ok(()) })
}

const CREATE: &str = "/admin/create";

fn member_app<S: Into<Schema>>(fields: impl Fn() -> S) -> Application {
    member_app_with(fields, persistence())
}

/// Edits the first member on `/admin/settings` and creates one on `/admin/create`.
fn member_app_with<S: Into<Schema>>(
    fields: impl Fn() -> S,
    mapping: ModelPersistence<Member>,
) -> Application {
    let edit = Form::new("settings")
        .subject(
            Subject::of::<Member>()
                .resolve_using(|_| async { Member::query().first_or_fail().await }),
        )
        .persistence(mapping.clone())
        .schema(fields());
    let create = Form::new("create").persistence(mapping).schema(fields());
    common::configure([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([
            Page::new("settings").content([edit]),
            Page::new("create").content([create]),
        ])])
    .with_migrations(migrations())
    .create()
}

#[laravel::test]
async fn options_descriptions_layout_search_and_bulk_toggles_render_and_typed_values_submit() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(json!({"technologies": ["laravel", "laravel", "tailwind"], "priorities": 2}))
            })
            .schema([
                CheckboxList::new("technologies")
                    .options([
                        SelectOption::new("tailwind", "Tailwind CSS"),
                        SelectOption::new("alpine", "Alpine.js"),
                        SelectOption::new("laravel", HtmlString::new("<strong>Laravel</strong>")),
                    ])
                    .descriptions([("alpine", HtmlString::new("<em>Composes</em> behavior"))])
                    .columns([(Breakpoint::Md, 2)])
                    .columns(3)
                    .grid_direction(GridDirection::Row)
                    .searchable(true)
                    .search_prompt("Search technologies")
                    .no_search_results_message("No technologies found.")
                    .bulk_toggleable(true)
                    .min_items(1)
                    .max_items(2),
                CheckboxList::new("priorities")
                    .options([SelectOption::new(1, "Low"), SelectOption::new(2, "High")]),
                CheckboxList::new("flags")
                    .options([("a", "A")])
                    .default(["a"]),
            ]),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let form = page.prop("page.schema.0").unwrap();
    assert_eq!(
        form["props"]["state"],
        json!({"technologies": ["laravel", "tailwind"], "priorities": ["2"], "flags": ["a"]})
    );
    let field = &form["schema"][0];
    assert_eq!(field["type"], "checkbox-list");
    let props = &field["props"];
    assert_eq!(
        props["options"],
        json!([
            {"value": "tailwind", "label": "Tailwind CSS"},
            {"value": "alpine", "label": "Alpine.js"},
            {"value": "laravel", "label": {"html": "<strong>Laravel</strong>", "plain": "Laravel"}},
        ])
    );
    assert_eq!(
        props["descriptions"],
        json!({"alpine": {"html": "<em>Composes</em> behavior", "plain": "Composes behavior"}})
    );
    assert_eq!(props["columns"], json!({"md": 2, "lg": 3}));
    assert_eq!(props["gridDirection"], "row");
    assert_eq!(props["searchable"], true);
    assert_eq!(props["searchPrompt"], "Search technologies");
    assert_eq!(props["noSearchResultsMessage"], "No technologies found.");
    assert_eq!(props["bulkToggleable"], true);
    assert_eq!(
        (&props["minItems"], &props["maxItems"]),
        (&json!(1), &json!(2))
    );
    let flags = &form["schema"][2]["props"];
    assert!(flags.get("columns").is_none() && flags.get("gridDirection").is_none());

    app.post(METHODS)
        .json(common::submit(
            json!({"technologies": ["alpine"], "priorities": ["2", "1"], "flags": []}),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"technologies": ["alpine"], "priorities": [2, 1], "flags": []}))
    );
}

#[laravel::test]
async fn default_messages_resolve_in_the_request_locale() {
    let form = Form::new("settings").schema([CheckboxList::new("technologies")
        .options([("a", "A")])
        .searchable(true)
        .search_prompt(" ")
        .bulk_toggleable(true)
        .select_all_action(|action: Action| action)]);
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);

    let response = app.get(PAGE).header("X-Locale", "ar").await;
    let page = response.assert_inertia();
    let field = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(field["props"]["searchPrompt"], "ابدأ الكتابة للبحث");
    assert_eq!(
        field["props"]["noSearchResultsMessage"],
        "لا توجد خيارات مطابقة لبحثك."
    );
    assert_eq!(
        field["schema"][0]["schema"][0]["props"]["label"],
        "تحديد الكل"
    );
}

#[laravel::test]
async fn validation_rejects_disabled_unknown_and_repeated_values_and_enforces_the_limits() {
    let app = common::form_app(
        Form::new("settings").schema([
            CheckboxList::new("technologies")
                .options([
                    ("tailwind", "Tailwind CSS"),
                    ("alpine", "Alpine.js"),
                    ("laravel", "Laravel"),
                    ("livewire", "Livewire"),
                ])
                .disable_option_when(|_, value, _| async move { Ok(value == "livewire") })
                .merge_disable_option_when(|_, _, label| async move { Ok(label == "Laravel") })
                .max_items(2),
            CheckboxList::new("required")
                .options([("a", "A")])
                .required(true),
        ]),
    );

    for value in [
        json!(["livewire"]),
        json!(["laravel"]),
        json!(["unknown"]),
        json!(["tailwind", "tailwind"]),
        json!("tailwind"),
        json!({"tailwind": "tailwind"}),
        json!([1]),
    ] {
        let response = app
            .post(METHODS)
            .json(common::submit(
                json!({"technologies": value, "required": ["a"]}),
            ))
            .await;
        assert_eq!(
            response.assert_ok().json()["errors"]["technologies"],
            "The selected technologies is invalid.",
            "{value}"
        );
    }

    let response = app
        .post(METHODS)
        .json(common::submit(
            json!({"technologies": ["tailwind", "alpine"], "required": []}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["errors"],
        json!({"required": "The required field is required."})
    );
    app.post(METHODS)
        .json(common::submit(
            json!({"technologies": ["tailwind", "alpine"], "required": ["a"]}),
        ))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn enabled_options_follow_replaced_and_merged_disabling_conditions() {
    let field = CheckboxList::new("technologies")
        .options([
            ("tailwind", "Tailwind CSS"),
            ("alpine", "Alpine.js"),
            ("laravel", "Laravel"),
        ])
        .disable_option_when(|_, value, _| async move { Ok(value == "alpine") })
        .disable_option_when(|_, value, _| async move { Ok(value == "laravel") });
    let merged = field
        .clone()
        .merge_disable_option_when(|_, value, _| async move { Ok(value == "alpine") });
    let enabled = |field: CheckboxList| {
        let field = Arc::new(field);
        move |context: Context| {
            let field = Arc::clone(&field);
            async move {
                let options = field.enabled_options(&context).await?;
                Ok(options.keys().cloned().collect::<Vec<_>>().join(", "))
            }
        }
    };
    let app = common::form_app(Form::new("settings").schema([
        field.clone().helper_text(enabled(field)),
        merged.clone().key("merged").helper_text(enabled(merged)),
    ]));

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    page.equals(
        "page.schema.0.schema.0.props.helperText",
        "alpine, tailwind",
    )
    .equals("page.schema.0.schema.1.props.helperText", "tailwind");
}

#[laravel::test]
async fn the_attribute_supplies_options_and_a_label_that_settings_replace() {
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content((
        Form::new("form").schema([CheckboxList::from_attribute(TaskAttribute::Labels)]),
        Form::new("override").schema([CheckboxList::from_attribute(TaskAttribute::Labels)
            .label("Other")
            .options([("docs", "Docs")])]),
    ))])])
    .create();

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let schema = page.prop("page.schema").unwrap();
    let field = &schema[0]["schema"][0]["props"];
    assert_eq!(field["label"], "Task labels");
    assert_eq!(
        field["options"],
        json!([{"value": "bug", "label": "Bug"}, {"value": "feature", "label": "Feature"}])
    );
    let field = &schema[1]["schema"][0]["props"];
    assert_eq!(field["label"], "Other");
    assert_eq!(
        field["options"],
        json!([{"value": "docs", "label": "Docs"}])
    );
    let response = app
        .post(METHODS)
        .json(common::submit_to("override", json!({"labels": ["bug"]})))
        .await;
    assert_eq!(
        response.assert_ok().json()["errors"]["labels"],
        "The selected other is invalid."
    );
}

#[laravel::test]
async fn customized_bulk_toggle_buttons_run_in_the_browser_and_cannot_open_a_modal() {
    let app = common::form_app(
        Form::new("settings").schema([CheckboxList::new("technologies")
            .options([("a", "A")])
            .bulk_toggleable(true)
            .select_all_action(|action: Action| action.label("Select every technology"))
            .deselect_all_action(|_: Context, action: Action| async move { Ok(action) })]),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let slots = page.prop("page.schema.0.schema.0.schema").unwrap();
    assert_eq!(slots[0]["key"], "settings.technologies.@selectAllButton");
    assert_eq!(slots[1]["key"], "settings.technologies.@deselectAllButton");
    let select_all = &slots[0]["schema"][0]["props"];
    assert_eq!(select_all["label"], "Select every technology");
    assert_eq!(
        (&select_all["trigger"], &select_all["size"]),
        (&json!("link"), &json!("sm"))
    );
    assert_eq!(select_all["action"]["repeaterOperation"], "selectAll");
    let deselect_all = &slots[1]["schema"][0]["props"];
    assert_eq!(deselect_all["label"], "Deselect all");
    assert_eq!(deselect_all["action"]["repeaterOperation"], "deselectAll");

    let app = common::form_app(
        Form::new("settings").schema([CheckboxList::new("technologies")
            .options([("a", "A")])
            .bulk_toggleable(true)
            .select_all_action(|action: Action| {
                action.modal(|modal: Modal| modal.heading("Confirm"))
            })]),
    );
    let response = app.get(PAGE).await;
    assert!(
        response
            .text()
            .contains("selectAll action runs in the browser, so it can&#039;t open a modal"),
        "{}",
        response.text()
    );
}

#[test]
fn a_false_bulk_toggle_button_points_to_bulk_toggleable() {
    let problems = CheckboxList::new("technologies")
        .select_all_action(false)
        .validate()
        .unwrap_err();
    assert!(
        problems[0].contains("bulk_toggleable(false)"),
        "{problems:?}"
    );
}

#[laravel::test]
async fn values_chosen_in_sibling_repeater_items_are_disabled() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members": [{"roles": ["lead"]}, {"roles": []}]})) })
            .schema([Repeater::new("members").schema([CheckboxList::new("roles")
                .options([("lead", "Lead"), ("reviewer", "Reviewer")])
                .disable_options_when_selected_in_sibling_repeater_items()])]),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let items = page.prop("page.schema.0.schema.0.schema").unwrap();
    let options = |index: usize| {
        items[index]["schema"]
            .as_array()
            .unwrap()
            .iter()
            .find(|component| component["type"] == "checkbox-list")
            .unwrap()["props"]["options"]
            .clone()
    };
    assert_eq!(
        options(0),
        json!([{"value": "lead", "label": "Lead"}, {"value": "reviewer", "label": "Reviewer"}])
    );
    assert_eq!(
        options(1),
        json!([
            {"value": "lead", "label": "Lead", "disabled": true},
            {"value": "reviewer", "label": "Reviewer"},
        ])
    );
}

#[test]
fn relationship_settings_require_a_relationship() {
    let invalid = |field: CheckboxList| {
        assert!(field.validate().unwrap_err()[0].contains("relationship()"));
    };
    let field = || CheckboxList::new("roles").options([("a", "A")]);
    invalid(field().pivot_data(json!({"source": "form"})));
    invalid(field().authorize_option_using(|_, _: Role| async { Ok(true) }));
    invalid(field().get_option_label_from_record_using(|_, _: Role| async { Ok("label") }));
    invalid(field().get_option_description_from_record_using(|_, _: Role| async { Ok("text") }));
    field()
        .get_option_description_from_record_using(|_, _: Role| async { Ok("text") })
        .without_get_option_description_from_record_using()
        .validate()
        .unwrap();
}

#[laravel::test]
async fn a_relationship_requires_authorization_and_a_belongs_to_many_relationship() {
    let error = member_app(|| [CheckboxList::new("roles").relationship(Member::roles, Role::name)])
        .boot()
        .await
        .unwrap_err();
    assert!(
        error
            .to_string()
            .contains("a relationship checkbox list requires authorize_option_using()"),
        "{error}"
    );
}

#[laravel::test]
async fn an_unchanged_save_writes_pivot_data_to_visible_links_and_leaves_the_others_alone() {
    let app = member_app(|| (TextInput::new(Member::name), roles()));
    app.scope(async || {
        seed().await.unwrap();
        let member = Member::create().name("Ada").await.unwrap();
        link(member.id, &[1, 2, 4, 5], "import").await.unwrap();
        let response = app.get(PAGE).await;
        let draft = response
            .assert_inertia()
            .prop("page.schema.0.props.state")
            .unwrap()
            .clone();
        assert_eq!(draft["roles"], json!(["1", "2"]));
        app.post(METHODS)
            .json(common::submit(
                json!({"name": "Changed", "roles": draft["roles"]}),
            ))
            .await
            .assert_submitted();
        assert_eq!(
            Member::find_or_fail(member.id).await.unwrap().name,
            "Changed"
        );
        assert_eq!(
            links().await,
            json!([[1, "form"], [2, "form"], [4, "import"], [5, "import"]])
        );
    })
    .await;
}
#[laravel::test]
async fn a_role_that_disable_option_when_disables_is_rejected_without_saving_the_member() {
    let app = member_app(|| {
        (
            TextInput::new(Member::name),
            roles().disable_option_when(|_, value, _| async move { Ok(value == "3") }),
        )
    });
    app.scope(async || {
        seed().await.unwrap();
        let member = Member::create().name("Original").await.unwrap();
        link(member.id, &[1], "import").await.unwrap();
        app.get(PAGE).await.assert_inertia().equals(
            "page.schema.0.schema.1.props.options.2",
            json!({"value": "3", "label": "Viewer", "disabled": true}),
        );
        app.post(METHODS)
            .json(common::submit(json!({"name": "Changed", "roles": ["3"]})))
            .await
            .assert_errors(&["roles"]);
        assert_eq!(
            Member::find_or_fail(member.id).await.unwrap().name,
            "Original"
        );
        assert_eq!(links().await, json!([[1, "import"]]));
    })
    .await;
}
#[laravel::test]
async fn records_the_relationship_filters_out_are_not_options_and_keep_their_links() {
    let app = member_app(|| [roles()]);
    app.scope(async || {
        seed().await.unwrap();
        let member = Member::create().name("Ada").await.unwrap();
        link(member.id, &[1, 3], "import").await.unwrap();
        Role::query()
            .filter(Role::id.eq(3))
            .update()
            .deleted_at(Some(Timestamp::now()))
            .await
            .unwrap();
        let response = app.get(PAGE).await;
        let page = response.assert_inertia();
        let form = page.prop("page.schema.0").unwrap();
        let values: Vec<_> = form["schema"][0]["props"]["options"]
            .as_array()
            .unwrap()
            .iter()
            .map(|option| option["value"].clone())
            .collect();
        assert_eq!(values, [json!("1"), json!("2")]);
        assert_eq!(form["props"]["state"]["roles"], json!(["1"]));

        app.post(METHODS)
            .json(common::submit(json!({"roles": ["2", "3"]})))
            .await
            .assert_errors(&["roles"]);
        app.post(METHODS)
            .json(common::submit(json!({"roles": ["2"]})))
            .await
            .assert_submitted();
        assert_eq!(links().await, json!([[2, "form"], [3, "import"]]));
    })
    .await;
}

#[laravel::test]
async fn above_100_options_the_list_neither_requires_a_value_nor_evaluates_pivot_data_and_explains_the_limit_in_arabic()
 {
    let case = &fixture()["oversized"];
    let app = member_app(|| {
        (
            TextInput::new(Member::name),
            roles()
                .submitted_when_disabled(true)
                .required(true)
                .pivot_data(|_: Context| async { panic!("unexpected pivot write") }),
        )
    });
    app.scope(async || {
        seed().await.unwrap();
        let member = Member::create().name("Original").await.unwrap();
        link(member.id, &[1, 2], "import").await.unwrap();
        add_roles(case["count"].as_u64().unwrap() - 2, true)
            .await
            .unwrap();
        let original = links().await;
        let response = app.get(PAGE).await;
        assert!(!response.text().contains("Role 9"));
        response.assert_inertia().equals(
            "page.schema.0.schema.1.props.helperText",
            case["helperText"].clone(),
        );

        let response = app
            .post(METHODS)
            .json(common::submit(case["forged"].clone()))
            .await;
        assert_eq!(
            response.assert_submitted().json()["submitted"]["state"].get("roles"),
            Some(&case["state"])
        );
        assert_eq!(
            Member::find_or_fail(member.id).await.unwrap().name,
            "Changed"
        );
        assert_eq!(links().await, original);

        app.get(PAGE)
            .header("X-Locale", "ar")
            .await
            .assert_inertia()
            .equals(
                "page.schema.0.schema.1.props.helperText",
                case["arabicHelperText"].clone(),
            );
    })
    .await;
}

#[laravel::test]
async fn only_authorized_records_count_towards_the_limit() {
    let checks = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&checks);
    let app = member_app(move || {
        let counter = Arc::clone(&counter);
        [roles().authorize_option_using(move |_, record: Role| {
            counter.fetch_add(1, Ordering::Relaxed);
            async move { Ok(record.allowed) }
        })]
    });
    app.scope(async || {
        seed().await.unwrap();
        add_roles(97, true).await.unwrap();
        add_roles(50, false).await.unwrap();
        let response = app.get(CREATE).await;
        let page = response.assert_inertia();
        let field = page.prop("page.schema.0.schema.0.props").unwrap();
        assert_eq!(field["options"].as_array().unwrap().len(), 100);
        assert_eq!(field["disabled"], false);
        // Each of the 151 active roles is checked once per load of the options.
        assert_eq!(checks.load(Ordering::Relaxed) % 151, 0);
    })
    .await;
}

#[laravel::test]
async fn authorization_is_rechecked_inside_the_save_transaction() {
    let app = member_app_with(
        || (TextInput::new(Member::name), roles()),
        persistence().mutate_data_before_create_using(|_, data| async move {
            Role::query()
                .filter(Role::id.eq(2))
                .update()
                .allowed(false)
                .await?;
            Ok(data)
        }),
    );
    app.scope(async || {
        seed().await.unwrap();
        let mut create = fixture()["create"].clone();
        create["name"] = json!("Ada");
        app.post(CREATE)
            .json(common::submit_to("create", create))
            .await
            .assert_errors(&["roles"]);
        assert_eq!(Member::query().count().await.unwrap(), 0);
        assert_eq!(links().await, json!([]));
    })
    .await;
}

#[laravel::test]
async fn typed_related_keys_submit_and_labels_can_come_from_records() {
    let received = Arc::new(Mutex::new(Value::Null));
    let kept = Arc::clone(&received);
    let app = member_app(move || {
        let kept = Arc::clone(&kept);
        [roles()
            .get_option_label_from_record_using(|_, record: Role| async move {
                Ok(HtmlString::new(format!("<b>{}</b>", record.name)))
            })
            .submit_using(move |_, value| {
                *kept.lock().unwrap() = value.clone();
                async move { Ok(value) }
            })]
    });
    app.scope(async || {
        seed().await.unwrap();
        app.get(CREATE).await.assert_inertia().equals(
            "page.schema.0.schema.0.props.options.0.label",
            json!({"html": "<b>Admin</b>", "plain": "Admin"}),
        );
        app.post(CREATE)
            .json(common::submit_to("create", json!({"roles": ["2"]})))
            .await
            .assert_submitted();
        assert_eq!(*received.lock().unwrap(), json!([2]));
        assert_eq!(links().await, json!([[2, "form"]]));
    })
    .await;
}
