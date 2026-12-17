use laravel::db::seeder;
use laravel::hash;
use laravel::model::create;

use crate::models::{Post, User};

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
    if let Some(user) = User::query().filter(User::email.eq(email)).first().await? {
        if !user.is_admin
            || user.email_verified_at.is_none()
            || !hash::check("password", &user.password).await
        {
            return Err(laravel::Error::msg(
                "change the existing user’s email address before seeding admin@example.com",
            ));
        }
    } else {
        create!(User::factory().admin() {
            name: "Demo Admin",
            email: email,
        })
        .await?;
    }

    Ok(())
}
