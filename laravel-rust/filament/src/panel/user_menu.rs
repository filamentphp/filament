use std::fmt;
use std::ptr;
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::model::Model;
use serde::Serialize;
use serde_json::Value;

use super::auth::PROFILE;
use super::dark_mode::ResolvedThemeMode;
use super::menu::{self, MenuItems};
use super::{Panel, Settings};
use crate::actions::Action;
use crate::forms::CallbackFuture;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::attribute_value;
use crate::schemas::Node;
use crate::{Context, Heroicon, Page, ThemeMode, UserMenuPosition};

const LOGOUT: &str = "logout";

impl Action {
    /// Places the built-in profile link in a specific user menu group.
    #[must_use]
    pub fn profile() -> Self {
        let mut action = Self::new(PROFILE)
            .label(|context: Context| async move {
                let profile = context
                    .panel
                    .user_menu
                    .account
                    .get()
                    .and_then(|account| account.profile.as_ref())
                    .or_abort(404)?;
                profile.title_prop().resolve(&context).await
            })
            .icon(Heroicon::UserCircle)
            .url(|context: Context| async move { Ok(context.panel.route(PROFILE)) })
            .sort(-1);
        action.user_menu_item = Some(PROFILE);
        action
    }

    /// Places the built-in sign-out action in a specific user menu group.
    #[must_use]
    pub fn logout() -> Self {
        let mut action = Self::new(LOGOUT)
            .label(Prop::translated(
                "filament-panels::layout.actions.logout.label",
            ))
            .icon(Heroicon::ArrowLeftEndOnRectangle)
            .url(|context: Context| async move { Ok(context.panel.route(LOGOUT)) })
            .post_to_url(true)
            .sort(i32::MAX);
        action.user_menu_item = Some(LOGOUT);
        action
    }
}

impl<User: Authenticatable, Tenant> Panel<User, Tenant> {
    /// Shows or hides the user menu, including its actions.
    #[must_use]
    pub fn user_menu(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.user_menu.visible = condition.into();
        self
    }

    /// Shows the user menu in the topbar or at the foot of the sidebar.
    #[must_use]
    pub fn user_menu_position(mut self, position: impl Into<Prop<UserMenuPosition>>) -> Self {
        self.settings.user_menu.position = position.into();
        self
    }

    /// Appends actions to the last group, or adds new groups.
    #[must_use]
    pub fn user_menu_items<Kind>(mut self, items: impl MenuItems<Kind>) -> Self {
        items.append_to(&mut self.settings.user_menu.groups);
        self
    }

    /// Chooses the name the user menu shows for the signed-in user.
    #[must_use]
    pub fn user_name_using(
        mut self,
        name: impl Fn(&User) -> String + Send + Sync + 'static,
    ) -> Self {
        self.accounts_mut().user_identity.name = Some(Arc::new(name));
        self
    }

    /// Chooses the avatar the user menu shows for the signed-in user, or `None` for initials.
    #[must_use]
    pub fn user_avatar_url_using(
        mut self,
        url: impl Fn(&User) -> Option<String> + Send + Sync + 'static,
    ) -> Self {
        self.accounts_mut().user_identity.avatar_url = Some(Arc::new(url));
        self
    }
}

#[derive(Clone)]
pub(super) struct Menu {
    visible: Prop<bool>,
    position: Prop<UserMenuPosition>,
    groups: Vec<Vec<Action>>,
    pub(super) account: OnceLock<Account>,
}

impl Menu {
    pub(super) fn visible(&self) -> &Prop<bool> {
        &self.visible
    }

    async fn groups(
        &self,
        account: &Account,
        context: &Context,
    ) -> laravel::Result<Vec<Vec<Action>>> {
        let profile = match &account.profile {
            Some(page) => page.can_access(context).await?,
            None => false,
        };
        let mut groups = self.groups.clone();
        if groups.is_empty() {
            groups.push(Vec::new());
        }
        for group in &mut groups {
            group.retain(|action| match action.user_menu_item {
                Some(PROFILE) => profile,
                Some(_) => account.logout,
                None => true,
            });
        }
        let placed = |key| groups.iter().flatten().any(|action| action.name() == key);
        let (add_profile, add_logout) = (
            profile && !placed(PROFILE),
            account.logout && !placed(LOGOUT),
        );
        if add_profile {
            groups[0].insert(0, Action::profile());
        }
        if add_logout {
            groups.last_mut().unwrap().push(Action::logout());
        }
        Ok(groups)
    }

    pub(super) async fn problems(
        &self,
        panel: &Settings,
        problems: &mut Vec<String>,
    ) -> laravel::Result<()> {
        let location = format!("panel \"{}\", user_menu_items()", panel.id);
        menu::problems(self.groups.clone(), &location, problems).await
    }

    /// The signed-in user's menu, leaving out the profile link on simple pages and the profile
    /// itself, where it leads nowhere new.
    pub(super) async fn render(
        &self,
        context: &Context,
        current: Option<&Page>,
        theme_mode: ResolvedThemeMode,
    ) -> laravel::Result<Option<UserMenuProps>> {
        let Some(account) = self.account.get() else {
            return Ok(None);
        };
        let Some((name, avatar_url)) = (account.identify)(context.clone()).await? else {
            return Ok(None);
        };
        if !self.visible.resolve(context).await? {
            return Ok(None);
        }
        let links_to_profile = current.is_some_and(|page| {
            account
                .profile
                .as_deref()
                .is_none_or(|profile| !ptr::eq(page, profile))
        });
        let mut before = Vec::new();
        let mut groups = Vec::new();
        for group in self.groups(account, context).await? {
            let mut items = Vec::new();
            for action in group {
                if action.name() == PROFILE {
                    if links_to_profile {
                        before.push((i32::MIN, action));
                    }
                    continue;
                }
                let sort = action.sort.resolve(context).await?;
                if sort < 0 {
                    before.push((sort, action));
                } else {
                    items.push((sort, action));
                }
            }
            let nodes = menu::render_items(items, context).await?;
            if !nodes.is_empty() {
                groups.push(nodes);
            }
        }
        let sidebar = current.is_some_and(|page| !page.is_simple)
            && self.position.resolve(context).await? == UserMenuPosition::Sidebar;
        Ok(Some(UserMenuProps {
            name,
            avatar_url,
            position: sidebar.then_some(UserMenuPosition::Sidebar),
            before: menu::render_items(before, context).await?,
            theme_switcher: theme_mode.switcher.then_some(ThemeSwitcherProps {
                default_theme_mode: theme_mode.mode,
            }),
            groups,
        }))
    }
}

impl fmt::Debug for Menu {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("UserMenu")
            .field("groups", &self.groups.len())
            .finish_non_exhaustive()
    }
}

impl Default for Menu {
    fn default() -> Self {
        Self {
            visible: true.into(),
            position: UserMenuPosition::Topbar.into(),
            groups: Vec::new(),
            account: OnceLock::new(),
        }
    }
}

type Identify = dyn Fn(Context) -> CallbackFuture<Option<(String, Option<String>)>> + Send + Sync;
type Name<User> = dyn Fn(&User) -> String + Send + Sync;
type AvatarUrl<User> = dyn Fn(&User) -> Option<String> + Send + Sync;
#[cfg(feature = "database")]
type ModelAttribute<User> = fn(&User, &str) -> laravel::Result<Option<String>>;

/// What the user menu needs from the panel's accounts, without the user's type.
#[derive(Clone)]
pub(super) struct Account {
    identify: Arc<Identify>,
    profile: Option<Arc<Page>>,
    logout: bool,
}

/// How the user menu names the signed-in user and finds their avatar.
#[derive(Clone)]
pub(super) struct UserIdentity<User> {
    name: Option<Arc<Name<User>>>,
    avatar_url: Option<Arc<AvatarUrl<User>>>,
    /// Reads a text attribute, once a page backed by the user model reveals that it is one.
    #[cfg(feature = "database")]
    attribute: Option<ModelAttribute<User>>,
}

impl<User: Authenticatable> UserIdentity<User> {
    /// Reads the `name`, `email` and `avatar_url` attributes of a user model.
    #[cfg(feature = "database")]
    pub(super) fn model(&mut self)
    where
        User: Model,
    {
        self.attribute = Some(model_attribute::<User>);
    }

    pub(super) fn account(&self, profile: Option<Arc<Page>>, logout: bool) -> Account {
        let identity = self.clone();
        Account {
            identify: Arc::new(move |context: Context| {
                let identity = identity.clone();
                Box::pin(async move {
                    match context.request().user::<User>().await? {
                        Some(user) => identity.resolve(&user).map(Some),
                        None => Ok(None),
                    }
                })
            }),
            profile,
            logout,
        }
    }

    fn resolve(&self, user: &User) -> laravel::Result<(String, Option<String>)> {
        #[cfg(feature = "database")]
        let attribute = |name| {
            self.attribute
                .map_or(Ok(None), |attribute| attribute(user, name))
        };
        #[cfg(not(feature = "database"))]
        let attribute = |_: &str| -> laravel::Result<Option<String>> { Ok(None) };
        let name = match &self.name {
            Some(name) => name(user),
            None => match attribute("name")?.or(attribute("email")?) {
                Some(name) => name,
                None => match serde_json::to_value(user.auth_id())? {
                    Value::String(id) => id,
                    id => id.to_string(),
                },
            },
        };
        let avatar_url = match &self.avatar_url {
            Some(avatar_url) => avatar_url(user),
            None => attribute("avatar_url")?,
        };
        Ok((name, avatar_url.filter(|url| !url.is_empty())))
    }
}

impl<User> Default for UserIdentity<User> {
    fn default() -> Self {
        Self {
            name: None,
            avatar_url: None,
            #[cfg(feature = "database")]
            attribute: None,
        }
    }
}

#[cfg(feature = "database")]
fn model_attribute<User: Model>(user: &User, name: &str) -> laravel::Result<Option<String>> {
    let Some(column) = User::META
        .columns
        .iter()
        .find(|column| column.field == name)
    else {
        return Ok(None);
    };
    Ok(attribute_value((column.value)(user))?
        .as_str()
        .filter(|value| !value.is_empty())
        .map(str::to_owned))
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct UserMenuProps {
    name: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    avatar_url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    position: Option<UserMenuPosition>,
    before: Vec<Node>,
    #[serde(skip_serializing_if = "Option::is_none")]
    theme_switcher: Option<ThemeSwitcherProps>,
    groups: Vec<Vec<Node>>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct ThemeSwitcherProps {
    default_theme_mode: ThemeMode,
}
