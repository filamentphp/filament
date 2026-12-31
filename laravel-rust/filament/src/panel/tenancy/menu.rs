use laravel::OrAbort;
use laravel::model::Model;
use serde::Serialize;

use super::{HasTenants, Panel, Settings, TenantRoute};
use crate::actions::Action;
use crate::props::Prop;
use crate::resources::attribute_value;
use crate::schemas::Node;
use crate::tree::{self, Mode};
use crate::{Context, Heroicon, Page, Schema};

impl Action {
    /// Places the built-in tenant profile link in a specific menu group.
    #[must_use]
    pub fn tenant_profile() -> Self {
        let mut action = Self::new("profile")
            .label(|context: Context| async move {
                let profile = context
                    .panel
                    .tenancy
                    .as_ref()
                    .and_then(|tenancy| tenancy.pages.profile.as_ref())
                    .or_abort(404)?;
                profile.label.resolve(&context).await
            })
            .icon(Heroicon::Cog6Tooth)
            .url(|context: Context| async move { context.tenant_profile_url() })
            .sort(-2);
        action.tenant_menu_page = Some("profile");
        action
    }

    /// Places the built-in registration link in a specific menu group.
    #[must_use]
    pub fn tenant_registration() -> Self {
        let mut action = Self::new("register")
            .label(|context: Context| async move {
                let registration = context
                    .panel
                    .tenancy
                    .as_ref()
                    .and_then(|tenancy| tenancy.pages.registration.as_ref())
                    .or_abort(404)?;
                registration.label.resolve(&context).await
            })
            .icon(Heroicon::Plus)
            .url(|context: Context| async move {
                let registration = context
                    .panel
                    .tenancy
                    .as_ref()
                    .and_then(|tenancy| tenancy.pages.registration.as_ref())
                    .or_abort(404)?;
                Ok(context.panel.url(&registration.page))
            })
            .sort(i32::MAX);
        action.tenant_menu_page = Some("register");
        action
    }
}

/// URL actions or groups of URL actions for the tenant menu. `Kind` is inferred.
pub trait TenantMenuItems<Kind> {
    #[doc(hidden)]
    fn append_to(self, groups: &mut Vec<Vec<Action>>);
}

impl<I: IntoIterator<Item = Action>> TenantMenuItems<()> for I {
    fn append_to(self, groups: &mut Vec<Vec<Action>>) {
        if groups.is_empty() {
            groups.push(Vec::new());
        }
        groups.last_mut().unwrap().extend(self);
    }
}

impl<G: IntoIterator<Item = Action>, I: IntoIterator<Item = G>> TenantMenuItems<(G,)> for I {
    fn append_to(self, groups: &mut Vec<Vec<Action>>) {
        groups.extend(self.into_iter().map(|group| group.into_iter().collect()));
    }
}

impl<User, T: Model> Panel<User, T> {
    /// Shows or hides the tenant menu, including its actions.
    #[must_use]
    pub fn tenant_menu(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.tenancy_mut().menu.visible = condition.into();
        self
    }

    /// Shows or hides the other tenants without hiding menu actions.
    #[must_use]
    pub fn tenant_switcher(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.tenancy_mut().menu.switcher = condition.into();
        self
    }

    /// Enables search when at least one other tenant is available.
    #[must_use]
    pub fn searchable_tenant_menu(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.tenancy_mut().menu.searchable = Some(condition.into());
        self
    }

    /// Restores automatic search at ten other tenants.
    #[must_use]
    pub fn without_searchable_tenant_menu(mut self) -> Self {
        self.tenancy_mut().menu.searchable = None;
        self
    }

    /// Appends actions to the last group, or adds new groups.
    #[must_use]
    pub fn tenant_menu_items<Kind>(mut self, items: impl TenantMenuItems<Kind>) -> Self {
        items.append_to(&mut self.tenancy_mut().menu.groups);
        self
    }
}

#[derive(Clone)]
pub(in crate::panel) struct Menu {
    visible: Prop<bool>,
    switcher: Prop<bool>,
    searchable: Option<Prop<bool>>,
    groups: Vec<Vec<Action>>,
}

impl Menu {
    async fn groups(
        &self,
        panel: &Settings,
        context: Option<&Context>,
    ) -> laravel::Result<Vec<Vec<Action>>> {
        let pages = &panel.tenancy.as_ref().expect("tenant panel").pages;
        let mut groups = self.groups.clone();
        if groups.is_empty() {
            groups.push(Vec::new());
        }
        if pages.profile.is_some()
            && !groups
                .iter()
                .flatten()
                .any(|action| action.tenant_menu_page.unwrap_or(action.name()) == "profile")
        {
            groups[0].insert(0, Action::tenant_profile());
        }
        if pages.registration.is_some()
            && !groups
                .iter()
                .flatten()
                .any(|action| action.tenant_menu_page.unwrap_or(action.name()) == "register")
        {
            groups
                .last_mut()
                .unwrap()
                .push(Action::tenant_registration());
        }
        for (key, page) in [
            ("profile", &pages.profile),
            ("register", &pages.registration),
        ] {
            if !groups
                .iter()
                .flatten()
                .any(|action| action.tenant_menu_page == Some(key))
            {
                continue;
            }
            if let Some(page) = page
                && page.visible(context).await?
            {
                continue;
            }
            for group in &mut groups {
                group.retain(|action| action.tenant_menu_page != Some(key));
            }
        }
        Ok(groups)
    }

    pub(in crate::panel) async fn validate(
        &self,
        panel: &Settings,
        problems: &mut Vec<String>,
    ) -> laravel::Result<()> {
        for group in self.groups(panel, None).await? {
            let schema = Schema::new(group.into_iter().map(Action::url_only).collect::<Vec<_>>());
            let tree = tree::resolve(&schema, &[], &[], Mode::Static(false)).await?;
            for problem in Page::tree_problems(&tree, None).await? {
                problems.push(format!(
                    "panel \"{}\", tenant_menu_items(){problem}",
                    panel.id
                ));
            }
        }
        Ok(())
    }
}

impl Default for Menu {
    fn default() -> Self {
        Self {
            visible: true.into(),
            switcher: true.into(),
            searchable: None,
            groups: Vec::new(),
        }
    }
}

#[derive(Serialize)]
pub(crate) struct MenuProps {
    current: Identity,
    tenants: Vec<Identity>,
    searchable: bool,
    before: Vec<Node>,
    groups: Vec<Vec<Node>>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Identity {
    name: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    avatar_url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    label: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    url: Option<String>,
}

pub(super) async fn render<User: HasTenants<T>, T: Model>(
    context: &Context,
) -> laravel::Result<Option<MenuProps>> {
    let panel = &context.panel;
    let tenancy = panel.tenancy.as_ref().expect("tenant panel");
    let menu = &tenancy.menu;
    if !menu.visible.resolve(context).await? {
        return Ok(None);
    }
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let tenant = context.tenant::<T>()?;
    let identity = |model: &T, url: Option<String>| -> laravel::Result<Identity> {
        let field = |name| -> laravel::Result<Option<String>> {
            let Some(column) = T::META.columns.iter().find(|column| column.field == name) else {
                return Ok(None);
            };
            Ok(attribute_value((column.value)(model))?
                .as_str()
                .map(str::to_owned))
        };
        let name = match user.get_tenant_name(model).or(field("name")?) {
            Some(name) => name,
            None => (tenancy.route_key)(panel, model)?,
        };
        Ok(Identity {
            name,
            avatar_url: user.get_tenant_avatar_url(model).or(field("avatar_url")?),
            label: if url.is_none() {
                user.get_current_tenant_label(model)
            } else {
                None
            },
            url,
        })
    };
    let mut tenants = Vec::new();
    if menu.switcher.resolve(context).await? {
        // A nested resource's parent belongs to the current tenant, so switch to the list of
        // its outermost ancestor instead.
        let slug = context.resource_slug().map(|slug| {
            panel
                .resources
                .iter()
                .find(|resource| resource.slug == slug)
                .and_then(|resource| resource.ancestors.first())
                .map_or(slug, |ancestor| ancestor.resource.slug.as_str())
        });
        let index = slug.and_then(|slug| {
            panel.pages.iter().find(|page| {
                page.resource
                    .as_ref()
                    .is_some_and(|resource| resource.slug == slug && resource.name == "index")
            })
        });
        for other in user.get_tenants(&panel.id).await? {
            if T::META.key.get(&other) == T::META.key.get(tenant)
                || !user.can_access_tenant(&other).await?
            {
                continue;
            }
            let mut url =
                panel.resource_prefix(Some(&other), &context.request().origin(), false)?;
            if let Some(index) = index {
                url = format!("{}/{}", url.trim_end_matches('/'), index.slug());
            }
            tenants.push(identity(&other, Some(url))?);
        }
    }
    let searchable = !tenants.is_empty()
        && match &menu.searchable {
            Some(searchable) => searchable.resolve(context).await?,
            None => tenants.len() >= 10,
        };
    let mut before = Vec::new();
    let mut groups = Vec::new();
    for group in menu.groups(panel, Some(context)).await? {
        let mut items = Vec::new();
        for action in group {
            let sort = action.sort.resolve(context).await?;
            if !tenants.is_empty() && sort < 0 {
                before.push((sort, action));
            } else {
                items.push((sort, action));
            }
        }
        let nodes = render_items(items, context).await?;
        if !nodes.is_empty() {
            groups.push(nodes);
        }
    }
    Ok(Some(MenuProps {
        current: identity(tenant, None)?,
        tenants,
        searchable,
        before: render_items(before, context).await?,
        groups,
    }))
}

async fn render_items(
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

impl Context {
    /// The current tenant's profile URL, including the domain on domain-based panels.
    ///
    /// # Errors
    /// Fails outside a tenant request or without a profile page.
    pub fn tenant_profile_url(&self) -> laravel::Result<String> {
        let route = self.request().extension::<TenantRoute>().or_abort(404)?;
        let profile = self
            .panel
            .tenancy
            .as_ref()
            .and_then(|tenancy| tenancy.pages.profile.as_ref())
            .or_abort(404)?;
        Ok(format!(
            "{}{}/{}",
            route.origin,
            route.path.trim_end_matches('/'),
            profile.page.slug()
        ))
    }
}
