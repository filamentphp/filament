use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    transaction
        .schema()
        .create("invoices", |table| {
            table.id();
            table.string("customer");
            table.big_integer("amount").unsigned();
            table.string("currency").length(3);
            table.timestamps();
        })
        .await
}
