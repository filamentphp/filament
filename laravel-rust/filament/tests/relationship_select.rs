//! Selecting existing records through native relationships.
#![cfg(feature = "database")]

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Field, Form, ModalTableSelect, Repeater, Select, TextInput};
use filament::persistence::ModelPersistence;
use filament::resources::filters::{Filter, SelectFilter};
use filament::resources::{Record, Resource};
use filament::schemas::{Modal, Section};
use filament::tables::{CheckboxColumn, Table, TextColumn};
use filament::{Color, Context, Page, Panel, Schema, Subject};
use laravel::auth;
use laravel::db::{self, Builder};
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, BelongsToMany, HasMany, Users, join_row, model};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

db::migrations!(fn migrations = "tests/fixtures/relationship_select");

#[model]
struct User {
    id: u64,
    name: String,
    #[default]
    email: String,
    #[default]
    allowed: bool,
}

#[model]
struct Tag {
    id: u64,
    name: String,
    active: bool,
    allowed: bool,
}

#[model]
struct Post {
    id: u64,
    #[default]
    title: String,
    parent_id: Option<u64>,
    author_id: Option<u64>,
    #[belongs_to]
    parent: BelongsTo<Option<Post>>,
    #[has_many(foreign_key = "parent_id")]
    replies: HasMany<Post>,
    #[belongs_to]
    author: BelongsTo<Option<User>>,
    #[belongs_to_many]
    tags: BelongsToMany<Tag>,
    #[belongs_to_many(filter = Tag::active.eq(true))]
    active_tags: BelongsToMany<Tag, Assignment>,
}

#[join_row(table = "post_tag")]
struct Assignment {
    role: String,
    updated_at: Timestamp,
}

#[model(table = "post_tag")]
struct Link {
    id: u64,
    post_id: u64,
    tag_id: u64,
    role: String,
}

fn fixture() -> Value {
    serde_json::from_str(include_str!(
        "../../../conformance/relationship-select.json"
    ))
    .unwrap()
}

async fn seed() -> laravel::Result<()> {
    let case = fixture();
    for user in case["users"].as_array().unwrap() {
        db::table("users")
            .insert(db::values! {
                id: user["id"].as_u64().unwrap(),
                name: user["name"].as_str().unwrap(),
                email: user["email"].as_str().unwrap(),
                allowed: user["allowed"].as_bool().unwrap(),
            })
            .await?;
    }
    for tag in case["tags"].as_array().unwrap() {
        db::table("tags")
            .insert(db::values! {
                id: tag["id"].as_u64().unwrap(),
                name: tag["name"].as_str().unwrap(),
                active: tag["active"].as_bool().unwrap(),
                allowed: tag["allowed"].as_bool().unwrap(),
            })
            .await?;
    }
    Ok(())
}

fn fields() -> [Select; 2] {
    let case = fixture();
    [
        Select::new(Post::author_id)
            .relationship(Post::author, User::name)
            .authorize_option_using(|_, record: User| async move { Ok(record.allowed) })
            .searchable([User::name, User::email])
            .get_option_label_from_record_using(|_, record: User| async move {
                Ok(format!("{} ({})", record.name, record.email))
            }),
        Select::new("tags")
            .relationship(Post::tags, "name")
            .relationship_modify_query_using(|_, query: Builder<Tag>, _| async move {
                Ok(query
                    .filter(Tag::active.eq(true))
                    .order_by(Tag::name.desc()))
            })
            .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
            .pivot_data(case["pivotData"].clone())
            .preload(true)
            .options_limit(u32::try_from(case["limit"].as_u64().unwrap()).unwrap()),
    ]
}

fn persistence() -> ModelPersistence<Post> {
    ModelPersistence::new().authorize_using(|_, _| async { Ok(()) })
}

#[model(table = "users")]
#[derive(Default, auth::Authenticatable)]
struct Viewer {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

fn picker_app(panel: Panel, form: Form) -> Application {
    common::configure([panel.pages([Page::new("settings").content([form])])])
        .with_auth(|auth, _| {
            auth.session::<Users<Viewer>>();
        })
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test follows one picker through its pages, searches and filters"
)]
async fn a_picker_keeps_choices_across_pages_searches_and_filters_and_rechecks_each_link() {
    let case = fixture();
    let picker = &case["picker"];
    let tags = ModalTableSelect::new("tags")
        .relationship(Post::tags, Tag::name)
        .relationship_modify_query_using(|_, query: Builder<Tag>, _| async move {
            Ok(query.filter(Tag::active.eq(true)))
        })
        .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
        .pivot_data(case["pivotData"].clone())
        .table_configuration(|_: Context| async {
            Ok(Table::new()
                .columns([TextColumn::new(Tag::name)
                    .searchable(true)
                    .searchable_is_individual(true)
                    .sortable(true)])
                .filters([Filter::new("blue")
                    .query(|_, query: Builder<Tag>, _| query.filter(Tag::name.eq("Blue")))])
                .default_sort(Tag::name)
                .paginated(|context: &Context| [context.arguments()["limit"].as_u64().unwrap()]))
        })
        .table_arguments(|_: Context| async { Ok(json!({"limit":fixture()["limit"]})) })
        .badge_color(Color::Success)
        .select_action(|action: Action| {
            action
                .label("Choose tags")
                .modal(|modal: Modal| modal.slide_over(false))
        });
    let app = picker_app(
        Panel::new("admin"),
        Form::new("settings")
            .subject(
                Subject::of::<Post>()
                    .resolve_using(|_| async { Post::query().first_or_fail().await }),
            )
            .persistence(persistence())
            .schema([tags]),
    );
    app.scope(async || {
        seed().await.unwrap();
        Post::create().await.unwrap();
        let viewer = Viewer {
            id: 1,
            ..Viewer::default()
        };
        app.get(PAGE)
            .acting_as(&viewer)
            .await
            .assert_inertia()
            .equals("page.schema.0.schema.0.type", "modalTableSelect")
            .equals(
                "page.schema.0.schema.0.props.selectAction.label",
                "Choose tags",
            )
            .missing("page.schema.0.schema.0.props.selectAction.trigger")
            .equals("page.schema.0.schema.0.props.modal.slideOver", false)
            .equals("page.schema.0.schema.0.props.badge", true)
            .equals("page.schema.0.schema.0.props.badgeColor", "success");
        let read = |arguments| {
            app.post(METHODS).acting_as(&viewer).json(common::call(
                "settings.tags",
                "getRecords",
                arguments,
                json!({"tags": picker["initial"]}),
            ))
        };
        let first = read(json!({"initialize":true})).await;
        let initial = first
            .assert_ok()
            .assert_json_path("result.records.0.selected", true)
            .json();
        let second = read(json!({
            "selection": initial["result"]["recordSelection"]["token"],
            "page": picker["page"],
            "select": picker["choose"],
        }))
        .await;
        let review = &second.assert_ok().json()["result"];
        assert_eq!(review["selectedOptions"], picker["review"]);
        assert_eq!(review["records"].as_array().unwrap().len(), 1);
        let searched = read(json!({
            "selection": review["recordSelection"]["token"],
            "search": picker["search"],
            "columnSearches": picker["columnSearches"],
        }))
        .await;
        let result = &searched.assert_ok().json()["result"];
        assert_eq!(result["records"][0]["key"], "2");
        assert_eq!(result["selectedOptions"], picker["review"]);
        let filtered = read(json!({
            "selection": result["recordSelection"]["token"],
            "filters": {"blue": true},
            "deselect": picker["initial"],
        }))
        .await;
        let remaining = filtered
            .assert_ok()
            .assert_json_path("result.records.0.key", "2")
            .json();
        let confirm =
            json!({"selection":remaining["result"]["recordSelection"]["token"], "confirm":true});
        read(confirm.clone())
            .await
            .assert_ok()
            .assert_json_path("result.selectedOptions", picker["confirmed"].clone());
        read(json!({"page":2,"select":["4"]}))
            .await
            .assert_status(422);
        assert_eq!(links().await, json!([]));
        app.post(METHODS)
            .json(common::submit(json!({"tags":picker["choose"]})))
            .await
            .assert_submitted();
        Tag::query()
            .filter(Tag::id.eq(3))
            .update()
            .allowed(false)
            .await
            .unwrap();
        read(confirm).await.assert_status(422);
        app.post(METHODS)
            .json(common::submit(json!({"tags":["2","3"]})))
            .await
            .assert_errors(&["tags"]);
        assert_eq!(links().await, json!([[3, "editor"]]));
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test follows one picker through each of its choices"
)]
async fn a_resource_picker_replaces_one_choice_without_enabling_the_tables_actions() {
    let users = Resource::<User, Viewer>::new(User::query)
        .authorize_edit_using(|_: &Viewer, _: &User| -> bool { panic!("read-only table") })
        .table(|table| {
            table
                .columns((
                    TextColumn::new(User::name).sortable(true).searchable(true),
                    CheckboxColumn::new(User::allowed).tooltip(|context: Context| async move {
                        Ok(context.subject::<User>()?.unwrap().name.clone())
                    }),
                ))
                .paginated([2])
                .record_url("/edit")
                .record_actions([Action::new("edit")])
                .toolbar_actions([Action::new("delete")])
        });
    let author = ModalTableSelect::new(Post::author_id)
        .relationship(Post::author, User::name)
        .get_option_label_from_record_using(|_, record: User| async move { Ok(record.email) })
        .authorize_option_using(|_, record: User| async move { Ok(record.allowed) })
        .select_action(|action: Action| action.button())
        .table_configuration(users.get_table());
    let app = picker_app(
        Panel::new("admin").resources([users]),
        Form::new("settings")
            .persistence(persistence())
            .schema([author]),
    );
    app.scope(async || {
        seed().await.unwrap();
        app.get(PAGE)
            .acting_as(&Viewer {
                id: 1,
                ..Viewer::default()
            })
            .await
            .assert_inertia()
            .equals(
                "page.schema.0.schema.0.props.selectAction.trigger",
                "button",
            );
        let read = |id, arguments| {
            app.post(METHODS)
                .acting_as(&Viewer {
                    id,
                    ..Viewer::default()
                })
                .json(common::call(
                    "settings.author_id",
                    "getRecords",
                    arguments,
                    json!({"author_id":"1"}),
                ))
        };
        let initial = read(
            1,
            json!({"initialize":true, "sort":"name", "direction":"desc"}),
        )
        .await;
        let result = &initial.assert_ok().json()["result"];
        assert_eq!(result["records"].as_array().unwrap().len(), 2);
        assert_eq!(result["total"], 2);
        assert_eq!(result["records"][0]["key"], "2");
        assert_eq!(result["records"][1]["key"], "1");
        assert_eq!(result["records"][1]["cells"][1]["props"]["tooltip"], "Ada");
        assert_eq!(result["records"][1]["cells"][1]["props"]["disabled"], true);
        read(1, json!({"search":"Eve"}))
            .await
            .assert_ok()
            .assert_json_path("result.total", 0)
            .assert_json_path("result.records", json!([]));
        assert!(result["records"][0].get("recordActions").is_none());
        assert!(result.get("toolbarActions").is_none());
        assert_eq!(result["hasRecordUrl"], false);
        let next = read(
            1,
            json!({"selection":result["recordSelection"]["token"], "select":["2"]}),
        )
        .await;
        let result = &next.assert_ok().json()["result"];
        assert_eq!(
            result["selectedOptions"],
            json!([{"value":"2","label":"navy@example.test"}])
        );
        read(
            2,
            json!({"selection":result["recordSelection"]["token"], "confirm":true}),
        )
        .await
        .assert_status(422);
        for arguments in [
            json!({"selectAll":true}),
            json!({"select":["1","2"]}),
            json!({"select":["3"]}),
        ] {
            read(1, arguments).await.assert_status(422);
        }
        app.post(METHODS)
            .json(common::submit(json!({"author_id":"2"})))
            .await
            .assert_submitted();
        app.post(METHODS)
            .json(common::submit(json!({"author_id":"3"})))
            .await
            .assert_errors(&["author_id"]);
        assert_eq!(
            Post::query().first_or_fail().await.unwrap().author_id,
            Some(2)
        );
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each picker against the same choices"
)]
async fn pickers_using_ordinary_options_reject_disabled_choices_and_another_fields_token() {
    let allowed = Arc::new(AtomicBool::new(true));
    let current = allowed.clone();
    let field = |name| {
        ModalTableSelect::new(name)
            .options([("a", "Amber"), ("b", "Blue"), ("c", "Coral")])
            .disable_option_when(|_, key, _| async move { Ok(key == "b") })
            .table_configuration(
                Table::new()
                    .columns((
                        TextColumn::new("name"),
                        CheckboxColumn::new("active")
                            .state(true)
                            .update_state_using(|_, _| async { Ok(()) }),
                    ))
                    .records(|_, _| async {
                        Ok(vec![
                            Record::new("a".to_owned(), [("name", json!("Amber"))]),
                            Record::new("b".to_owned(), [("name", json!("Blue"))]),
                        ])
                    }),
            )
    };
    let app = picker_app(
        Panel::new("admin"),
        Form::new("settings").schema(vec![
            field("first"),
            field("second"),
            field("third").disabled(true),
            field("fourth").select_action(|action: Action| action.authorize(false)),
            field("paginated").table_configuration(
                Table::new()
                    .columns([TextColumn::new("name")])
                    .paginated([1])
                    .check_if_record_is_selectable_using(move |_, row| {
                        let enabled = current.load(Ordering::Relaxed);
                        async move { Ok(enabled && row.key != "c") }
                    })
                    .records(|_, options| async move {
                        let (key, name) = match options.page {
                            1 => ("b", "Blue"),
                            2 => ("c", "Coral"),
                            _ => ("a", "Amber"),
                        };
                        Ok(Paginator::new(
                            vec![Record::new(key.to_owned(), [("name", json!(name))])],
                            3,
                            options.per_page,
                            options.page,
                        ))
                    }),
            ),
        ]),
    );
    let viewer = Viewer {
        id: 1,
        ..Viewer::default()
    };
    let read = |component, arguments| {
        app.post(METHODS).acting_as(&viewer).json(common::call(
            component,
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    read("settings.first", json!({"select":["b"]}))
        .await
        .assert_status(422);
    let response = read("settings.first", json!({"select":["a"]})).await;
    let token = &response
        .assert_ok()
        .assert_json_path("result.total", 1)
        .assert_json_path("result.records.0.cells.1.props.disabled", true)
        .json()["result"]["recordSelection"]["token"];
    read(
        "settings.second",
        json!({"selection":token, "confirm":true}),
    )
    .await
    .assert_status(422);
    read("settings.third", json!({})).await.assert_forbidden();
    read("settings.fourth", json!({})).await.assert_forbidden();
    for name in ["first", "paginated"] {
        app.post(METHODS)
            .acting_as(&viewer)
            .json(common::call(
                &format!("settings.{name}"),
                "getRecords",
                json!({"initialize":true}),
                json!({(name):"c"}),
            ))
            .await
            .assert_status(422);
    }
    let draft = read("settings.paginated", json!({"select":["a"]})).await;
    let token = &draft
        .assert_ok()
        .assert_json_path("result.total", 1)
        .assert_json_path("result.records.0.key", "a")
        .json()["result"]["recordSelection"]["token"];
    let confirm = json!({"selection":token,"confirm":true});
    read("settings.paginated", confirm.clone())
        .await
        .assert_ok();
    allowed.store(false, Ordering::Relaxed);
    read("settings.paginated", confirm).await.assert_status(422);
}

#[laravel::test]
async fn a_picker_limits_relationship_overrides_but_labels_every_local_choice() {
    let values = (1..=101).map(|index| index.to_string()).collect::<Vec<_>>();
    let choices = values
        .iter()
        .map(|key| (key.clone(), format!("Tag {key}")))
        .collect::<Vec<_>>();
    let local = ModalTableSelect::new("local")
        .multiple(true)
        .options(choices.clone())
        .get_option_labels_using(|_, _| async { panic!("replaced label callback") })
        .without_option_labels_using()
        .default(values.clone())
        .table_configuration(
            Table::new()
                .columns([TextColumn::new(Tag::name)])
                .query(Tag::query()),
        );
    let related = ModalTableSelect::new("tags")
        .relationship(Post::tags, Tag::name)
        .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
        .options(choices)
        .table_configuration(Table::new().columns([TextColumn::new(Tag::name)]));
    let app = picker_app(
        Panel::new("admin"),
        Form::new("settings")
            .subject(Subject::of::<Post>())
            .schema([local, related]),
    );
    app.scope(async || {
        seed().await.unwrap();
        let viewer = Viewer {
            id: 1,
            ..Viewer::default()
        };
        app.get(PAGE)
            .acting_as(&viewer)
            .await
            .assert_inertia()
            .equals("page.schema.0.schema.0.props.optionLabels.101", "Tag 101");
        let read = |arguments, tags| {
            app.post(METHODS).acting_as(&viewer).json(common::call(
                "settings.tags",
                "getRecords",
                arguments,
                json!({"tags": tags}),
            ))
        };
        read(json!({}), json!([]))
            .await
            .assert_ok()
            .assert_json_path("result.maxSelectableRecords", 100);
        read(json!({"initialize":true}), json!(values))
            .await
            .assert_status(422);
        read(json!({"select":["4"]}), json!([]))
            .await
            .assert_status(422);
    })
    .await;
}

fn option_form(value: Option<&str>, name: Option<&str>) -> Value {
    let action = if value.is_some() {
        "editOption"
    } else {
        "createOption"
    };
    let key = value.map_or_else(|| "modal".to_owned(), |value| format!("editOption:{value}"));
    let mut arguments = json!({"surface":"modal", "key":key});
    let method = if let Some(name) = name {
        arguments["request"] = common::call(
            "form",
            "submit",
            json!({}),
            json!({"name":name,"email":"forged"}),
        );
        "applySurface"
    } else {
        "prepareSurface"
    };
    common::call(
        &format!("settings.author_id.@suffixActions.{action}"),
        method,
        arguments,
        json!({"author_id":value}),
    )
}

#[laravel::test]
async fn relationship_actions_create_fill_and_edit_without_saving_the_parent() {
    let [author, _] = fields();
    let field = author
        .manage_option_form([TextInput::new(User::name).required(true)])
        .create_option_action(|action: Action| action.authorize(true))
        .edit_option_action(|_: Context, action: Action, value: String| async move {
            Ok(action.authorize(value != "1"))
        });
    let app = common::configure([Panel::new("admin").pages([Page::new("settings").content([
        Form::new("settings")
            .persistence(persistence())
            .schema([field]),
    ])])])
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        seed().await.unwrap();
        let names = &fixture()["optionForm"];
        let name = names["create"].as_str().unwrap();
        let response = app.post(METHODS).json(option_form(None, Some(name))).await;
        let created = User::query()
            .filter(User::name.eq(name))
            .first_or_fail()
            .await
            .unwrap();
        let key = created.id.to_string();
        assert_eq!(response.assert_ok().json()["state"]["author_id"], key);
        let response = app.post(METHODS).json(option_form(Some(&key), None)).await;
        assert_eq!(
            response.assert_ok().json()["result"]["schema"][0]["props"]["state"]["name"],
            names["create"]
        );
        app.post(METHODS)
            .json(option_form(Some(&key), names["edit"].as_str()))
            .await
            .assert_ok();
        for key in ["1", "3", &format!("0{key}")] {
            app.post(METHODS)
                .json(option_form(Some(key), Some("Denied")))
                .await
                .assert_not_found();
        }
        let user = User::find_or_fail(created.id).await.unwrap();
        assert_eq!(user.name, names["edit"]);
        assert_eq!(user.email, "");
        assert_eq!(User::find_or_fail(1).await.unwrap().name, "Ada");
        assert!(Post::query().first().await.unwrap().is_none());
    })
    .await;
}

#[laravel::test]
async fn option_updates_use_the_attribute_resolved_when_validating_the_modal() {
    let [author, _] = fields();
    let field = author
        .edit_option_form((
            TextInput::new("mode").submitted(false),
            Section::new("Details").schema(|context: Context| async move {
                let column = if context.get("mode") == "name" {
                    User::name
                } else {
                    User::email
                };
                Ok(Schema::new([TextInput::new("headline").attribute(column)]))
            }),
        ))
        .edit_option_action(|action: Action| action.authorize(true));
    let app = edit_app(Form::new("settings").schema([field]));
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        let mut request = option_form(Some("1"), Some("ignored"));
        request["arguments"]["request"]["state"] =
            json!({"mode":"name", "headline":"Ada Lovelace"});
        app.post(METHODS).json(request).await.assert_ok();
        let user = User::find_or_fail(1).await.unwrap();
        assert_eq!(user.name, "Ada Lovelace");
        assert_eq!(user.email, "ada@example.test");
    })
    .await;
}

#[laravel::test]
async fn automatic_option_writes_roll_back_if_the_result_is_ineligible() {
    let [author, _] = fields();
    let field = author
        .manage_option_form([TextInput::new(User::name)])
        .manage_option_actions(|action: Action| action.authorize(true))
        .authorize_option_using(|_, record: User| async move {
            Ok(record.allowed && record.name != "Denied")
        })
        .relationship_modify_query_using(|_, query: Builder<User>, _| async move {
            Ok(query.filter(User::name.ne("Excluded")))
        })
        .disable_option_when(|_, _, label| async move { Ok(label.starts_with("Disabled")) });
    let app = edit_app(Form::new("settings").schema([field]));
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        for name in ["Denied", "Excluded", "Disabled"] {
            for key in [None, Some("1")] {
                app.post(METHODS)
                    .json(option_form(key, Some(name)))
                    .await
                    .assert_forbidden();
            }
        }
        assert_eq!(User::query().get().await.unwrap().len(), 3);
        assert_eq!(User::find_or_fail(1).await.unwrap().name, "Ada");
    })
    .await;
}

fn app(mapping: ModelPersistence<Post>) -> Application {
    let create = Form::new("create")
        .persistence(mapping.clone())
        .schema(fields());
    let edit = Form::new("settings")
        .subject(
            Subject::of::<Post>().resolve_using(|_| async { Post::query().first_or_fail().await }),
        )
        .persistence(mapping)
        .schema(fields());
    common::configure([Panel::new("admin").pages([
        Page::new("settings").content([edit]),
        Page::new("create").content([create]),
    ])])
    .with_migrations(migrations())
    .create()
}

async fn links() -> Value {
    json!(
        Link::query()
            .order_by(Link::tag_id.asc())
            .get()
            .await
            .unwrap()
            .into_iter()
            .map(|link| (link.tag_id, link.role))
            .collect::<Vec<_>>()
    )
}

async fn link_tags(count: u64) -> laravel::Result<Post> {
    seed().await?;
    let post = Post::create().title("Original").await?;
    add_tags(post.id, 6..6 + count).await?;
    Ok(post)
}

async fn add_tags(post_id: u64, ids: impl Iterator<Item = u64>) -> laravel::Result<()> {
    for id in ids {
        db::table("tags")
            .insert(db::values! {
                id: id,
                name: format!("Additional tag {id}"),
                active: true,
                allowed: true,
            })
            .await?;
        Link::create()
            .post_id(post_id)
            .tag_id(id)
            .role("reader")
            .await?;
    }
    Ok(())
}

#[laravel::test]
async fn relationship_choices_fill_search_and_sync_only_accessible_links() {
    let app = app(persistence());
    let case = fixture();
    app.scope(async || {
        seed().await.unwrap();
        app.post("/admin/create")
            .json(common::submit_to("create", case["create"].clone()))
            .await
            .assert_submitted();
        let post = Post::query().first_or_fail().await.unwrap();
        assert_eq!(post.author_id, Some(1));
        assert_eq!(links().await, json!([[1, "editor"], [2, "editor"]]));
        for id in case["protectedTags"].as_array().unwrap() {
            Link::create()
                .post_id(post.id)
                .tag_id(id.as_u64().unwrap())
                .role("reader")
                .await
                .unwrap();
        }
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let form = page.prop("page.schema.0").unwrap();
        assert_eq!(form["props"]["state"], case["create"]);
        let author = &form["schema"][0]["props"];
        assert_eq!(author["options"], json!([]));
        assert_eq!(author["optionLabels"]["1"], "Ada (ada@example.test)");
        let tags = &form["schema"][1]["props"];
        assert_eq!(tags["multiple"], true);
        assert_eq!(tags["searchable"], true);
        assert_eq!(tags["searchesPages"], true);
        assert_eq!(tags["options"], json!([]));
        assert_eq!(tags["optionLabels"], json!({"1":"Amber","2":"Blue"}));
        let state = case["create"].clone();
        let read = async |component, search, page| {
            app.post(METHODS)
                .json(options_page(component, search, page, state.clone()))
                .await
                .assert_ok()
                .json()["result"]
                .clone()
        };
        assert_eq!(
            read("settings.author_id", Value::Null, 1).await,
            json!({"options":[],"hasMore":false})
        );
        let first = read("settings.tags", Value::Null, 1).await;
        assert_eq!(
            (values(&first), &first["hasMore"]),
            (case["preload"].clone(), &json!(true))
        );
        let next = read("settings.tags", Value::Null, 2).await;
        assert_eq!(
            (values(&next), &next["hasMore"]),
            (case["preloadNextPage"].clone(), &json!(false))
        );
        assert_eq!(
            read("settings.author_id", case["search"].clone(), 1).await["options"],
            case["results"]
        );
        for invalid in case["invalid"].as_array().unwrap() {
            let field = if invalid["author_id"] == "2" {
                "tags"
            } else {
                "author_id"
            };
            app.post(METHODS)
                .json(common::submit(invalid.clone()))
                .await
                .assert_errors(&[field]);
            assert_eq!(
                links().await,
                json!([[1, "editor"], [2, "editor"], [4, "reader"], [5, "reader"]])
            );
        }
        app.post(METHODS)
            .json(common::submit(case["edit"].clone()))
            .await
            .assert_submitted();
        assert_eq!(
            Post::query().first_or_fail().await.unwrap().author_id,
            Some(2)
        );
        assert_eq!(
            links().await,
            json!([[2, "editor"], [3, "editor"], [4, "reader"], [5, "reader"]])
        );
        app.post(METHODS)
            .json(common::submit(case["clear"].clone()))
            .await
            .assert_submitted();
        assert_eq!(Post::query().first_or_fail().await.unwrap().author_id, None);
        assert_eq!(links().await, json!([[4, "reader"], [5, "reader"]]));
    })
    .await;
}

#[laravel::test]
async fn a_denied_author_is_not_disclosed_or_replaced() {
    let app = app(persistence());
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(3).await.unwrap();
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state.author_id", Value::Null);
        app.post(METHODS)
            .json(common::submit(fixture()["edit"].clone()))
            .await
            .assert_submitted();
        assert_eq!(
            Post::query().first_or_fail().await.unwrap().author_id,
            Some(3)
        );
    })
    .await;
}

#[laravel::test]
async fn revoking_access_before_save_rolls_back_the_parent_and_links() {
    let app = app(
        persistence().mutate_data_before_create_using(|_, data| async move {
            Tag::query()
                .filter(Tag::id.eq(2))
                .update()
                .allowed(false)
                .await?;
            Ok(data)
        }),
    );
    app.scope(async || {
        seed().await.unwrap();
        app.post("/admin/create")
            .json(common::submit_to("create", fixture()["create"].clone()))
            .await
            .assert_errors(&["tags"]);
        assert!(Post::query().first().await.unwrap().is_none());
        assert_eq!(links().await, json!([]));
        assert!(Tag::find_or_fail(2).await.unwrap().allowed);
    })
    .await;
}

#[laravel::test]
async fn a_custom_save_receives_native_keys_and_can_override_the_foreign_key() {
    let app = app(persistence().save_using(|_, data: Value| async move {
        assert_eq!(data, json!({"author_id":1,"tags":[1,2]}));
        Post::create().author_id(2).await
    }));
    app.scope(async || {
        seed().await.unwrap();
        app.post("/admin/create")
            .json(common::submit_to("create", fixture()["create"].clone()))
            .await
            .assert_submitted();
        assert_eq!(
            Post::query().first_or_fail().await.unwrap().author_id,
            Some(2)
        );
        assert_eq!(links().await, json!([[1, "editor"], [2, "editor"]]));
    })
    .await;
}

fn edit_app(form: Form) -> Application {
    edit_app_with(form, persistence())
}

fn edit_app_with(form: Form, mapping: ModelPersistence<Post>) -> Application {
    let form = form
        .subject(Subject::of::<Post>().resolve_using(|_| async {
            Post::query()
                .filter(Post::parent_id.is_null())
                .first_or_fail()
                .await
        }))
        .persistence(mapping);
    common::configure([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])])
    .with_migrations(migrations())
    .create()
}

#[laravel::test]
async fn oversized_links_are_withheld_even_when_disabled_fields_are_submitted() {
    let case = &fixture()["oversized"];
    let locked = state("title").is("Locked");
    let [_, tags] = fields();
    let tags = tags
        .searchable(false)
        .required(true)
        .disabled(locked.clone())
        .submitted_when_disabled(true)
        .helper_text(when(locked, "Locked", "Choose tags"))
        .fill_using(|_, value| async move {
            assert_eq!(value, json!([]));
            Ok(json!(["1"]))
        })
        .pivot_data(|_: Context| async { panic!("unexpected pivot write") });
    let app = edit_app_with(
        Form::new("settings").schema((TextInput::new(Post::title), tags)),
        persistence().mutate_data_before_save_using(|_, data| async move {
            assert_eq!(json!(data), json!({"title":"Changed"}));
            Ok(data)
        }),
    );
    app.scope(async || {
        let post = link_tags(case["count"].as_u64().unwrap()).await.unwrap();
        let original = links().await;
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let form = page.prop("page.schema.0").unwrap();
        assert_eq!(form["props"]["state"].get("tags"), Some(&case["state"]));
        let field = &form["schema"][1];
        assert_eq!(field["props"]["disabled"], true);
        assert_eq!(field["props"]["multiple"], true);
        assert_eq!(field["props"]["helperText"], case["helperText"]);
        assert_eq!(field["props"]["options"], json!([]));
        assert_eq!(field["props"]["optionLabels"], json!({}));
        assert!(field["expressions"].get("disabled").is_none());
        assert!(field["expressions"].get("helperText").is_none());
        let result = app
            .post(METHODS)
            .json(common::submit(case["forged"].clone()))
            .await;
        assert_eq!(
            result.assert_submitted().json()["submitted"]["state"].get("tags"),
            Some(&case["state"])
        );
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Changed");
        assert_eq!(links().await, original);
    })
    .await;
}

#[laravel::test]
async fn the_limit_stops_after_the_first_101_authorized_records_across_batches() {
    let checks = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&checks);
    let tags = Select::new("tags")
        .relationship(Post::tags, Tag::name)
        .authorize_option_using(move |_, record: Tag| {
            counter.fetch_add(1, Ordering::Relaxed);
            async move { Ok(record.id >= 26) }
        });
    let app = edit_app(Form::new("settings").schema([tags]));
    app.scope(async || {
        link_tags(200).await.unwrap();
        app.get(PAGE).header("X-Locale", "ar").await.assert_ok().assert_inertia()
            .equals("page.schema.0.props.state.tags", Value::Null)
            .equals("page.schema.0.schema.0.props.helperText", "لا يمكنك تعديل أكثر من 100 رابط هنا. ستبقى هذه الروابط كما هي عند حفظ التغييرات الأخرى.");
        assert_eq!(checks.load(Ordering::Relaxed), 121);
    }).await;
}

#[laravel::test]
async fn exactly_100_distinct_manageable_links_can_be_edited_but_101_cannot_be_submitted() {
    let [_, tags] = fields();
    let tags = tags.relationship_modify_query_using(|_, query: Builder<Tag>, _| async move {
        let active = query.filter(Tag::active.eq(true));
        Ok(db::union_all([active.clone(), active]))
    });
    let app = edit_app(Form::new("settings").schema((TextInput::new(Post::title), tags)));
    app.scope(async || {
        let post = link_tags(100).await.unwrap();
        for id in [4, 5] {
            Link::create()
                .post_id(post.id)
                .tag_id(id)
                .role("reader")
                .await
                .unwrap();
        }
        let original = links().await;
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        page.equals("page.schema.0.schema.1.props.disabled", false);
        let mut tags = page.prop("page.schema.0.props.state.tags").unwrap().clone();
        assert_eq!(tags.as_array().unwrap().len(), 100);
        tags.as_array_mut().unwrap().push(json!("1"));
        app.post(METHODS)
            .json(common::submit(json!({"title":"Changed","tags":tags})))
            .await
            .assert_errors(&["tags"]);
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Original");
        assert_eq!(links().await, original);
        app.post(METHODS)
            .json(common::submit(json!({"title":"Changed","tags":["6"]})))
            .await
            .assert_submitted();
        assert_eq!(
            links().await,
            json!([[4, "reader"], [5, "reader"], [6, "editor"]])
        );
    })
    .await;
}

#[laravel::test]
async fn partial_updates_refresh_relationship_controls_when_crossing_the_link_limit() {
    let [_, tags] = fields();
    let app = edit_app(
        Form::new("settings").schema((
            TextInput::new(Post::title)
                .live(true)
                .partially_render_after_state_updated(true),
            tags.hidden(|context: Context| async move { Ok(context.get("title") == "Hidden") }),
        )),
    );
    app.scope(async || {
        let post = link_tags(2).await.unwrap();
        let response = app.get(PAGE).await;
        let mut draft = response
            .assert_ok()
            .assert_inertia()
            .prop("page.schema.0.props.state")
            .unwrap()
            .clone();
        assert_eq!(draft["tags"].as_array().unwrap().len(), 2);
        draft["title"] = json!("Changed");
        let update = |draft: &Value| app.post(METHODS).json(common::update("title", draft));
        let partial = update(&draft).await.assert_ok().json();
        assert_eq!(common::rendered_keys(&partial), ["settings.title"]);

        add_tags(post.id, 8..107).await.unwrap();
        let mut hidden = draft.clone();
        hidden["title"] = json!("Hidden");
        update(&hidden)
            .await
            .assert_ok()
            .assert_json_missing_path("state.tags");
        let locked = update(&draft).await.assert_ok().json();
        assert_eq!(locked["state"].get("tags"), Some(&Value::Null));
        assert_eq!(locked["schema"][1]["props"]["disabled"], true);
        assert_eq!(
            locked["schema"][1]["props"]["helperText"],
            fixture()["oversized"]["helperText"]
        );
        draft["tags"] = locked["state"]["tags"].clone();

        Link::query()
            .filter(Link::tag_id.eq(106))
            .delete()
            .await
            .unwrap();
        let remaining = links().await;
        let unlocked = update(&draft).await.assert_ok().json();
        assert_eq!(unlocked["state"]["tags"].as_array().unwrap().len(), 100);
        assert_eq!(unlocked["schema"][1]["props"]["disabled"], false);

        app.post(METHODS)
            .json(common::submit(draft))
            .await
            .assert_submitted();
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Changed");
        assert_eq!(links().await, remaining);
    })
    .await;
}

#[laravel::test]
async fn a_stale_null_preserves_the_remaining_links_but_an_explicit_empty_list_clears_them() {
    let case = &fixture()["oversized"];
    let [_, tags] = fields();
    let app = edit_app(Form::new("settings").schema((TextInput::new(Post::title), tags)));
    app.scope(async || {
        let post = link_tags(case["count"].as_u64().unwrap()).await.unwrap();
        let response = app.get(PAGE).await;
        let mut draft = response
            .assert_ok()
            .assert_inertia()
            .prop("page.schema.0.props.state")
            .unwrap()
            .clone();
        assert_eq!(draft.get("tags"), Some(&case["state"]));
        let options = app
            .post(METHODS)
            .json(options_page(
                "settings.tags",
                json!("Additional"),
                1,
                draft.clone(),
            ))
            .await;
        assert_eq!(
            options.assert_ok().json()["result"],
            json!({"options":[], "hasMore":false})
        );
        Link::query()
            .filter(Link::tag_id.eq(106))
            .delete()
            .await
            .unwrap();
        let remaining = links().await;
        draft["title"] = json!("Changed");
        let result = app.post(METHODS).json(common::submit(draft)).await;
        let saved = result.assert_submitted().json();
        assert_eq!(
            json!(
                saved["submitted"]["state"]["tags"]
                    .as_array()
                    .unwrap()
                    .len()
            ),
            case["remaining"]
        );
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Changed");
        assert_eq!(links().await, remaining);
        app.post(METHODS)
            .json(common::submit(json!({"title":"Changed","tags":[]})))
            .await
            .assert_submitted();
        assert_eq!(links().await, json!([]));
    })
    .await;
}

#[laravel::test]
async fn null_cannot_bypass_a_required_relationship_when_no_links_remain() {
    let [_, tags] = fields();
    let app =
        edit_app(Form::new("settings").schema((TextInput::new(Post::title), tags.required(true))));
    app.scope(async || {
        let post = link_tags(0).await.unwrap();
        let request = common::submit(json!({"title":"Changed","tags":null}));
        app.post(METHODS)
            .json(request.clone())
            .await
            .assert_errors(&["tags"]);
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Original");

        Link::create()
            .post_id(post.id)
            .tag_id(1)
            .role("reader")
            .await
            .unwrap();
        app.post(METHODS).json(request).await.assert_submitted();
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Changed");
        assert_eq!(links().await, json!([[1, "reader"]]));
    })
    .await;
}

#[laravel::test]
async fn the_transaction_rechecks_the_selection_after_the_parent_save() {
    let [_, tags] = fields();
    let app = edit_app_with(
        Form::new("settings").schema((TextInput::new(Post::title), tags)),
        persistence().save_using(|context: Context, data: Value| async move {
            let mut post = (*context.subject::<Post>()?.unwrap()).clone();
            post.update().title(data["title"].as_str().unwrap()).await?;
            Link::create()
                .post_id(post.id)
                .tag_id(1)
                .role("manager")
                .await?;
            Ok(post)
        }),
    );
    app.scope(async || {
        let post = link_tags(100).await.unwrap();
        let mut expected = links().await;
        expected
            .as_array_mut()
            .unwrap()
            .insert(0, json!([1, "manager"]));
        let result = app
            .post(METHODS)
            .json(common::submit(json!({"title":"Changed","tags":["2","6"]})))
            .await;
        assert_eq!(
            result.assert_submitted().json()["submitted"]["state"].get("tags"),
            Some(&Value::Null)
        );
        assert_eq!(Post::find_or_fail(post.id).await.unwrap().title, "Changed");
        assert_eq!(links().await, expected);
    })
    .await;
}

#[laravel::test]
async fn saving_pivot_data_uses_the_relationships_timestamps() {
    let tags = Select::new("tags")
        .relationship(Post::active_tags, Tag::name)
        .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
        .pivot_data(json!({"role":"editor"}));
    let app = edit_app(Form::new("settings").schema([tags]));
    app.scope(async || {
        seed().await.unwrap();
        let post = Post::create().author_id(1).await.unwrap();
        Link::create()
            .post_id(post.id)
            .tag_id(1)
            .role("reader")
            .await
            .unwrap();
        app.post(METHODS)
            .json(common::submit(json!({"tags":["1", "2"]})))
            .await
            .assert_submitted();
        assert_eq!(links().await, json!([[1, "editor"], [2, "editor"]]));
        assert_eq!(
            Link::query()
                .filter(db::col("updated_at").is_not_null())
                .count()
                .await
                .unwrap(),
            2
        );
    })
    .await;
}

#[laravel::test]
async fn a_union_modifier_pages_each_record_once() {
    let tags = Select::new("tags")
        .multiple(true)
        .relationship(Post::tags, Tag::name)
        .relationship_modify_query_using(|_, query: Builder<Tag>, _| async move {
            Ok(db::union_all([query.clone(), query]))
        })
        .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
        .searchable(false)
        .options_limit(2);
    let app = edit_app(Form::new("settings").schema([tags]));
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        let mut pages = Vec::new();
        for page in [1, 2] {
            let request = options_page("settings.tags", Value::Null, page, json!({"tags":[]}));
            let result = app.post(METHODS).json(request).await.assert_ok().json()["result"].clone();
            pages.push((values(&result), result["hasMore"].clone()));
        }
        assert_eq!(
            pages,
            [
                (json!(["1", "2"]), json!(true)),
                (json!(["3", "5"]), json!(false))
            ]
        );
    })
    .await;
}

#[laravel::test]
async fn preloading_and_searching_respect_the_query_offset_and_limit() {
    let tags = Select::new("tags")
        .multiple(true)
        .relationship(Post::tags, Tag::name)
        .relationship_modify_query_using(|_, query: Builder<Tag>, _| async move {
            Ok(query.order_by(Tag::id.asc()).offset(1).limit(1))
        })
        .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
        .pivot_data(fixture()["pivotData"].clone())
        .preload(true)
        .options_limit(2);
    let app = edit_app(Form::new("settings").schema([tags]));
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        let expected = json!({"options":[{"value":"2","label":"Blue"}],"hasMore":false});
        for search in [Value::Null, json!("l")] {
            let request = options_page("settings.tags", search, 1, json!({"tags":[]}));
            assert_eq!(
                app.post(METHODS).json(request).await.assert_ok().json()["result"],
                expected
            );
        }
        app.post(METHODS)
            .json(common::submit(json!({"tags":["2"]})))
            .await
            .assert_submitted();
        assert_eq!(links().await, json!([[2, "editor"]]));
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state.tags", json!(["2"]))
            .equals(
                "page.schema.0.schema.0.props.optionLabels",
                json!({"2":"Blue"}),
            );
        app.post(METHODS)
            .json(common::submit(json!({"tags":["3"]})))
            .await
            .assert_errors(&["tags"]);
        app.post(METHODS)
            .json(common::submit(json!({"tags":[]})))
            .await
            .assert_submitted();
        assert_eq!(links().await, json!([]));
    })
    .await;
}

#[expect(
    clippy::needless_pass_by_value,
    reason = "tests pass `json!()` values straight in"
)]
fn options_page(component: &str, search: Value, page: u64, state: Value) -> Value {
    common::call(
        component,
        "optionsPage",
        json!({"search":search,"page":page}),
        state,
    )
}

fn values(page: &Value) -> Value {
    page["options"]
        .as_array()
        .unwrap()
        .iter()
        .map(|option| option["value"].clone())
        .collect()
}

#[laravel::test]
async fn another_field_can_link_records_without_mapping_its_name_to_a_column() {
    let [author, _] = fields();
    let source = author.clone().preload(true).association().unwrap();
    let mut field = TextInput::new("writer")
        .attribute(Post::author_id)
        .helper_text(move |context| {
            let source = source.clone();
            async move {
                let options = source.options_page(&context, None, 1).await?.options;
                assert_eq!(options.len(), 2);
                assert_eq!(
                    json!(
                        source
                            .options_page(&context, Some("navy".to_owned()), 1)
                            .await?
                            .options
                    ),
                    fixture()["results"]
                );
                assert_eq!(
                    source.option_labels(&context, &["1", "2", "3"]).await?,
                    options
                );
                Ok("Select an author".to_owned())
            }
        });
    field.base_mut().association = author.association();
    let app = edit_app(Form::new("settings").schema([field]));
    app.scope(async || {
        seed().await.unwrap();
        let post = Post::create().author_id(1).await.unwrap();
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.state.writer", "1");
        app.post(METHODS)
            .json(common::submit(json!({"writer":"3"})))
            .await
            .assert_errors(&["writer"]);
        app.post(METHODS)
            .json(common::submit(json!({"writer":"2"})))
            .await
            .assert_submitted();
        assert_eq!(
            Post::find_or_fail(post.id).await.unwrap().author_id,
            Some(2)
        );
    })
    .await;
}

#[laravel::test]
async fn excluded_or_disabled_associations_are_not_synchronized() {
    let [author, tags] = fields();
    let app =
        edit_app(Form::new("settings").schema([author.submitted(false), tags.disabled(true)]));
    app.scope(async || {
        seed().await.unwrap();
        let post = Post::create().author_id(1).await.unwrap();
        Link::create()
            .post_id(post.id)
            .tag_id(1)
            .role("reader")
            .await
            .unwrap();
        app.post(METHODS)
            .json(common::submit(fixture()["edit"].clone()))
            .await
            .assert_submitted();
        assert_eq!(
            Post::find_or_fail(post.id).await.unwrap().author_id,
            Some(1)
        );
        assert_eq!(links().await, json!([[1, "reader"]]));
    })
    .await;
}

#[laravel::test]
async fn associations_belong_to_their_own_repeater_row() {
    let app = edit_app(
        Form::new("settings").schema([Repeater::new("replies")
            .relationship(Post::replies)
            .schema(fields())]),
    );
    app.scope(async || {
        seed().await.unwrap();
        let post = Post::create().author_id(1).await.unwrap();
        let reply = post.replies().create().author_id(2).await.unwrap();
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let mut state = page.prop("page.schema.0.props.state").unwrap().clone();
        let row = format!("replies.{}", state["replies"][0].as_str().unwrap());
        assert_eq!(state[format!("{row}.author_id")], "2");
        state[format!("{row}.author_id")] = json!("1");
        state[format!("{row}.tags")] = json!(["1", "2"]);
        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_submitted();
        assert_eq!(
            Post::find_or_fail(reply.id).await.unwrap().author_id,
            Some(1)
        );
        assert_eq!(
            Link::query().pluck(Link::post_id).await.unwrap(),
            [reply.id, reply.id]
        );
    })
    .await;
}

#[laravel::test]
async fn a_concurrent_attachment_conflicts_with_a_different_selection() {
    let app = edit_app(
        Form::new("settings")
            .protect_against_conflicts(true)
            .schema(fields()),
    );
    app.scope(async || {
        seed().await.unwrap();
        let post = Post::create().author_id(1).await.unwrap();
        Link::create()
            .post_id(post.id)
            .tag_id(1)
            .role("reader")
            .await
            .unwrap();
        let response = app.get(PAGE).await;
        let page = response.assert_ok().assert_inertia();
        let mut request = common::submit(json!({"author_id":"1","tags":["3"]}));
        request["editBaseline"] = page
            .prop("page.schema.0.props.editBaseline")
            .unwrap()
            .clone();
        Link::create()
            .post_id(post.id)
            .tag_id(2)
            .role("reader")
            .await
            .unwrap();
        let result = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(result["conflict"]["fields"][0]["path"], "tags", "{result}");
        assert_eq!(links().await, json!([[1, "reader"], [2, "reader"]]));
    })
    .await;
}

#[laravel::test]
async fn a_live_change_updates_search_and_options_together_without_a_browser_expression() {
    let field = Select::new(Post::author_id)
        .label("Author id")
        .relationship_without_title(Post::author)
        .authorize_option_using(|_, record: User| async move { Ok(record.allowed) })
        .get_option_label_from_record_using(|_, record: User| async move { Ok(record.email) })
        .searchable(state("mode").is("search"));
    let app = edit_app(
        Form::new("settings").schema((TextInput::new("mode").default("list").live(true), field)),
    );
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(2).await.unwrap();
        app.get(PAGE)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.schema.1.props.label", "Author id")
            .equals("page.schema.0.schema.1.props.searchesPages", true)
            .missing("page.schema.0.schema.1.expressions.searchable");
        for (mode, search, count) in [("search", true, 0), ("list", false, 2)] {
            let response = app
                .post(METHODS)
                .json(common::update(
                    "mode",
                    &json!({"mode":mode,"author_id":"2"}),
                ))
                .await
                .assert_ok()
                .json();
            let select = &response["schema"][1];
            assert_eq!(select["props"]["searchable"], search);
            assert!(select["expressions"].get("searchable").is_none());
            let state = json!({"mode":mode,"author_id":"2"});
            let page = app
                .post(METHODS)
                .json(options_page(
                    "settings.author_id",
                    Value::Null,
                    1,
                    state.clone(),
                ))
                .await
                .assert_ok()
                .json();
            assert_eq!(page["result"]["options"].as_array().unwrap().len(), count);
            app.post(METHODS)
                .json(options_page("settings.author_id", json!("ada"), 1, state))
                .await
                .assert_status(if search { 200 } else { 422 });
        }
    })
    .await;
}

#[laravel::test]
async fn a_persisted_belongs_to_requires_the_matching_typed_foreign_key() {
    for field in [Select::new("author_id"), Select::new(Post::parent_id)] {
        let app = edit_app(
            Form::new("settings").schema([field.relationship(Post::author, "name")]),
        );
        app.scope(async || {
            seed().await.unwrap();
            Post::create().author_id(1).await.unwrap();
            app.get(PAGE).await.assert_status(500);
        })
        .await;
    }
}

#[laravel::test]
async fn the_last_relationship_replaces_the_query_ignore_and_title_settings() {
    let field = Select::new(Post::parent_id)
        .relationship(Post::parent, Post::id)
        .relationship_ignore_record(true)
        .relationship_modify_query_using(|_, query: Builder<Post>, _| async move {
            Ok(query.filter(Post::id.gt(3)))
        })
        .get_option_label_from_record_using(|_, _: Post| async { Ok("old") })
        .relationship(Post::parent, |_| async { Ok(Post::author_id.into()) })
        .without_get_option_label_from_record_using()
        .force_search_case_insensitive(false)
        .force_search_case_insensitive(true);
    let app = edit_app(Form::new("settings").schema([field]));
    app.scope(async || {
        seed().await.unwrap();
        db::table("posts")
            .insert(db::values! { id: 1, author_id: 2 })
            .await
            .unwrap();
        let request = options_page("settings.parent_id", Value::Null, 1, json!({}));
        assert_eq!(
            app.post(METHODS).json(request).await.assert_ok().json()["result"]["options"],
            json!([{"value":"1","label":"2"}])
        );
    })
    .await;
}

#[laravel::test]
async fn disabling_forced_case_insensitivity_uses_database_like() {
    let [author, _] = fields();
    let app = edit_app(Form::new("settings").schema([author.force_search_case_insensitive(false)]));
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        let expected = User::query()
            .filter(User::email.like("%NAVY%") & User::allowed.eq(true))
            .get()
            .await
            .unwrap();
        let request = options_page(
            "settings.author_id",
            json!("NAVY"),
            1,
            json!({"author_id":"1"}),
        );
        let response = app.post(METHODS).json(request).await.assert_ok().json();
        let count = if db::default_connection().unwrap().driver() == db::Driver::Postgres {
            0
        } else {
            expected.len()
        };
        assert_eq!(
            response["result"]["options"].as_array().unwrap().len(),
            count
        );
    })
    .await;
}

#[test]
fn relationship_settings_require_a_relationship_without_evaluating_callbacks() {
    let select = || Select::new("author_id");
    let invalid = |field: Select| {
        assert!(field.validate().unwrap_err()[0].contains("relationship()"));
    };
    invalid(select().searchable([User::name]));
    invalid(select().authorize_option_using(|_, _: User| async { Ok(true) }));
    invalid(select().get_option_label_from_record_using(|_, _: User| async { Ok("label") }));
    invalid(
        select()
            .relationship_modify_query_using(|_, query: Builder<User>, _| async move { Ok(query) }),
    );
    invalid(select().relationship_ignore_record(true));
    invalid(select().preload(|_| async { Ok(false) }));
    invalid(select().force_search_case_insensitive(true));
    invalid(select().pivot_data(json!({"role":"editor"})));
    select()
        .searchable([User::name])
        .searchable(false)
        .preload(true)
        .preload(false)
        .relationship_ignore_record(true)
        .relationship_ignore_record(false)
        .force_search_case_insensitive(true)
        .force_search_case_insensitive(false)
        .validate()
        .unwrap();
}

#[laravel::test]
async fn a_relationship_without_a_title_requires_a_record_label() {
    let field = Select::new(Post::author_id)
        .relationship_without_title(Post::author)
        .get_option_label_from_record_using(|_, _: User| async { Ok("label") })
        .without_get_option_label_from_record_using();
    let error = edit_app(Form::new("settings").schema([field]))
        .boot()
        .await
        .unwrap_err();
    assert!(
        error
            .to_string()
            .contains("get_option_label_from_record_using"),
        "{error}"
    );
}

#[laravel::test]
async fn an_explicit_multiple_setting_must_match_the_relationship() {
    for mismatch in [
        Select::new("tags")
            .relationship(Post::tags, Tag::name)
            .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) })
            .multiple(false),
        Select::new(Post::author_id)
            .multiple(true)
            .relationship(Post::author, User::name),
    ] {
        let error = edit_app(Form::new("settings").schema([mismatch]))
            .boot()
            .await
            .unwrap_err();
        assert!(error.to_string().contains("belongs_to_many"), "{error}");
    }
}

#[laravel::test]
async fn every_related_record_is_offered_and_saved_without_authorize_option_using() {
    let app = edit_app(
        Form::new("settings")
            .schema([Select::new(Post::author_id).relationship(Post::author, User::name)]),
    );
    app.scope(async || {
        seed().await.unwrap();
        Post::create().author_id(1).await.unwrap();
        let request = options_page("settings.author_id", Value::Null, 1, json!({}));
        assert_eq!(
            app.post(METHODS).json(request).await.assert_ok().json()["result"]["options"],
            json!([
                {"value": "1", "label": "Ada"},
                {"value": "3", "label": "Eve"},
                {"value": "2", "label": "Grace"},
            ])
        );
        app.post(METHODS)
            .json(common::submit(json!({"author_id": "4"})))
            .await
            .assert_errors(&["author_id"]);
        app.post(METHODS)
            .json(common::submit(json!({"author_id": "3"})))
            .await
            .assert_submitted();
        assert_eq!(
            Post::query().first_or_fail().await.unwrap().author_id,
            Some(3)
        );
    })
    .await;
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test follows one filter through its reads, rejections and option pages"
)]
async fn a_relationship_filter_matches_any_authorized_choice_or_records_without_one() {
    let table = Table::new()
        .key("posts")
        .query(Post::query())
        .columns([TextColumn::new(Post::title)])
        .filters([
            SelectFilter::new("author")
                .relationship(Post::author, User::name)
                .authorize_option_using(|_, record: User| async move { Ok(record.allowed) })
                .multiple(true)
                .searchable(true)
                .preload(true)
                .empty_relationship_option(true)
                .empty_relationship_option_label("Nobody"),
            SelectFilter::new("tags")
                .relationship(Post::tags, Tag::name)
                .authorize_option_using(|_, record: Tag| async move { Ok(record.allowed) }),
        ]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([table])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        seed().await.unwrap();
        for (id, author) in [(1, Some(1)), (2, Some(2)), (3, None), (4, Some(3))] {
            db::table("posts")
                .insert(db::values! { id: id, title: format!("Post {id}"), author_id: author })
                .await
                .unwrap();
        }
        for (post, tag) in [(1, 2), (2, 4), (3, 2)] {
            db::table("post_tag")
                .insert(db::values! { post_id: post, tag_id: tag, role: "editor" })
                .await
                .unwrap();
        }
        let read = |filters: Value| {
            app.post(METHODS).json(common::call(
                "posts",
                "getRecords",
                json!({"filters": filters}),
                json!({}),
            ))
        };
        let keys = |response: &Value| -> Vec<String> {
            response["result"]["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| record["key"].as_str().unwrap().to_owned())
                .collect()
        };

        let response = read(json!({"author": ["1", "__empty", 1]})).await;
        let result = response
            .assert_ok()
            .assert_json_path("result.appliedFilters.author", json!(["1", "__empty", 1]))
            .json();
        assert_eq!(keys(&result), ["1", "3"]);
        let author = result["result"]["filters"][0]["props"].clone();
        assert_eq!(author["multiple"], true);
        assert_eq!(author["placeholder"], "All");
        assert_eq!(author["optionLabels"], json!({"__empty": "Nobody", "1": "Ada"}));

        let response = read(json!({"tags": "2"})).await;
        assert_eq!(keys(&response.assert_ok().json()), ["1", "3"]);

        // An unauthorized record, a missing one, a single value for a multiple filter, or the
        // empty option of a filter without one.
        for filters in [
            json!({"author": ["3"]}),
            json!({"author": ["9"]}),
            json!({"author": "1"}),
            json!({"tags": "4"}),
            json!({"tags": ["2"]}),
            json!({"tags": "__empty"}),
        ] {
            read(filters).await.assert_status(422);
        }

        let options = |arguments: Value| {
            app.post(METHODS).json(common::call(
                "posts",
                "searchTableFilterOptions",
                json!({"filter": "author", "method": "optionsPage", "arguments": arguments}),
                json!({}),
            ))
        };
        options(json!({"search": null, "page": 1}))
            .await
            .assert_ok()
            .assert_json_path(
                "result.options",
                json!([
                    {"value": "__empty", "label": "Nobody"},
                    {"value": "1", "label": "Ada"},
                    {"value": "2", "label": "Grace"},
                ]),
            );
        options(json!({"search": "gra", "page": 1}))
            .await
            .assert_ok()
            .assert_json_path("result.options", json!([{"value": "2", "label": "Grace"}]));
        options(json!({"search": "nob", "page": 1}))
            .await
            .assert_ok()
            .assert_json_path(
                "result.options",
                json!([{"value": "__empty", "label": "Nobody"}]),
            );
        app.post(METHODS)
            .json(common::call(
                "posts",
                "searchTableFilterOptions",
                json!({"filter": "title", "method": "optionsPage", "arguments": {"search": null, "page": 1}}),
                json!({}),
            ))
            .await
            .assert_not_found();
    })
    .await;
}

#[laravel::test]
async fn a_relationship_filter_requires_a_model_query() {
    for (filters, status) in [(true, 500), (false, 200)] {
        let author = SelectFilter::new("author").relationship(Post::author, User::name);
        let title = SelectFilter::new("title").options([("Oak", "Oak")]);
        let table = Table::new()
            .key("posts")
            .records(|_, _| async { Ok(Vec::<Record<String>>::new()) })
            .columns([TextColumn::new("title")]);
        let table = if filters {
            table.filters((title, author))
        } else {
            table.filters([title])
        };
        let app =
            common::configure(
                [Panel::new("admin").pages([Page::new("settings").content([table])])],
            )
            .with_migrations(migrations())
            .create();
        app.scope(async || {
            app.post(METHODS)
                .json(common::call("posts", "getRecords", json!({}), json!({})))
                .await
                .assert_status(status);
        })
        .await;
    }
}
