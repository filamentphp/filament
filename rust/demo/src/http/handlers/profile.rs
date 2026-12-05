use laravel::inertia::{self, Page, props};
use laravel::prelude::*;

#[laravel::input]
#[validate(anyone)]
pub struct UpdateProfile {
    #[validate(required, max_length(255))]
    name: String,
    #[validate(required, email)]
    email: String,
    #[validate(max_length(255))]
    website: Option<String>,
}

pub async fn edit() -> Page {
    inertia::render("Profile", props! {})
}

pub async fn update(Valid(profile): Valid<UpdateProfile>) -> Redirect {
    // The demo doesn't store profiles; it only shows Filament's fields round-tripping validation.
    tracing::info!(
        name = profile.name,
        email = profile.email,
        website = profile.website,
        "Profile saved"
    );

    Redirect::back()
}
