use laravel::db::seeder;
use laravel::model::create;

use crate::models::{Post, User};

#[seeder(default, without_events)]
pub async fn database() -> laravel::Result<()> {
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
