// The plugin crate that the examples in `laravel-rust/docs/02-panels/07-plugins.md` build up,
// at the root of the checked crate, which is also `acme_billing`.

pub struct Billing {
    pub(crate) currency: String,
}

impl Billing {
    pub fn new() -> Self {
        Self {
            currency: "USD".to_owned(),
        }
    }

    pub fn currency(mut self, currency: impl Into<String>) -> Self {
        self.currency = currency.into();
        self
    }
}

impl<User: laravel::auth::Authenticatable, Tenant> ::filament::Plugin<User, Tenant> for Billing
where
    ::filament::resources::RegisteredResource<Tenant>: From<::filament::resources::Resource<invoices::Invoice, User>>,
{
    fn register(&self, panel: ::filament::Panel<User, Tenant>) -> ::filament::Panel<User, Tenant> {
        panel.resources([invoices::resource::<User>()])
    }
}

pub mod invoices {
    use filament::resources::Resource;
    use laravel::auth::Authenticatable;

    pub use crate::models::Project as Invoice;

    pub fn resource<User: Authenticatable>() -> Resource<Invoice, User> {
        Resource::new(Invoice::query)
    }
}

pub mod forms {
    use filament::Context;
    use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
    use filament::props::{Prop, Props};

    #[derive(Clone, Debug)]
    pub struct AmountInput {
        field: FieldBase,
        currency: Prop<String>,
    }

    filament::field_builders!(AmountInput);

    impl AmountInput {
        pub fn new(name: impl Into<FieldName>) -> Self {
            Self {
                field: FieldBase::new("acme-amount-input", name),
                currency: Prop::fixed("USD".to_owned()),
            }
        }

        pub fn currency(mut self, currency: impl Into<Prop<String>>) -> Self {
            self.currency = currency.into();
            self
        }
    }

    impl Field for AmountInput {
        fn base(&self) -> &FieldBase {
            &self.field
        }

        fn base_mut(&mut self) -> &mut FieldBase {
            &mut self.field
        }

        fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
            Box::pin(Props::new().prop("currency", &self.currency, context))
        }
    }
}
