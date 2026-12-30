use serde_json::{Value, json};

use super::{Arguments, ListOptions, Record, ResolvedList, Table};
use crate::actions::Action;
use crate::props::Prop;
use crate::resources::{Grouping, GroupingRequest};
use crate::{Color, Context, localization};

pub(super) struct GroupingSettings {
    collapsed: Prop<bool>,
    hidden: Prop<bool>,
    direction_hidden: Prop<bool>,
    dropdown: Prop<bool>,
    trigger: Option<Box<dyn Fn(Action) -> Action + Send + Sync>>,
}

impl Default for GroupingSettings {
    fn default() -> Self {
        Self {
            collapsed: false.into(),
            hidden: false.into(),
            direction_hidden: false.into(),
            dropdown: false.into(),
            trigger: None,
        }
    }
}

impl<A> Table<A> {
    /// Starts collapsible groups closed.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn collapsed_groups_by_default(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grouping.collapsed = grouping_flag(condition);
        self
    }

    /// Hides the grouping and direction selectors.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn grouping_settings_hidden(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grouping.hidden = grouping_flag(condition);
        self
    }

    /// Hides only the grouping direction selector.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn grouping_direction_setting_hidden(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grouping.direction_hidden = grouping_flag(condition);
        self
    }

    /// Keeps the grouping controls in a dropdown even on wide screens.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn grouping_settings_in_dropdown_on_desktop(
        mut self,
        condition: impl Into<Prop<bool>>,
    ) -> Self {
        self.grouping.dropdown = grouping_flag(condition);
        self
    }

    /// Customizes the action that opens the grouping dropdown.
    #[must_use]
    pub fn group_records_trigger_action(
        mut self,
        customize: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.grouping.trigger = Some(Box::new(customize));
        self
    }

    /// Restores the built-in grouping trigger.
    #[must_use]
    pub fn without_group_records_trigger_action(mut self) -> Self {
        self.grouping.trigger = None;
        self
    }

    pub(super) fn provider_grouping(
        &self,
        access: &A,
        list: &mut ResolvedList<A>,
        arguments: &Arguments,
        options: &mut ListOptions,
    ) -> laravel::Result<()> {
        let request = arguments.grouping_request()?;
        let layers = self.layers(self.named.as_deref());
        let mut grouping =
            layers.grouping(access, options.pagination_mode, request.id.as_deref())?;
        grouping.groups.retain(|group| {
            layers.selects(group.field().name) && !list.hidden_columns.contains(group.field().name)
        });
        grouping.select(request.id.as_deref(), request.direction)?;
        if let Some(group) = grouping.active()
            && let Some(column) = self
                .columns
                .iter()
                .find(|column| column.cell.name.name == group.field().name)
        {
            grouping.case.clone_from(&column.cell.attribute_case);
        }
        options.grouping = grouping.id.map(str::to_owned);
        options.grouping_direction = grouping.direction;
        list.grouping = grouping;
        Ok(())
    }

    pub(super) async fn describe_groups(
        &self,
        access: &A,
        list: &ResolvedList<A>,
        rows: &mut [Record<String>],
    ) -> laravel::Result<()> {
        let Some(group) = list.grouping.active() else {
            return Ok(());
        };
        for record in rows {
            let mut input = Record::new(
                record.key.clone(),
                record
                    .attributes
                    .iter()
                    .filter(|(name, _)| {
                        *name == group.field().name
                            || list
                                .fields
                                .as_ref()
                                .is_some_and(|fields| fields.contains(name.as_str()))
                    })
                    .map(|(name, value)| (name.clone(), value.clone())),
            );
            let mut shared = None;
            for column in &self.columns {
                let name = column.cell.name.name;
                if let Some(case) = &column.cell.attribute_case
                    && input.attributes.contains_key(name)
                    && !case.view_access_for(&*record, &mut shared).await?.allowed()
                {
                    input.attributes.remove(name);
                }
            }
            record.group = list.grouping.describe(access, &input)?;
        }
        Ok(())
    }
}

impl Arguments {
    pub(super) fn grouping_request(&self) -> laravel::Result<GroupingRequest> {
        GroupingRequest::parse(self.grouping.as_ref(), self.grouping_direction.as_ref())
    }
}

impl GroupingSettings {
    pub(super) async fn render<A>(
        &self,
        context: &Context,
        access: &A,
        grouping: &Grouping<A>,
        result: &mut Value,
    ) -> laravel::Result<()> {
        if grouping.groups.is_empty() {
            return Ok(());
        }
        result["groups"] = Value::Array(
            grouping
                .groups
                .iter()
                .map(|group| json!({"id":group.identifier(), "label":group.resolve_label(access)}))
                .collect(),
        );
        grouping.append_to(result);
        if let Some(group) = grouping.active() {
            if group.collapsible {
                result["collapsible"] = true.into();
                if self.collapsed.resolve(context).await? {
                    result["collapsedGroupsByDefault"] = true.into();
                }
            }
            if !group.prefixed {
                result["titlePrefixedWithLabel"] = false.into();
            }
        }
        if grouping.fixed || self.hidden.resolve(context).await? {
            result["groupingSettingsHidden"] = true.into();
            return Ok(());
        }
        if self.direction_hidden.resolve(context).await? {
            result["groupingDirectionSettingHidden"] = true.into();
        }
        if self.dropdown.resolve(context).await? {
            result["groupingSettingsInDropdownOnDesktop"] = true.into();
        }
        if let Some(customize) = &self.trigger {
            let action = Action::new("groupRecords")
                .label(localization::get(
                    "filament-tables::table.actions.group.label",
                ))
                .icon_button()
                .icon("tables::actions.group")
                .color(Color::Gray);
            result["groupRecordsTriggerAction"] = customize(action).trigger_props(context).await?;
        }
        Ok(())
    }
}

fn grouping_flag(condition: impl Into<Prop<bool>>) -> Prop<bool> {
    let condition = condition.into();
    assert!(
        !condition.is_expression(),
        "grouping settings do not support form expressions"
    );
    condition
}
