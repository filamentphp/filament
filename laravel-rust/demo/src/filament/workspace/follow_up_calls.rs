use filament::actions::Action;
use filament::schemas::{InboxItem, Method};
use filament::{Color, Context};
use laravel::OrAbort;
use laravel::model::update;
use serde::de::IgnoredAny;

use crate::models::{Organization, Project, User};

pub async fn items(context: Context) -> laravel::Result<Vec<InboxItem>> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let workspace = format!("/workspace/{}", context.tenant::<Organization>()?.slug);
    let projects = context
        .new_query::<Project>()?
        .filter(Project::owner.eq(user.id.to_string()))
        .filter(Project::follow_up.is_in(["sales", "owner", "unassigned"]))
        .order_by(Project::id)
        .get()
        .await?;

    let mut items = Vec::new();
    for project in projects {
        let id = project.id;
        let item =
            InboxItem::new(format!("call-{id}")).title(format!("Follow up on {}", project.name));
        let item = match project.follow_up.as_str() {
            "sales" => item.assigned_to_group("sales", "Sales", user.is_admin),
            "owner" => item.assigned_to(user.id.to_string(), user.name.clone(), true),
            _ => item,
        };

        let change = |name: &str, next: &'static str| {
            let owner = project.owner.clone();
            let previous = project.follow_up.clone();
            Action::new(name)
                .link()
                .authorize(user.is_admin)
                .action(Method::write(move |context: Context, _: IgnoredAny| {
                    let projects = context.new_query::<Project>();
                    let condition = Project::id.eq(id)
                        & Project::owner.eq(owner.clone())
                        & Project::follow_up.eq(previous.clone());
                    async move {
                        let query = projects?.filter(condition);
                        if update!(query { follow_up: next }).await? != 1 {
                            return Err(laravel::abort(409));
                        }
                        Ok(())
                    }
                }))
                .success_redirect_url(format!("{workspace}/inbox"))
        };
        let assign = if project.follow_up == "owner" {
            change("assignToSales", "sales")
        } else {
            change("assignToMe", "owner")
        };
        items.push(
            item.actions([
                Action::new("open")
                    .link()
                    .url(format!("{workspace}/projects?project={id}")),
                assign.color(Color::Gray),
                change("complete", "completed"),
                change("withdraw", "withdrawn")
                    .color(Color::Danger)
                    .requires_confirmation(true),
            ]),
        );
    }
    Ok(items)
}
