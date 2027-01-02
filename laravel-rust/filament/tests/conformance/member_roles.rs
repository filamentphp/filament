//! The `member-roles` page of the `checkbox-list/relationship-*` cases, which link members to
//! roles through a relationship checkbox list.

use std::sync::{Arc, Mutex};

use filament::forms::{CheckboxList, Form, Select, TextInput};
use filament::persistence::ModelPersistence;
use filament::resources::filters::SelectFilter;
use filament::schemas::{Component, Text};
use filament::tables::{Table, TextColumn};
use filament::{Context, Page, Subject};
use laravel::db::{self, Builder, values};
use laravel::model::{BelongsToMany, model};
use serde_json::{Value, json};

db::migrations!(pub(super) fn migrations = "tests/fixtures/member_roles");

#[model(table = "conformance_members")]
pub(super) struct Member {
    id: u64,
    #[default]
    name: String,
    department: Option<String>,
    #[belongs_to_many(
        table = "conformance_member_role",
        foreign_join_key = "member_id",
        related_join_key = "role_id"
    )]
    roles: BelongsToMany<Role>,
}

#[model(table = "conformance_roles")]
pub(super) struct Role {
    id: u64,
    name: String,
    description: Option<String>,
    department: String,
    allowed: bool,
    active: bool,
}

#[model(table = "conformance_member_role")]
struct Link {
    id: u64,
    member_id: u64,
    role_id: u64,
    source: String,
}

/// Roles 1 to 5 of `relationship-checkbox-list.json` in support, 98 authorized active roles in
/// sales, and member 1 in support with the support roles 1, 4 and 5.
pub(super) async fn seed() -> laravel::Result<()> {
    let fixture: Value = serde_json::from_str(include_str!(
        "../../../../conformance/relationship-checkbox-list.json"
    ))?;
    for role in fixture["roles"].as_array().into_iter().flatten() {
        db::table("conformance_roles")
            .insert(values! {
                id: role["id"].as_u64(),
                name: role["name"].as_str(),
                description: role["description"].as_str(),
                department: "support",
                allowed: role["allowed"].as_bool(),
                active: role["active"].as_bool(),
            })
            .await?;
    }
    for id in 6..=103_u64 {
        db::table("conformance_roles")
            .insert(values! {
                id: id,
                name: format!("Role {id}"),
                department: "sales",
                allowed: true,
                active: true,
            })
            .await?;
    }
    db::table("conformance_members")
        .insert(values! { id: 1, name: "Original", department: "support" })
        .await?;
    // PostgreSQL doesn't advance a sequence after an explicit key, so the next member needs key 2.
    let connection = db::default_connection()?;
    if connection.driver() == db::Driver::Postgres {
        connection
            .query("SELECT setval(pg_get_serial_sequence('conformance_members', 'id'), 1)")
            .statement()
            .await?;
    }
    for role in [1_u64, 4, 5] {
        Link::create()
            .member_id(1)
            .role_id(role)
            .source("import")
            .await?;
    }
    Ok(())
}

fn department() -> Select {
    Select::new(Member::department)
        .options([("support", "Support"), ("sales", "Sales")])
        .live(true)
}

/// Allowed active roles of the chosen department, or of every department, in ID order.
fn roles() -> CheckboxList {
    CheckboxList::new("roles")
        .relationship(Member::roles, Role::name)
        .relationship_modify_query_using(|context: Context, query: Builder<Role>| async move {
            let query = query.filter(Role::active.eq(true));
            let query = match context.get_string("department") {
                Some(department) => query.filter(Role::department.eq(department)),
                None => query,
            };
            Ok(query.order_by(Role::id.asc()))
        })
        .authorize_option_using(|_, record: Role| async move { Ok(record.allowed) })
        .get_option_description_from_record_using(|_, record: Role| async move {
            Ok(record.description.unwrap_or_default())
        })
        .pivot_data(json!({ "source": "form" }))
}

/// Every link as `member/role: source`, in member then role order. Members are numbered in creation
/// order, since MySQL and MariaDB don't roll back the keys of rolled-back inserts.
fn links() -> Text {
    Text::new(|_: Context| async {
        let links = Link::query()
            .order_by(Link::member_id.asc())
            .order_by(Link::role_id.asc())
            .get()
            .await?;
        if links.is_empty() {
            return Ok("No links".to_owned());
        }
        let members = Member::query().order_by(Member::id.asc()).get().await?;
        let position = |key: u64| {
            members
                .iter()
                .position(|member| member.id == key)
                .map_or(0, |index| index + 1)
        };
        Ok(links
            .iter()
            .map(|link| {
                format!(
                    "{}/{}: {}",
                    position(link.member_id),
                    link.role_id,
                    link.source
                )
            })
            .collect::<Vec<_>>()
            .join(", "))
    })
    .key("links")
}

fn fields() -> Vec<Component> {
    vec![
        TextInput::new(Member::name).into(),
        department().into(),
        roles().into(),
        links().into(),
    ]
}

fn persistence() -> ModelPersistence<Member> {
    ModelPersistence::new().authorize_using(|_, _| async { Ok(()) })
}

fn first_member() -> Subject {
    Subject::of::<Member>().resolve_using(|_| async { Member::find_or_fail(1).await })
}

pub(super) fn page() -> Page {
    let received: Arc<Mutex<Option<Value>>> = Arc::default();
    let filled = Arc::clone(&received);
    Page::new("member-roles").content([
        Form::new("create")
            .persistence(persistence())
            .schema(fields()),
        Form::new("edit")
            .subject(first_member())
            .persistence(persistence())
            .schema(fields()),
        // Refills with the last submission, so the submitted schema follows it.
        super::recording_into(
            "preview",
            vec![department().into(), roles().into()],
            received,
        )
        .subject(first_member())
        .fill_using(move |_| {
            let values = filled.lock().expect("lock").clone();
            async move { Ok(values.unwrap_or_else(|| json!({ "department": "support" }))) }
        }),
    ])
}

/// Member 2, `Second`, linked to role 2, and member 3, `Third`, without roles.
pub(super) async fn seed_filters() -> laravel::Result<()> {
    for (id, name) in [(2_u64, "Second"), (3, "Third")] {
        db::table("conformance_members")
            .insert(values! { id: id, name: name, department: "support" })
            .await?;
    }
    Link::create()
        .member_id(2)
        .role_id(2)
        .source("import")
        .await?;
    Ok(())
}

/// The `member-role-filters` page, which filters members by their allowed active support roles.
pub(super) fn filters_page() -> Page {
    Page::new("member-role-filters").content([Table::new()
        .key("members")
        .query(Member::query())
        .columns([TextColumn::new(Member::name)])
        .filters([SelectFilter::new("roles")
            .relationship(Member::roles, Role::name)
            .relationship_modify_query_using(|_, query: Builder<Role>, _| async move {
                Ok(query
                    .filter(Role::active.eq(true))
                    .filter(Role::department.eq("support"))
                    .order_by(Role::id.asc()))
            })
            .authorize_option_using(|_, record: Role| async move { Ok(record.allowed) })
            .empty_relationship_option(true)
            .multiple(true)
            .searchable(true)
            .preload(true)
            .options_limit(2)
            .native(false)])])
}
