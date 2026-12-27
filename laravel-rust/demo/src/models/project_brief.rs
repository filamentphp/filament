use laravel::model::model;
use laravel::time::Timestamp;

#[model]
pub struct ProjectBrief {
    pub id: u64,
    pub project_id: u64,
    pub summary: String,
    #[default]
    pub is_locked: bool,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
