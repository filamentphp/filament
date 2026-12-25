use laravel::model::model;
use laravel::numeric::Decimal;
use laravel::time::Timestamp;

#[model]
pub struct Product {
    pub id: u64,
    pub name: String,
    pub price: Decimal,
    pub stock: i64,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
