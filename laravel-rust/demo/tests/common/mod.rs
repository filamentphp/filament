use app::models::User;
use laravel::Application;
use laravel::http::Method;
use laravel::testing::{MakesHttpRequests, TestRequest};

pub struct Admin<'a> {
    app: &'a Application,
    user: User,
}

pub async fn as_admin(app: &Application) -> Admin<'_> {
    let user = User::factory().admin().create().await.expect("admin");
    Admin { app, user }
}

impl MakesHttpRequests for Admin<'_> {
    fn request(&self, method: Method, uri: impl AsRef<str>) -> TestRequest {
        self.app.request(method, uri).acting_as(&self.user)
    }
}
