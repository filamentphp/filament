use acme_billing::Invoice;
use laravel::db::seeder;
use laravel::hash;
use laravel::model::create;
use laravel::numeric::Decimal;
use laravel::str::Str;
use laravel::time::civil::Date;

use crate::models::{
    Organization, Post, Product, Project, ProjectBrief, ProjectTemplate, Task, User,
};

#[seeder(default, without_events)]
pub async fn database() -> laravel::Result<()> {
    projects().await?;

    let user = create!(User::factory() {
        name: "Test User",
        email: "test@example.com",
    })
    .await?;

    let other_user = create!(User::factory() {
        name: "Other Author",
        email: "author@example.com",
    })
    .await?;

    for (author, title) in [
        (&user, "Welcome to the journal"),
        (&other_user, "Notes from another author"),
    ] {
        create!(Post::factory().for_(Post::user, author) {
            title: title,
        })
        .await?;
    }

    Ok(())
}

#[seeder(without_events)]
pub async fn admin() -> laravel::Result<()> {
    let email = "admin@example.com";
    let slugs = ["north", "south"];
    let owner_ids = Organization::query()
        .filter(Organization::slug.is_in(slugs))
        .pluck(Organization::user_id)
        .await?;
    let has_both_workspaces = owner_ids.len() == slugs.len();
    let mut user = User::query().filter(User::email.eq(email)).first().await?;
    if has_both_workspaces && user.is_none() {
        user = User::find(owner_ids[0]).await?;
    }

    let user_id = user.as_ref().map(|user| user.id);
    if owner_ids.iter().any(|id| Some(*id) != user_id) {
        return Err(laravel::Error::msg(
            "resolve conflicting workspace ownership before seeding admin@example.com",
        ));
    }

    let mut user = if let Some(user) = user {
        let matches_demo = has_both_workspaces
            || (user.email_verified_at.is_some() && hash::check("password", &user.password).await);
        if !user.is_admin || !matches_demo {
            return Err(laravel::Error::msg(
                "resolve the conflicting account before seeding admin@example.com",
            ));
        }
        user
    } else {
        create!(User::factory().admin() {
            name: "Demo Admin",
            email: email,
        })
        .await?
    };

    let colleague = "colleague@example.com";
    if !User::query()
        .filter(User::email.eq(colleague))
        .exists()
        .await?
    {
        create!(User::factory().admin() {
            name: "Demo Colleague",
            email: colleague,
        })
        .await?;
    }

    for slug in slugs {
        Organization::first_or_create(
            Organization::slug.eq(slug) & Organization::user_id.eq(user.id),
            create!(Organization {
                user_id: user.id,
                name: slug.headline(),
                slug
            }),
        )
        .await?;
    }
    user.update().manages_prices(true).await?;
    for (name, price, stock, published_at, is_featured) in [
        ("Oak desk lamp", "89.00", 24, Some("2026-03-02"), Some(true)),
        ("Felt desk mat", "29.50", 0, Some("2025-11-14"), Some(false)),
        ("Walnut bookends", "45.00", 12, None, None),
    ] {
        let mut product = Product::first_or_create(
            Product::name.eq(name),
            create!(Product {
                name,
                price: price.parse::<Decimal>()?,
                stock,
            }),
        )
        .await?;
        product
            .update()
            .published_at(published_at.map(str::parse::<Date>).transpose()?)
            .is_featured(is_featured)
            .await?;
    }

    for name in ["Product launch", "Design review", "Team retreat"] {
        ProjectTemplate::first_or_create(
            ProjectTemplate::name.eq(name),
            create!(ProjectTemplate { name }),
        )
        .await?;
    }
    for (customer, amount) in [("Northwind Traders", 120_000), ("Contoso", 4550)] {
        Invoice::first_or_create(
            Invoice::customer.eq(customer),
            create!(Invoice {
                customer,
                amount,
                currency: "GBP"
            }),
        )
        .await?;
    }

    Ok(())
}

/// The admin's sample projects, some with briefs, that the workspace's "Browser views" page reads.
#[seeder(without_events)]
pub async fn projects() -> laravel::Result<()> {
    admin().await?;
    let user = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let projects = [
        (
            "north",
            &[
                ("Website redesign", Some("Refresh the marketing site")),
                ("Mobile app", None),
                ("Customer portal", Some("Self-service billing and support")),
                ("Data warehouse", None),
                ("Brand guidelines", Some("One voice across every channel")),
                ("Partner API", None),
            ][..],
        ),
        (
            "south",
            &[
                ("Office move", Some("Relocate the team in March")),
                ("Hiring plan", None),
            ][..],
        ),
    ];
    for (slug, projects) in projects {
        let organization = Organization::query()
            .filter(Organization::slug.eq(slug) & Organization::user_id.eq(user.id))
            .first_or_fail()
            .await?;
        for &(name, summary) in projects {
            let project = Project::first_or_create(
                Project::organization_id.eq(organization.id) & Project::name.eq(name),
                create!(Project {
                    organization_id: organization.id,
                    owner: user.id.to_string(),
                    name
                }),
            )
            .await?;
            if name == "Website redesign" {
                for (position, task) in [
                    (1, "Review wireframes"),
                    (2, "Prepare launch copy"),
                    (3, "Schedule accessibility review"),
                ] {
                    Task::first_or_create(
                        Task::project_id.eq(project.id) & Task::name.eq(task),
                        create!(Task {
                            project_id: project.id,
                            name: task,
                            position
                        }),
                    )
                    .await?;
                }
                let templates = ProjectTemplate::query()
                    .filter(ProjectTemplate::name.is_in(["Design review", "Product launch"]))
                    .pluck(ProjectTemplate::id)
                    .await?;
                project.templates().attach_missing(templates).await?;
            }
            if let Some(summary) = summary {
                ProjectBrief::first_or_create(
                    ProjectBrief::project_id.eq(project.id),
                    create!(ProjectBrief {
                        project_id: project.id,
                        summary
                    }),
                )
                .await?;
            }
        }
    }

    Ok(())
}
