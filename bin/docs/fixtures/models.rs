use filament::persistence::Operation;
use filament::{Attribute, Attributes, Context};
use laravel::auth::{Access, Authenticatable, RememberToken, TwoFactorCredentials, policy};
use laravel::crypt::Encrypted;
use laravel::hash::PasswordHash;
use laravel::mail::Address;
use laravel::model::{BelongsTo, BelongsToMany, HasMany, HasOne, join_row, model};
use laravel::time::Timestamp;
use laravel::validation::Rule;

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub organization_id: u64,
    pub is_admin: bool,
    pub editor: bool,
    pub can_view_orders: bool,
    pub can_change_totals: bool,
    pub prefers_dark: bool,
    pub email_verified_at: Option<Timestamp>,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
    #[serde(skip)]
    pub two_factor: Option<Encrypted<TwoFactorCredentials>>,
    #[belongs_to_many]
    pub roles: BelongsToMany<Role>,
}

#[model]
pub struct Role {
    pub id: u64,
    pub name: String,
    pub summary: String,
    pub assignable: bool,
    pub active: bool,
}

impl From<&User> for Address {
    fn from(user: &User) -> Self {
        Address::new(&user.email)
    }
}

#[model]
pub struct Organization {
    pub id: u64,
    pub user_id: u64,
    pub name: String,
    pub slug: String,
}

#[model]
pub struct Project {
    pub id: u64,
    pub organization_id: u64,
    pub owner_id: u64,
    pub sponsor_id: Option<u64>,
    pub name: String,
    pub status: String,
    pub active: bool,
    pub needs_call: bool,
    pub budget: i64,
    pub spent: i64,
    pub created_at: Timestamp,
    #[belongs_to]
    pub organization: BelongsTo<Organization>,
    #[belongs_to]
    pub sponsor: BelongsTo<Option<Organization>>,
    #[has_many]
    pub tasks: HasMany<Task>,
    #[has_one]
    pub brief: HasOne<Option<ProjectBrief>>,
    #[belongs_to_many]
    pub members: BelongsToMany<User, Membership>,
}

#[join_row(table = "project_user")]
pub struct Membership {
    pub role: Option<String>,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum MembershipAttribute {
    Role,
}

impl Attributes for MembershipAttribute {
    fn attribute(self) -> Attribute {
        let owns_project = |context: Context| async move {
            let project = context.subject::<Project>()?;
            let user = context.request().user::<User>().await?;
            Ok(Access::from(
                project
                    .zip(user)
                    .is_some_and(|(project, user)| project.owner_id == user.id),
            ))
        };
        Attribute::new("role")
            .label("Role")
            .rules([Rule::required()])
            .options([("manager", "Manager"), ("contributor", "Contributor")])
            .authorize_view(owns_project)
            .authorize_update(owns_project)
    }
}

#[model]
pub struct ProjectBrief {
    pub id: u64,
    pub project_id: u64,
    pub summary: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum ProjectAttribute {
    Name,
    CreatedAt,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Project::name).sortable(true),
            Self::CreatedAt => Attribute::new(Project::created_at).sortable(true),
        }
    }
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum UserAttribute {
    EmailVerifiedAt,
}

impl Attributes for UserAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::EmailVerifiedAt => Attribute::new(User::email_verified_at),
        }
    }
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum CountryAttribute {
    Name,
    Region,
}

impl Attributes for CountryAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new("name"),
            Self::Region => Attribute::new("region"),
        }
    }
}

#[model]
pub struct Task {
    pub id: u64,
    pub project_id: u64,
    pub organization_id: u64,
    pub title: String,
    pub open: bool,
    pub hours: i64,
    #[belongs_to]
    pub organization: BelongsTo<Organization>,
}

#[model]
pub struct Course {
    pub id: u64,
    pub name: String,
    #[has_many]
    pub lessons: HasMany<Lesson>,
    #[has_many(foreign_key = "course_id")]
    pub units: HasMany<Lesson>,
}

#[model]
pub struct Lesson {
    pub id: u64,
    pub course_id: u64,
    pub title: String,
    #[belongs_to]
    pub course: BelongsTo<Course>,
}

#[model]
pub struct Post {
    pub id: u64,
    pub user_id: u64,
    pub author_id: Option<u64>,
    pub title: String,
    pub body: Option<String>,
    pub slug: String,
    #[belongs_to]
    pub author: BelongsTo<Option<User>>,
    #[belongs_to_many]
    pub tags: BelongsToMany<Tag>,
    #[has_one]
    pub metadata: HasOne<PostMetadata>,
    #[has_many]
    pub comments: HasMany<Comment>,
    #[has_many]
    pub notes: HasMany<PostNote>,
}

#[model]
pub struct Tag {
    pub id: u64,
    pub name: String,
    pub active: bool,
}

#[model]
pub struct PostMetadata {
    pub id: u64,
    pub post_id: u64,
    pub summary: String,
}

#[model]
pub struct Comment {
    pub id: u64,
    pub post_id: u64,
    pub body: String,
    pub position: i64,
}

#[model]
pub struct PostNote {
    pub id: u64,
    pub post_id: u64,
    pub body: String,
}

#[model]
pub struct Order {
    pub id: u64,
    #[has_many]
    pub order_products: HasMany<OrderProduct>,
}

#[model]
pub struct OrderProduct {
    pub id: u64,
    pub order_id: u64,
    pub product_id: u64,
    pub quantity: i64,
}

pub struct PostPolicy;

#[policy]
impl PostPolicy {
    pub fn update(user: &User, post: &Post) -> bool {
        user.id == post.user_id
    }
}

// The guides require application-owned authorization. These compile-only
// fixtures deny access; they do not stand in for a tested application policy.
pub struct ProjectPolicy;

#[policy]
impl ProjectPolicy {
    pub fn access_app(_user: &User) -> bool {
        false
    }

    pub fn create(_user: &User) -> bool {
        false
    }

    pub fn view(_user: &User, _project: &Project) -> bool {
        false
    }
}

pub async fn authorize_post(_: Context, _: Operation) -> laravel::Result<()> {
    Err(laravel::Error::msg("application policy required"))
}

pub async fn authorize_comment(_: Context, _: Operation) -> laravel::Result<()> {
    Err(laravel::Error::msg("application policy required"))
}

pub async fn sync_catalogue(_: &User) -> laravel::Result<u64> {
    Err(laravel::Error::msg("application policy required"))
}

#[derive(serde::Deserialize)]
pub struct ProjectOrder {
    pub order: Vec<String>,
    pub positions: Vec<i64>,
}

pub async fn save_priorities(_: &User, _: ProjectOrder) -> laravel::Result<()> {
    Err(laravel::Error::msg("application policy required"))
}
