use filament::actions::{Action, ActionFailed, BulkStatus};
use filament::forms::TextInput;
use filament::query_builder::TextConstraint;
use filament::resources::filters::{Filter, QueryBuilder, TextFilter};
use filament::resources::{Attribute, RecordList, Resource};
use laravel::db::{self, Builder, values};
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Project, User, archive_project, common, editor, migrations, scoped_projects};

async fn seed() -> laravel::Result<Value> {
    let case: Value =
        serde_json::from_str(include_str!("../../../../conformance/bulk-actions.json"))?;
    for status in ["open", "closed"] {
        for key in case[status].as_array().unwrap() {
            db::table("projects")
                .insert(values! {
                    id: key.as_u64().unwrap(), organization_id: 7, active: true,
                    name: "Launch", status: status, budget: 1,
                })
                .await?;
        }
    }
    Ok(case)
}

fn projects(case: &Value) -> Resource<Project, User> {
    scoped_projects()
        .attributes([Attribute::new(Project::status)])
        .list(
            RecordList::new()
                .filters([TextFilter::new(Project::status)])
                .paginated([case["pageSize"].as_u64().unwrap()]),
        )
        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])
}

async fn archive(_: &User, mut project: Project, status: String) -> laravel::Result<()> {
    assert!(db::in_transaction()?);
    if project.id == 4 {
        return Err(laravel::abort(403));
    }
    project.update().status(status).await?;
    match project.id {
        5 => Err(ActionFailed.into()),
        7 => Err(laravel::Error::msg("lost the archive service response")),
        _ => Ok(()),
    }
}

#[laravel::test]
async fn query_builder_bulk_selection_rejects_skipped_fields_even_without_matches()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        super::seed().await?;
        let user = editor();
        let projects = scoped_projects()
            .attributes([
                Attribute::new(Project::name),
                Attribute::new(Project::organization_id),
            ])
            .list(RecordList::new().filters([QueryBuilder::new().constraints([
                TextConstraint::new(Project::name),
                TextConstraint::new("tenant").attribute(Project::organization_id),
            ])]));
        for (constraint, text, permitted) in [
            ("tenant", "7", false),
            ("tenant", "9", false),
            ("name", "Oak", true),
            ("name", "Missing", true),
        ] {
            let group = json!({"boolean":"and","rules":[
                {"constraint":constraint,"operator":"equals","settings":{"text":text}}
            ]});
            let selected = projects
                .select_records(&user, [1])
                .filter("queryBuilder", group.clone())
                .await;
            let all = projects
                .select_all_records(&user)
                .filter("queryBuilder", group)
                .await;
            for result in [selected, all] {
                if permitted {
                    result?;
                } else {
                    assert_eq!(
                        result.err().unwrap().to_string(),
                        "unavailable resource attribute"
                    );
                }
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_and_bulk_selection_share_validated_conditions_and_mandatory_scope()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        super::seed().await?;
        let user = editor();
        let action = Action::new("archive").record_handler(archive_project);
        let projects = scoped_projects()
            .actions([&action])
            .attributes([Attribute::new(Project::name).sortable(true)])
            .list(
                RecordList::new()
                    .sort_query("priority", |_, _: Builder<Project>, _| {
                        panic!("a bulk selection has no order")
                    })
                    .default_sort("priority")
                    .filter(Project::active.eq(true))
                    .filters([
                        Filter::new("cost")
                            .form([TextInput::new("from").integer().required(true)])
                            .query(|_, query: Builder<Project>, data| {
                                query.filter(Project::budget.ge(data["from"].as_i64().unwrap()))
                            }),
                        Filter::new("replacement").base_query(|_, _, _| Project::query()),
                    ]),
            );
        let page = projects
            .paginate(&user)
            .sort(Project::name)
            .filter("cost", json!({"from":"50"}))
            .filter("replacement", true)
            .await?;
        assert_eq!(
            page.items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>(),
            [1, 8]
        );
        assert!(
            projects
                .select_all_records(&user)
                .filter("cost", json!({"from": "bad"}))
                .await
                .is_err()
        );
        let selection = projects
            .select_all_records(&user)
            .filter("cost", json!({"from": "50"}))
            .await?;
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .filter("cost", json!({"from": 60}))
                .await
                .is_err()
        );
        let results = action
            .run_bulk(&projects, &user, &selection)
            .filter("cost", json!({"from": 50}))
            .await?;
        assert_eq!(results.len(), 2);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn selected_keys_are_frozen_across_pages_and_bound_to_the_registered_action_scope()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        let action = Action::new("archive").record_handler(archive_project);
        let other = projects(&case).actions([&action]);
        let projects = projects(&case).actions([&action]);
        let keys: Vec<u64> = serde_json::from_value(case["include"].clone())?;
        let selection = projects
            .select_records(&user, (100..=400).chain(keys))
            .list("active")
            .filter("status", "open")
            .await?;
        assert!(
            projects
                .select_all_records(&user)
                .filter("unknown", true)
                .await
                .is_err()
        );
        assert!(action.run_bulk(&other, &user, &selection).await.is_err());
        assert!(
            action
                .run_bulk(&projects, &User { id: 2, ..editor() }, &selection)
                .await
                .is_err()
        );
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .without_filters()
                .await
                .is_err()
        );
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .filter(Project::status, "closed")
                .await
                .is_err()
        );
        let substitute = Action::new("archive").record_handler(archive_project);
        assert!(
            substitute
                .run_bulk(&projects, &user, &selection)
                .await
                .is_err()
        );
        db::transaction(async |_| {
            assert!(action.run_bulk(&projects, &user, &selection).await.is_err());
            Ok(())
        })
        .await?;
        assert_eq!(
            Project::query()
                .filter(Project::active.eq(false))
                .count()
                .await?,
            0
        );
        let results = action
            .run_bulk(&projects, &user, &selection)
            .filter(Project::status, "open")
            .await?;
        assert_eq!(json!(results), case["included"]);
        let empty = projects.select_records(&user, []).await?;
        assert!(action.run_bulk(&projects, &user, &empty).await?.is_empty());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_never_adds_new_matches_and_rolls_back_each_unsuccessful_write()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        let action = Action::new("archive").handler(archive);
        let projects = projects(&case).actions([&action]);
        let except: Vec<u64> = serde_json::from_value(case["except"].clone())?;
        let selection = projects
            .select_all_records(&user)
            .filter(Project::status, "open")
            .except(except)
            .await?;
        Project::find_or_fail(3)
            .await?
            .update()
            .status("closed")
            .await?;
        Project::find_or_fail(9)
            .await?
            .update()
            .status("open")
            .await?;
        let results = action
            .run_bulk(&projects, &user, &selection, "archived".to_owned())
            .continue_using(|result| result.status != BulkStatus::Unknown)
            .await?;
        assert_eq!(json!(results), case["mixed"]);
        let committed = Project::query()
            .filter(Project::status.eq("archived"))
            .order_by(Project::id.asc())
            .pluck(Project::id)
            .await?;
        assert_eq!(json!(committed), case["committed"]);
        for (keys, expected) in [
            ([4, 5, 6], BulkStatus::Failed),
            ([4, 7, 8], BulkStatus::Unknown),
        ] {
            let selection = projects.select_records(&user, keys).await?;
            let results = action
                .run_bulk(&projects, &user, &selection, "other".to_owned())
                .await?;
            assert_eq!(
                results
                    .iter()
                    .map(|result| result.status)
                    .collect::<Vec<_>>(),
                [BulkStatus::Rejected, expected, BulkStatus::Unattempted]
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_orders_string_keys_and_never_reports_a_post_commit_error_as_a_rollback()
-> laravel::Result<()> {
    async fn publish(_: &User, mut project: Project) -> laravel::Result<()> {
        project.update().status("published").await?;
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    }

    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        db::table("projects")
            .insert(values! {
                id: 10, organization_id: 7, active: true, name: "New", status: "open", budget: 1,
            })
            .await?;
        let user = editor();
        let action = Action::new("publish").record_handler(publish);
        let projects = projects(&case).actions([&action]);
        let selection = projects.select_records(&user, [2, 10]).await?;
        let results = action.run_bulk(&projects, &user, &selection).await?;
        assert_eq!(
            json!(results),
            json!([
                {"key":"10","status":"unknown"}, {"key":"2","status":"unattempted"}
            ])
        );
        assert_eq!(Project::find_or_fail(10).await?.status, "published");
        assert_eq!(Project::find_or_fail(2).await?.status, "open");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_rechecks_the_list_view_policy_and_original_revision_without_expanding_access()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let mut user = editor();
        let action = Action::new("archive")
            .record_handler(archive_project)
            .requires_read_identifier(true);
        let projects = projects(&case)
            .authorize_record_using(|user: &User, project: &Project| {
                project.id != if user.email == "changed" { 3 } else { 8 }
            })
            .read_identifier_using(|project| project.budget)
            .actions([&action]);
        let selection = projects
            .select_records(&user, [1, 2, 3, 4, 6, 8])
            .list("active")
            .await?;
        Project::find_or_fail(1).await?.update().budget(2).await?;
        Project::query().filter(Project::id.eq(2)).delete().await?;
        Project::find_or_fail(4)
            .await?
            .update()
            .active(false)
            .await?;
        user.email = "changed".to_owned();
        let results = action.run_bulk(&projects, &user, &selection).await?;
        assert_eq!(
            json!(results),
            json!([
                {"key":"1","status":"rejected"}, {"key":"2","status":"rejected"},
                {"key":"3","status":"rejected"}, {"key":"4","status":"rejected"},
                {"key":"6","status":"completed"}
            ])
        );
        assert_eq!(
            Project::query()
                .filter(Project::active.eq(false))
                .order_by(Project::id.asc())
                .pluck(Project::id)
                .await?,
            [4, 6]
        );
        Ok(())
    })
    .await
}
