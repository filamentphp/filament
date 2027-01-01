use laravel::model::model;
use laravel::numeric::Decimal;
use laravel::time::Timestamp;
use laravel::time::civil::Date;

#[model]
pub struct Product {
    pub id: u64,
    pub name: String,
    pub price: Decimal,
    pub stock: i64,
    pub published_at: Option<Date>,
    pub is_featured: Option<bool>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
