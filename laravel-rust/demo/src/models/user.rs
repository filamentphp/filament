use filament::HasTenants;
use laravel::auth::{Authenticatable, MustVerifyEmail, RememberToken, TwoFactorCredentials};
use laravel::crypt::Encrypted;
use laravel::hash::PasswordHash;
use laravel::mail::Address;
use laravel::model::{Faker, HasMany, IntoCreate, create, factory, model};
use laravel::time::Timestamp;

use crate::models::Organization;

#[model]
#[derive(Authenticatable, MustVerifyEmail)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub email_verified_at: Option<Timestamp>,
    #[default]
    pub is_admin: bool,
    #[default]
    pub manages_prices: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
    #[serde(skip)]
    pub two_factor: Option<Encrypted<TwoFactorCredentials>>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[has_many]
    pub organizations: HasMany<Organization>,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        self.organizations()
            .order_by(Organization::slug.asc())
            .get()
            .await
    }

    async fn can_access_tenant(&self, tenant: &Organization) -> laravel::Result<bool> {
        Ok(tenant.user_id == self.id)
    }

    fn get_current_tenant_label(&self, _: &Organization) -> Option<String> {
        Some("Workspace".to_owned())
    }
}

impl From<&User> for Address {
    fn from(user: &User) -> Self {
        Address::new(&user.email).with_name(&user.name)
    }
}

#[factory(User)]
pub struct UserFactory;

impl UserFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<User> {
        create!(User {
            name: fake.name(),
            email: fake.unique().email(),
            email_verified_at: laravel::now(),
            password: "password",
        })
    }

    pub fn admin(self) -> Self {
        self.state(|user, _| user.is_admin(true))
    }

    pub fn unverified(self) -> Self {
        self.state(|user, _| user.email_verified_at(None::<Timestamp>))
    }
}
