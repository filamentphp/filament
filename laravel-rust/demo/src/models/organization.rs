use laravel::model::model;
use laravel::time::Timestamp;

#[model]
pub struct Organization {
    pub id: u64,
    pub user_id: u64,
    pub slug: String,
    pub name: Option<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
