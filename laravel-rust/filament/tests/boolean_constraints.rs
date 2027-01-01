//! Boolean constraints match stored true and false exactly and describe them to records providers.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::query_builder::{BooleanConstraint, Constraint};
use filament::resources::filters::QueryBuilder;
use filament::resources::{RecordList, Resource};
use filament::tables::{Table, TextColumn};
use filament::{Attribute, Attributes, Page, Panel};
use laravel::Enum;
use laravel::auth::Access;
use laravel::db::{self, values};
use laravel::model::model;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

db::migrations!(fn boolean_projects = "tests/fixtures/boolean_constraints");

#[model(table = "boolean_projects")]
struct Project {
    id: u64,
    is_archived: bool,
    is_featured: Option<bool>,
    is_internal: Option<bool>,
    stock: Option<i64>,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    IsArchived,
    IsFeatured,
    IsInternal,
    Stock,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::IsArchived => Attribute::new(Project::is_archived),
            Self::IsFeatured => Attribute::new(Project::is_featured),
            Self::IsInternal => {
                Attribute::new(Project::is_internal).authorize_view(Access::deny_as_not_found())
            }
            Self::Stock => Attribute::new(Project::stock),
        }
    }
}

fn app() -> laravel::Application {
    common::configure([])
        .with_migrations(boolean_projects())
        .create()
}

async fn seed() -> laravel::Result<()> {
    for (id, is_archived, is_featured, stock) in [
        (1, true, Some(true), Some(0)),
        (2, false, Some(false), Some(1)),
        (3, false, None, None),
    ] {
        db::table("boolean_projects")
            .insert(values! {
                id: id,
                is_archived: is_archived,
                is_featured: is_featured,
                is_internal: is_featured,
                stock: stock,
            })
            .await?;
    }
    Ok(())
}

fn projects() -> Resource<Project, ()> {
    let constraints: [Constraint<()>; 2] = [
        BooleanConstraint::new(Project::is_archived),
        BooleanConstraint::new("is_featured").nullable(true),
    ];
    Resource::new(Project::query)
        .attributes([ProjectAttribute::IsArchived, ProjectAttribute::IsFeatured].as_slice())
        .list(RecordList::new().filters([QueryBuilder::new().constraints(constraints)]))
}

async fn matching(
    projects: &Resource<Project, ()>,
    constraint: &str,
    operator: &str,
    settings: Option<Value>,
) -> laravel::Result<Vec<u64>> {
    let mut rule = json!({"constraint":constraint,"operator":operator});
    if let Some(settings) = settings {
        rule["settings"] = settings;
    }
    let group = json!({"boolean":"and","rules":[rule]});
    let page = projects.paginate(&()).filter("queryBuilder", group).await?;
    Ok(page.items().iter().map(|record| record.key).collect())
}

#[laravel::test]
async fn boolean_constraints_match_true_and_false_exactly_and_count_false_as_filled()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed().await?;
        let projects = projects();
        for (constraint, operator, expected) in [
            ("is_archived", "isTrue", vec![1]),
            ("is_archived", "isTrue.inverse", vec![2, 3]),
            ("is_featured", "isTrue", vec![1]),
            ("is_featured", "isTrue.inverse", vec![2]),
            ("is_featured", "isFilled", vec![1, 2]),
            ("is_featured", "isFilled.inverse", vec![3]),
        ] {
            assert_eq!(
                matching(&projects, constraint, operator, None).await?,
                expected,
                "{constraint} {operator}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn boolean_constraints_describe_true_and_false_to_records_providers_as_values() {
    let selections = Arc::new(Mutex::new(Vec::new()));
    let seen = selections.clone();
    let table = Table::new()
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
        .records(move |_, options| {
            seen.lock().unwrap().push(
                options
                    .filters
                    .get("queryBuilder")
                    .map(|group| group["rules"].clone()),
            );
            async { Ok(Vec::new()) }
        });
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([table])])]);
    let rules = json!([
        {"constraint":"is_archived","operator":"isTrue"},
        {"constraint":"is_archived","operator":"isTrue.inverse"},
        {"constraint":"is_featured","operator":"isFilled.inverse"}
    ]);
    let request = |boolean: &str, rules: Value| {
        common::call(
            "projects",
            "getRecords",
            json!({"filters":{"queryBuilder":{"boolean":boolean,"rules":rules}}}),
            json!({}),
        )
    };
    app.post(common::PAGE)
        .json(request("or", rules.clone()))
        .await
        .assert_ok()
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Archived is true or Archived is false or Featured is blank",
        );
    assert_eq!(
        selections.lock().unwrap()[0],
        Some(json!([
            {"constraint":"is_archived","attribute":"is_archived","operator":"isTrue","value":true},
            {"constraint":"is_archived","attribute":"is_archived","operator":"isTrue.inverse","value":false},
            {"constraint":"is_featured","attribute":"is_featured","operator":"isFilled.inverse"}
        ]))
    );

    app.post(common::PAGE)
        .header("X-Locale", "ar")
        .json(request("and", json!([rules[1]])))
        .await
        .assert_ok()
        .assert_json_path("result.filterIndicators.0.label", "Archived خاطئ");
    app.get(common::PAGE)
        .header("X-Locale", "ar")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.filters.0.props.constraints.0.operators.0.label",
            "صحيح",
        )
        .equals(
            "page.schema.0.props.filters.0.props.constraints.0.operators.0.inverseLabel",
            "خاطئ",
        );
}

#[laravel::test]
async fn query_builder_infers_nullable_boolean_constraints_only_for_boolean_attributes_the_caller_can_view()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .attributes(ProjectAttribute::VARIANTS)
            .list(RecordList::new().filters([QueryBuilder::new()]));
        for (constraint, operator, expected) in [
            ("is_archived", "isTrue", vec![1]),
            ("is_archived", "isFilled", vec![1, 2, 3]),
            ("is_featured", "isTrue.inverse", vec![2]),
            ("is_featured", "isFilled.inverse", vec![3]),
        ] {
            assert_eq!(
                matching(&projects, constraint, operator, None).await?,
                expected,
                "{constraint} {operator}"
            );
        }
        for constraint in ["is_internal", "stock"] {
            assert_eq!(
                matching(&projects, constraint, "isTrue", None)
                    .await
                    .unwrap_err()
                    .status(),
                422,
                "{constraint}"
            );
        }
        Ok(())
    })
    .await
}
