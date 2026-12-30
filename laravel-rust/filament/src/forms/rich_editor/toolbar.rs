use std::collections::{BTreeMap, HashSet};

use serde_json::{Value, json};

use super::plugin::Plugins;
use crate::Context;
use crate::props::{Prop, Props, attributes, default_label};

type Attributes = Prop<BTreeMap<String, Value>>;

#[derive(Clone, Debug, Default)]
struct Item {
    icon: Option<Prop<String>>,
    attributes: Vec<Attributes>,
}

impl Item {
    async fn apply(&self, props: &mut Value, context: &Context) -> laravel::Result<()> {
        if let Some(icon) = &self.icon {
            let icon = icon.resolve(context).await?;
            if !icon.is_empty() {
                props["icon"] = icon.into();
            }
        }
        let extra = attributes(&self.attributes, None, context, context.state()).await?;
        if !extra.is_empty() {
            props["extraAttributes"] = Value::Object(extra);
        }
        Ok(())
    }
}

macro_rules! item_builders {
    () => {
        /// Sets the icon on the toolbar.
        #[must_use]
        pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
            self.item.icon = Some(icon.into());
            self
        }

        /// Restores the default icon.
        #[must_use]
        pub fn without_icon(mut self) -> Self {
            self.item.icon = None;
            self
        }

        /// Replaces the attributes of the toolbar control.
        #[must_use]
        pub fn extra_attributes(mut self, attributes: impl Into<Attributes>) -> Self {
            self.item.attributes = vec![attributes.into()];
            self
        }

        /// Adds attributes and joins CSS classes.
        #[must_use]
        pub fn merge_extra_attributes(mut self, attributes: impl Into<Attributes>) -> Self {
            self.item.attributes.push(attributes.into());
            self
        }
    };
}

/// A named tool implemented in the browser, optionally opening a modal.
#[derive(Clone, Debug)]
pub struct RichEditorTool {
    name: String,
    item: Item,
    label: Prop<String>,
    alias: Option<Prop<String>>,
    action: Option<Prop<String>>,
    active_key: Option<Prop<String>>,
    active_options: Option<Attributes>,
    toggle: Prop<bool>,
    disabled_when_not_active: Prop<bool>,
    active_styling: Prop<bool>,
    hidden_label: Prop<bool>,
}

impl RichEditorTool {
    /// Uses the same name as the registered browser tool.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            item: Item::default(),
            label: "".into(),
            alias: None,
            action: None,
            active_key: None,
            active_options: None,
            toggle: false.into(),
            disabled_when_not_active: false.into(),
            active_styling: true.into(),
            hidden_label: true.into(),
        }
    }

    item_builders!();

    /// Replaces the label generated from the name.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self
    }

    /// Looks up a registered icon alias.
    #[must_use]
    pub fn icon_alias(mut self, alias: impl Into<Prop<String>>) -> Self {
        self.alias = Some(alias.into());
        self
    }

    /// Opens the named modal before running the tool.
    #[must_use]
    pub fn action(mut self, action: impl Into<Prop<String>>) -> Self {
        self.action = Some(action.into());
        self
    }

    /// Uses this node or mark to determine active state.
    #[must_use]
    pub fn active_key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.active_key = Some(key.into());
        self
    }

    /// Matches these attributes when checking active state.
    #[must_use]
    pub fn active_options(mut self, options: impl Into<Attributes>) -> Self {
        self.active_options = Some(options.into());
        self
    }

    /// Exposes a pressed or checked state.
    #[must_use]
    pub fn toggle(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.toggle = condition.into();
        self
    }

    /// Makes the tool available only while active.
    #[must_use]
    pub fn disabled_when_not_active(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.disabled_when_not_active = condition.into();
        self
    }

    /// Highlights the active tool.
    #[must_use]
    pub fn active_styling(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.active_styling = condition.into();
        self
    }

    /// Shows only the icon when enabled.
    #[must_use]
    pub fn hidden_label(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.hidden_label = condition.into();
        self
    }

    async fn props(&self, context: &Context) -> laravel::Result<Value> {
        let mut label = self.label.resolve(context).await?;
        if label.trim().is_empty() {
            label = default_label(&self.name);
        }
        let mut props = json!({"name":self.name,"label":label});
        self.item.apply(&mut props, context).await?;
        for (key, setting) in [
            ("iconAlias", &self.alias),
            ("action", &self.action),
            ("activeKey", &self.active_key),
        ] {
            if let Some(setting) = setting {
                let value = setting.resolve(context).await?;
                if key != "activeKey" || value != self.name {
                    props[key] = value.into();
                }
            }
        }
        if let Some(options) = &self.active_options {
            let options = options.resolve(context).await?;
            if !options.is_empty() {
                props["activeOptions"] = json!(options);
            }
        }
        for (key, setting, default) in [
            ("toggle", &self.toggle, false),
            (
                "disabledWhenNotActive",
                &self.disabled_when_not_active,
                false,
            ),
            ("activeStyling", &self.active_styling, true),
            ("hiddenLabel", &self.hidden_label, true),
        ] {
            let value = setting.resolve(context).await?;
            if value != default {
                props[key] = value.into();
            }
        }
        Ok(props)
    }
}

impl<const N: usize> From<[RichEditorTool; N]> for Prop<Vec<RichEditorTool>> {
    fn from(tools: [RichEditorTool; N]) -> Self {
        Self::fixed(tools.into())
    }
}

impl From<Vec<RichEditorTool>> for Prop<Vec<RichEditorTool>> {
    fn from(tools: Vec<RichEditorTool>) -> Self {
        Self::fixed(tools)
    }
}

/// A dropdown of related toolbar buttons.
#[derive(Clone, Debug)]
pub struct ToolbarButtonGroup {
    label: String,
    item: Item,
    buttons: Prop<Vec<String>>,
    textual: Prop<bool>,
}

impl ToolbarButtonGroup {
    /// Labels the dropdown for its tooltip and assistive technology.
    #[must_use]
    pub fn new(label: impl Into<String>) -> Self {
        Self {
            label: label.into(),
            item: Item::default(),
            buttons: Prop::fixed(Vec::new()),
            textual: false.into(),
        }
    }

    item_builders!();

    /// Replaces the buttons inside this dropdown.
    #[must_use]
    pub fn buttons(mut self, buttons: impl Into<Prop<Vec<String>>>) -> Self {
        self.buttons = buttons.into();
        self
    }

    /// Lists the tools by label instead of icon.
    #[must_use]
    pub fn textual_buttons(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.textual = condition.into();
        self
    }
}

/// A tool name, a dropdown, or an explicit group of adjacent buttons.
#[derive(Clone, Debug)]
pub enum ToolbarButton {
    /// The registered tool name.
    Name(String),
    /// A menu of tools.
    Dropdown(Box<ToolbarButtonGroup>),
    /// A group separated from the surrounding buttons.
    Group(Vec<Self>),
}

impl From<&str> for ToolbarButton {
    fn from(name: &str) -> Self {
        Self::Name(name.to_owned())
    }
}
impl From<String> for ToolbarButton {
    fn from(name: String) -> Self {
        Self::Name(name)
    }
}
impl From<ToolbarButtonGroup> for ToolbarButton {
    fn from(group: ToolbarButtonGroup) -> Self {
        Self::Dropdown(Box::new(group))
    }
}
impl<T: Into<ToolbarButton>, const N: usize> From<[T; N]> for ToolbarButton {
    fn from(buttons: [T; N]) -> Self {
        Self::Group(buttons.into_iter().map(Into::into).collect())
    }
}
impl<T: Into<ToolbarButton>, const N: usize> From<[T; N]> for Prop<Vec<ToolbarButton>> {
    fn from(buttons: [T; N]) -> Self {
        Self::fixed(buttons.into_iter().map(Into::into).collect())
    }
}
impl From<Vec<ToolbarButton>> for Prop<Vec<ToolbarButton>> {
    fn from(buttons: Vec<ToolbarButton>) -> Self {
        Self::fixed(buttons)
    }
}

pub(super) type Floating = Vec<(String, Vec<ToolbarButton>)>;
impl<K: Into<String>, I: IntoIterator<Item = T>, T: Into<ToolbarButton>, const N: usize>
    From<[(K, I); N]> for Prop<Floating>
{
    fn from(toolbars: [(K, I); N]) -> Self {
        Self::fixed(
            toolbars
                .into_iter()
                .map(|(kind, buttons)| (kind.into(), buttons.into_iter().map(Into::into).collect()))
                .collect(),
        )
    }
}
impl From<Floating> for Prop<Floating> {
    fn from(toolbars: Floating) -> Self {
        Self::fixed(toolbars)
    }
}

#[derive(Clone, Debug)]
pub(super) enum Change {
    Enable(Prop<Vec<ToolbarButton>>),
    Disable(Prop<Vec<ToolbarButton>>),
    Clear(Prop<bool>),
}

#[derive(Clone, Debug, Default)]
pub(super) struct Toolbar {
    pub buttons: Option<Prop<Vec<ToolbarButton>>>,
    pub changes: Vec<Change>,
    pub floating: Option<Prop<Floating>>,
    pub tools: Vec<Prop<Vec<RichEditorTool>>>,
}

impl Toolbar {
    async fn groups(
        &self,
        context: &Context,
        plugins: &Plugins,
        attachments: bool,
        blocks: bool,
        tags: bool,
    ) -> laravel::Result<Vec<Group>> {
        let buttons = match &self.buttons {
            Some(buttons) => buttons.resolve(context).await?,
            None => vec![
                [
                    "bold",
                    "italic",
                    "underline",
                    "strike",
                    "subscript",
                    "superscript",
                    "link",
                ]
                .into(),
                ["h2", "h3"].into(),
                ["alignStart", "alignCenter", "alignEnd"].into(),
                ["blockquote", "codeBlock", "bulletList", "orderedList"].into(),
                ToolbarButton::Group({
                    let mut buttons = vec!["table".into()];
                    if attachments {
                        buttons.push("attachFiles".into());
                    }
                    if blocks {
                        buttons.push("customBlocks".into());
                    }
                    if tags {
                        buttons.push("mergeTags".into());
                    }
                    buttons
                }),
                ["undo", "redo"].into(),
            ],
        };
        let mut groups = Vec::new();
        append(&mut groups, buttons, context, false).await?;
        for plugin in plugins {
            append(&mut groups, plugin.enabled_toolbar_buttons(), context, true).await?;
            disable(&mut groups, &plugin.disabled_toolbar_buttons());
        }
        for change in &self.changes {
            match change {
                Change::Enable(buttons) => {
                    append(&mut groups, buttons.resolve(context).await?, context, true).await?;
                }
                Change::Disable(buttons) => {
                    let mut disabled = Vec::new();
                    append(
                        &mut disabled,
                        buttons.resolve(context).await?,
                        context,
                        false,
                    )
                    .await?;
                    disable(&mut groups, &names(&disabled));
                }
                Change::Clear(condition) => {
                    if condition.resolve(context).await? {
                        groups.clear();
                    }
                }
            }
        }
        Ok(groups)
    }

    pub(super) async fn contains(
        &self,
        buttons: &[String],
        context: &Context,
        plugins: &Plugins,
        attachments: bool,
        blocks: bool,
        tags: bool,
    ) -> laravel::Result<bool> {
        let enabled = names(
            &self
                .groups(context, plugins, attachments, blocks, tags)
                .await?,
        );
        Ok(buttons.iter().any(|button| enabled.contains(button)))
    }

    pub(super) async fn props(
        &self,
        context: &Context,
        plugins: &Plugins,
        attachments: bool,
        blocks: bool,
        tags: bool,
    ) -> laravel::Result<(Props, bool)> {
        let groups = self
            .groups(context, plugins, attachments, blocks, tags)
            .await?;
        let has_attach_files =
            attachments && names(&groups).iter().any(|name| name == "attachFiles");
        let mut resolved: Vec<Vec<Value>> = Vec::new();
        let mut previous_loose = false;
        for (loose, buttons) in groups {
            let buttons = serialize(buttons, context).await?;
            if loose
                && previous_loose
                && let Some(last) = resolved.last_mut()
            {
                last.extend(buttons);
            } else {
                resolved.push(buttons);
            }
            previous_loose = loose;
        }
        let floating = match &self.floating {
            Some(toolbars) => toolbars.resolve(context).await?,
            None => vec![
                (
                    "grid".to_owned(),
                    [
                        "gridAddColumnBefore",
                        "gridAddColumnAfter",
                        "gridDeleteColumn",
                        "gridDelete",
                    ]
                    .into_iter()
                    .map(Into::into)
                    .collect(),
                ),
                (
                    "table".to_owned(),
                    [
                        "tableAddColumnBefore",
                        "tableAddColumnAfter",
                        "tableDeleteColumn",
                        "tableAddRowBefore",
                        "tableAddRowAfter",
                        "tableDeleteRow",
                        "tableMergeCells",
                        "tableSplitCell",
                        "tableToggleHeaderRow",
                        "tableToggleHeaderCell",
                        "tableDelete",
                    ]
                    .into_iter()
                    .map(Into::into)
                    .collect(),
                ),
            ],
        };
        let mut toolbars = Vec::new();
        for (kind, buttons) in floating {
            let mut entries = Vec::new();
            append(&mut entries, buttons, context, false).await?;
            let items = entries.into_iter().flat_map(|(_, items)| items).collect();
            let buttons = serialize(items, context).await?;
            toolbars.push(json!({"node": kind, "buttons": buttons}));
        }
        let mut props = Props::new()
            .insert("toolbarButtons", resolved)
            .insert("floatingToolbars", toolbars);
        let mut tools = Vec::new();
        for registration in &self.tools {
            tools.extend(registration.resolve(context).await?);
        }
        let mut extensions = Vec::new();
        for plugin in plugins {
            extensions.extend(plugin.tiptap_js_extensions());
            tools.extend(plugin.editor_tools());
        }
        if !tools.is_empty() {
            let mut unique: Vec<RichEditorTool> = Vec::new();
            for tool in tools {
                if let Some(previous) = unique
                    .iter_mut()
                    .find(|previous| previous.name == tool.name)
                {
                    *previous = tool;
                } else {
                    unique.push(tool);
                }
            }
            let mut items = Vec::new();
            for tool in unique {
                items.push(tool.props(context).await?);
            }
            props = props.insert("tools", items);
        }
        if !extensions.is_empty() {
            props = props.insert("extensions", extensions);
        }
        Ok((props, has_attach_files))
    }
}

type Group = (bool, Vec<Resolved>);

enum Resolved {
    Name(String),
    Dropdown(Box<ToolbarButtonGroup>, Vec<String>),
}

// Resolve presentation only after disabled buttons and empty dropdowns have been removed.
async fn serialize(items: Vec<Resolved>, context: &Context) -> laravel::Result<Vec<Value>> {
    let mut values = Vec::new();
    for item in items {
        match item {
            Resolved::Name(name) => values.push(Value::String(name)),
            Resolved::Dropdown(group, buttons) => {
                let mut props = json!({"label": group.label, "buttons": buttons});
                group.item.apply(&mut props, context).await?;
                if group.textual.resolve(context).await? {
                    props["textualButtons"] = true.into();
                }
                values.push(props);
            }
        }
    }
    Ok(values)
}

fn names(groups: &[Group]) -> Vec<String> {
    let mut names = Vec::new();
    for (_, items) in groups {
        for item in items {
            match item {
                Resolved::Name(name) => names.push(name.clone()),
                Resolved::Dropdown(_, buttons) => names.extend_from_slice(buttons),
            }
        }
    }
    names
}

async fn append(
    groups: &mut Vec<Group>,
    buttons: Vec<ToolbarButton>,
    context: &Context,
    unique: bool,
) -> laravel::Result<()> {
    let mut seen: HashSet<_> = names(groups).into_iter().collect();
    for button in buttons {
        let (loose, items) = match button {
            ToolbarButton::Group(items) => (false, items),
            item => (true, vec![item]),
        };
        let mut resolved = Vec::new();
        for item in items {
            match item {
                ToolbarButton::Name(name) => {
                    if !name.trim().is_empty() && (!unique || seen.insert(name.clone())) {
                        resolved.push(Resolved::Name(name));
                    }
                }
                ToolbarButton::Dropdown(group) => {
                    let buttons = group.buttons.resolve(context).await?;
                    if buttons.is_empty() {
                        continue;
                    }
                    seen.extend(buttons.iter().cloned());
                    resolved.push(Resolved::Dropdown(group, buttons));
                }
                ToolbarButton::Group(_) => {
                    return Err(laravel::Error::msg(
                        "toolbar groups cannot contain other groups",
                    ));
                }
            }
        }
        if !resolved.is_empty() {
            groups.push((loose, resolved));
        }
    }
    Ok(())
}

fn disable(groups: &mut Vec<Group>, disabled: &[String]) {
    groups.retain_mut(|(_, items)| {
        items.retain_mut(|item| match item {
            Resolved::Name(name) => !disabled.contains(name),
            Resolved::Dropdown(_, buttons) => {
                buttons.retain(|name| !disabled.contains(name));
                !buttons.is_empty()
            }
        });
        !items.is_empty()
    });
}
