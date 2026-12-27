use laravel::model::model;
use laravel::time::Timestamp;

/// An invoice to a customer.
#[model]
pub struct Invoice {
    pub id: u64,
    pub customer: String,
    /// The amount in minor units, such as pence.
    pub amount: u64,
    pub currency: String,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}
