use laravel::http::middleware::PreventRequestForgery;
use laravel::prelude::*;

use crate::http::handlers::{profile, welcome};

pub fn routes(route: &mut Router) {
    route.get("/", welcome::show);
    route.get("/profile", profile::edit);
    route.post("/profile", profile::update);

    route
        .fallback(async || laravel::abort(404))
        .without_middleware::<PreventRequestForgery>();
}
