use laravel::model::{HasMany, HasOne, model};
use laravel::time::Timestamp;

use crate::models::{ProjectBrief, Task};

#[model]
pub struct Project {
    pub id: u64,
    pub owner: String,
    pub name: String,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[has_many]
    pub tasks: HasMany<Task>,
    #[has_one]
    pub brief: HasOne<Option<ProjectBrief>>,
}
