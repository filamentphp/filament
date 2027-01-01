//! Shared items of the tenant and user menus, which only link, including with POST, since their
//! actions can't call the server.

use crate::actions::Action;
use crate::schemas::Node;
use crate::tree::{self, Mode};
use crate::{Context, Page, Schema};

/// URL actions or groups of URL actions for a panel menu. `Kind` is inferred.
pub trait MenuItems<Kind> {
    #[doc(hidden)]
    fn append_to(self, groups: &mut Vec<Vec<Action>>);
}

impl<I: IntoIterator<Item = Action>> MenuItems<()> for I {
    fn append_to(self, groups: &mut Vec<Vec<Action>>) {
        if groups.is_empty() {
            groups.push(Vec::new());
        }
        groups.last_mut().unwrap().extend(self);
    }
}

impl<G: IntoIterator<Item = Action>, I: IntoIterator<Item = G>> MenuItems<(G,)> for I {
    fn append_to(self, groups: &mut Vec<Vec<Action>>) {
        groups.extend(self.into_iter().map(|group| group.into_iter().collect()));
    }
}

/// Reports each item that isn't a URL action without a modal, at `location`, such as
/// `panel "admin", tenant_menu_items()`.
pub(super) async fn problems(
    groups: Vec<Vec<Action>>,
    location: &str,
    problems: &mut Vec<String>,
) -> laravel::Result<()> {
    for group in groups {
        let schema = Schema::new(group.into_iter().map(Action::url_only).collect::<Vec<_>>());
        let tree = tree::resolve(&schema, &[], &[], Mode::Static(false)).await?;
        for problem in Page::tree_problems(&tree, None).await? {
            problems.push(format!("{location}{problem}"));
        }
    }
    Ok(())
}

/// Renders the items in order of their sort, drawn in a dropdown menu, without hidden ones.
pub(super) async fn render_items(
    mut items: Vec<(i32, Action)>,
    context: &Context,
) -> laravel::Result<Vec<Node>> {
    if items.is_empty() {
        return Ok(Vec::new());
    }
    items.sort_by_key(|(sort, _)| *sort);
    let schema = Schema::new(
        items
            .into_iter()
            .map(|(_, action)| action.url_only())
            .collect::<Vec<_>>(),
    );
    let context = context.in_menu(true);
    let tree = tree::root(&schema, &context).await?;
    let mut nodes = tree
        .render_all(&tree.roots, &context, context.state())
        .await?;
    nodes.retain(|node| !node.hidden);
    Ok(nodes)
}
