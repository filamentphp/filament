use laravel::model::model;
use laravel::time::Timestamp;

#[model]
pub struct Task {
    pub id: u64,
    pub project_id: u64,
    pub name: String,
    #[default]
    pub position: i64,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
