use laravel::model::model;

#[model]
pub struct PostNote {
    pub id: u64,
    pub post_id: u64,
    pub body: String,
    pub position: i64,
}
