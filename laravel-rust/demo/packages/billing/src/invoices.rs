use filament::actions::CreateAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;
use filament::{Context, Heroicon, Schema};
use laravel::OrAbort;
use laravel::auth::Authenticatable;
use serde_json::json;

use crate::{AmountInput, Invoice, currency};

pub(crate) fn resource<User: Authenticatable>() -> Resource<Invoice, User> {
    let invoices = Resource::new(Invoice::query)
        .form(Schema::new((
            TextInput::new(Invoice::customer)
                .required(true)
                .max_length(255),
            AmountInput::new("amount")
                .required(true)
                .currency(|context: Context| async move { currency(&context) }),
        )))
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Invoice::customer).sortable(true),
                    TextColumn::new(Invoice::amount).format_state_using(|_, state| async move {
                        let amount: u64 = serde_json::from_value(state)?;
                        Ok(json!(format_amount(amount)))
                    }),
                    TextColumn::new(Invoice::currency),
                ])
                .default_sort(Invoice::customer)
        })
        .actions([&create_action::<User>()]);
    let create = invoices
        .action("create")
        .expect("registered create action")
        .icon(Heroicon::Plus);

    invoices.pages([("index", ListRecords::route("/").header_actions([create]))])
}

fn create_action<User: Authenticatable>() -> CreateAction<Invoice> {
    CreateAction::new()
        .create_another(false)
        .mutate_data_using(|context, mut data| async move {
            let amount = data["amount"].as_str().or_abort(422)?.to_owned();
            let (units, cents) = amount.split_once('.').unwrap_or((&amount, ""));
            let amount = units.parse::<u64>()? * 100 + format!("{cents:0<2}").parse::<u64>()?;

            data.set(Invoice::amount, amount)?;
            data.set(Invoice::currency, currency(&context)?)?;
            Ok(data)
        })
        .success_redirect_url(|context: Context| async move {
            context
                .resource::<Invoice, User>("invoices")?
                .url()
                .context(&context)
                .absolute(false)
                .build()
        })
}

/// `amount`, in minor units, with two decimals and thousands separators, such as `1,200.00`.
fn format_amount(amount: u64) -> String {
    let units = (amount / 100).to_string();
    let mut formatted = String::new();
    for (index, digit) in units.chars().enumerate() {
        if index > 0 && (units.len() - index).is_multiple_of(3) {
            formatted.push(',');
        }
        formatted.push(digit);
    }
    format!("{formatted}.{:02}", amount % 100)
}
