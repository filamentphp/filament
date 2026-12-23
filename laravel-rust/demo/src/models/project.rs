use laravel::model::{BelongsTo, HasMany, HasOne, model};
use laravel::time::Timestamp;

use crate::models::{Organization, ProjectBrief, Task};

#[model]
pub struct Project {
    pub id: u64,
    pub organization_id: Option<u64>,
    pub owner: String,
    pub name: String,
    #[default]
    pub follow_up: String,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[belongs_to]
    pub organization: BelongsTo<Option<Organization>>,
    #[has_many]
    pub tasks: HasMany<Task>,
    #[has_one]
    pub brief: HasOne<Option<ProjectBrief>>,
}
