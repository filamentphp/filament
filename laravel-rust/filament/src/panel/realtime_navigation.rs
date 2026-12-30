use laravel::OrAbort;
use laravel::container;
use laravel::http::{IntoResponse, Json, Response};
use serde_json::{Value, json};

use super::{MethodRequest, Panel};
use crate::realtime::{Realtime, Subscription};
use crate::{Context, Page};

pub(super) const COMPONENT: &str = "filament:navigation";

impl<User, Tenant> Panel<User, Tenant> {
    /// Refreshes the navigation, such as its badges, after a committed change to the list of
    /// any of these resources, by slug. Viewers who can't view a resource's records don't
    /// subscribe to its list. Each call replaces the previous resources.
    #[must_use]
    pub fn realtime_navigation_badges(
        mut self,
        resources: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.settings.realtime_navigation_badges = resources.into_iter().map(Into::into).collect();
        self
    }
}

impl Context {
    pub(super) async fn realtime_navigation_subscriptions(
        &self,
        page: &Page,
    ) -> laravel::Result<Vec<Subscription>> {
        let mut subscriptions = Vec::new();
        let slugs = &self.panel.realtime_navigation_badges;
        if slugs.is_empty()
            || page.is_simple
            || !self
                .panel
                .pages
                .iter()
                .any(|registered| std::ptr::eq(registered.as_ref(), page))
        {
            return Ok(subscriptions);
        }
        let realtime = container::resolve::<Realtime>().await?;
        for resource in &self.panel.resources {
            let Some(list_channel) = resource
                .list_channel
                .filter(|_| slugs.contains(&resource.slug))
            else {
                continue;
            };
            // A list signal reveals when its model changes, so only viewers of the list may join.
            let subscription = match list_channel(self, &resource.slug).await {
                Ok(Some(channel)) => realtime.bind(self, &channel, ["navigation"]).await,
                Ok(None) => continue,
                Err(error) => Err(error),
            };
            match subscription {
                Ok(subscription) => subscriptions.push(subscription),
                Err(error) if error.status() == 403 => {}
                Err(error) => return Err(error),
            }
        }
        Ok(subscriptions)
    }
}

pub(super) async fn respond(
    context: &Context,
    page: &Page,
    input: MethodRequest,
) -> laravel::Result<Response> {
    let subscriptions = context.realtime_navigation_subscriptions(page).await?;
    if subscriptions.is_empty() {
        return Err(laravel::abort(404));
    }
    let result = match input.method.as_str() {
        "getNavigation" => {
            serde_json::to_value(context.panel.navigation_props(context, page).await?)?
        }
        "filament:authorizeRealtime" => {
            let arguments = input.arguments.unwrap_or_default();
            let scope = arguments.get("scope").and_then(Value::as_str);
            subscriptions
                .iter()
                .find(|subscription| Some(subscription.scope.as_str()) == scope)
                .or_abort(404)?
                .authorize(arguments.get("socketId"))?
        }
        _ => return Err(laravel::abort(404)),
    };
    Ok(Json(json!({ "result": result })).into_response())
}
