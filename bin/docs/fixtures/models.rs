use filament::Context;
use filament::persistence::Operation;
use laravel::auth::{Authenticatable, RememberToken, policy};
use laravel::hash::PasswordHash;
use laravel::model::{HasMany, HasOne, model};

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub email: String,
    pub organization_id: u64,
    pub editor: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

#[model]
pub struct Project {
    pub id: u64,
    pub organization_id: u64,
    pub name: String,
    pub status: String,
    pub active: bool,
    pub budget: i64,
    pub spent: i64,
}

#[model]
pub struct Post {
    pub id: u64,
    pub user_id: u64,
    pub title: String,
    pub body: Option<String>,
    pub slug: String,
    #[has_one]
    pub metadata: HasOne<PostMetadata>,
    #[has_many]
    pub comments: HasMany<Comment>,
    #[has_many]
    pub notes: HasMany<PostNote>,
}

#[model]
pub struct PostMetadata {
    pub id: u64,
    pub post_id: u64,
    pub summary: String,
}

#[model]
pub struct Comment {
    pub id: u64,
    pub post_id: u64,
    pub body: String,
    pub position: i64,
}

#[model]
pub struct PostNote {
    pub id: u64,
    pub post_id: u64,
    pub body: String,
}

#[model]
pub struct Order {
    pub id: u64,
    #[has_many]
    pub order_products: HasMany<OrderProduct>,
}

#[model]
pub struct OrderProduct {
    pub id: u64,
    pub order_id: u64,
    pub product_id: u64,
    pub quantity: i64,
}

pub struct PostPolicy;

#[policy]
impl PostPolicy {
    pub fn update(user: &User, post: &Post) -> bool {
        user.id == post.user_id
    }
}

// The guides require application-owned authorization. These compile-only
// fixtures deny access; they do not stand in for a tested application policy.
pub async fn authorize_post(_: Context, _: Operation) -> laravel::Result<()> {
    Err(laravel::Error::msg("application policy required"))
}

pub async fn authorize_comment(_: Context, _: Operation) -> laravel::Result<()> {
    Err(laravel::Error::msg("application policy required"))
}

pub async fn sync_catalogue(_: &User) -> laravel::Result<u64> {
    Err(laravel::Error::msg("application policy required"))
}
