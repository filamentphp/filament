use acme_billing::Invoice;
use laravel::db::seeder;
use laravel::hash;
use laravel::model::create;
use laravel::numeric::Decimal;
use laravel::str::Str;

use crate::models::{Organization, Post, Product, ProjectTemplate, User};

#[seeder(default, without_events)]
pub async fn database() -> laravel::Result<()> {
    admin().await?;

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
    Product::first_or_create(
        Product::name.eq("Oak desk lamp"),
        create!(Product {
            name: "Oak desk lamp",
            price: "89.00".parse::<Decimal>()?,
            stock: 24,
        }),
    )
    .await?;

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
