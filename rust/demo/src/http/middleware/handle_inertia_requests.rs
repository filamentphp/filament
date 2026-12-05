use laravel::inertia;

pub struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {}
