use laravel::model::{BelongsToMany, join_row, model};
use laravel::time::Timestamp;

use crate::models::User;

#[model]
pub struct Organization {
    pub id: u64,
    pub user_id: u64,
    pub slug: String,
    pub name: Option<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[belongs_to_many]
    pub members: BelongsToMany<User, Membership>,
}

/// A user's membership of a workspace.
#[join_row(table = "organization_user")]
pub struct Membership {
    pub role: String,
}
