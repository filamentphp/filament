use std::sync::Arc;

use serde_json::{Map, Value, json};

use super::{Block, Builder, Catalogue, data_context};
use crate::actions::Action;
use crate::forms::item_actions::{
    ButtonLabel, HasItemActions, ItemActions, ItemPermissions, PrepareButton, RepeaterAction,
    at_most, insert_after, items, new_key,
};
use crate::forms::{Field, Limit};
use crate::props::Prop;
use crate::schemas::{InvalidArguments, Method, Modal};
use crate::{Context, localization};

impl HasItemActions for Builder {
    fn item_actions(&self) -> &ItemActions {
        self.repeating.item_actions()
    }
    fn item_permissions(&self) -> ItemPermissions {
        self.repeating.item_permissions()
    }
    fn extra_actions(&self, _: &Context) -> Option<Prop<Vec<Action>>> {
        if self.extra_item_actions.is_empty() {
            return None;
        }
        let lists = Arc::new(self.extra_item_actions.clone());
        Some(Prop::from(move |context: Context| {
            let lists = Arc::clone(&lists);
            async move {
                let mut actions: Vec<Action> = Vec::new();
                for list in lists.iter() {
                    for action in list.resolve(&context).await? {
                        if let Some(previous) = actions
                            .iter_mut()
                            .find(|previous| previous.name() == action.name())
                        {
                            *previous = action;
                        } else {
                            actions.push(action);
                        }
                    }
                }
                Ok(actions)
            }
        }))
    }
    fn button_label(&self, operation: RepeaterAction) -> ButtonLabel {
        self.repeating.button_label(operation)
    }
    fn max_items(&self) -> Prop<Option<u32>> {
        HasItemActions::max_items(&self.repeating)
    }

    fn server_buttons(&self) -> &'static [RepeaterAction] {
        if self.previews.value() == Some(&false) {
            &[RepeaterAction::Add, RepeaterAction::AddBetween]
        } else {
            &[
                RepeaterAction::Add,
                RepeaterAction::AddBetween,
                RepeaterAction::Edit,
            ]
        }
    }

    fn item_guard(&self, operation: RepeaterAction) -> Option<Prop<bool>> {
        let blocks = self.blocks.clone();
        let path = self.path();
        Some(Prop::from(move |context: Context| {
            let blocks = blocks.clone();
            let owner = context.beside_items();
            let path = path(&owner);
            async move {
                let block = blocks
                    .select(&owner, context.get_string("type").as_deref())
                    .await?;
                Ok(!block.hidden.resolve(&owner).await?
                    && (operation != RepeaterAction::Clone
                        || !block.at_limit(&owner, &path).await?))
            }
        }))
    }

    fn prepare_button(
        &self,
        context: &Context,
        operation: RepeaterAction,
        item: Option<String>,
    ) -> Option<PrepareButton> {
        if !matches!(
            operation,
            RepeaterAction::Add | RepeaterAction::AddBetween | RepeaterAction::Edit
        ) {
            return None;
        }
        let editor = Arc::new(Editor {
            blocks: self.blocks.clone(),
            operation,
            item,
            name: self.base().name.clone(),
            path: self.path()(context),
            previews: self.previews.clone(),
            label: self.base().label.clone(),
            disabled: self.base().disabled.clone(),
            addable: self.item_actions().addable.clone(),
            between: self.item_actions().add_between.clone(),
            maximum: HasItemActions::max_items(self),
            limit: self.limit(),
        });
        Some(Arc::new(move |owner, action| {
            let editor = Arc::clone(&editor);
            Box::pin(async move { editor.configure(&owner, action).await })
        }))
    }
}

struct Editor {
    blocks: Catalogue,
    operation: RepeaterAction,
    item: Option<String>,
    name: String,
    path: String,
    previews: Prop<bool>,
    label: Prop<String>,
    disabled: Prop<bool>,
    addable: Prop<bool>,
    between: Prop<bool>,
    maximum: Prop<Option<u32>>,
    limit: Limit,
}

impl Editor {
    async fn select(
        &self,
        owner: &Context,
        arguments: &Map<String, Value>,
    ) -> laravel::Result<Block> {
        let current = items(owner, &self.path);
        if let Some(key) = &self.item
            && (current.get(key).is_none() || arguments.get("identity") != current[key].get("type"))
        {
            return Err(
                InvalidArguments("filament-forms::validation.items.stale_action").error(owner),
            );
        }
        let editing = self.operation == RepeaterAction::Edit;
        let name = arguments
            .get(if editing { "identity" } else { "block" })
            .and_then(Value::as_str);
        let block = self.blocks.select(owner, name).await?;
        if self.disabled.resolve(owner).await? || block.hidden.resolve(owner).await? {
            return Err(laravel::abort(403));
        }
        if editing {
            if !self.previews.resolve(owner).await? {
                return Err(laravel::abort(403));
            }
        } else {
            if !self.addable.resolve(owner).await?
                || self.item.is_some() && !self.between.resolve(owner).await?
                || at_most(&self.maximum, owner, current.len()).await?
                || block.at_limit(owner, &self.path).await?
            {
                return Err(laravel::abort(403));
            }
            if current.len() >= self.limit.resolve(owner).await? {
                return Err(laravel::abort(422));
            }
        }
        Ok(block)
    }

    async fn configure(
        self: Arc<Self>,
        owner: &Context,
        mut action: Action,
    ) -> laravel::Result<Action> {
        let editing = self.operation == RepeaterAction::Edit;
        let previews = self.previews.resolve(owner).await?;
        if editing && !previews {
            return Ok(action
                .visible(false)
                .action(Method::write(|_, _: Value| async { Ok(false) })));
        }
        let editor = Arc::clone(&self);
        let scope = owner.scope();
        let save = Method::write(move |context: Context, input: Map<String, Value>| {
            let editor = Arc::clone(&editor);
            let owner = scope(&context);
            async move {
                // Only an isolated form supplies data. Direct method arguments select a type.
                let arguments = if context.is_handoff() {
                    context.arguments()
                } else {
                    &input
                };
                let block = editor.select(&owner, arguments).await?;
                let data = if context.is_handoff() {
                    input
                } else {
                    Map::new()
                };
                let value = json!({"type":block.name, "data": data});
                let mut current = items(&owner, &editor.path);
                let key = new_key(|key| current.contains_key(key));
                match &editor.item {
                    Some(item) if editing => {
                        current.insert(item.clone(), value);
                    }
                    Some(item) => {
                        current = insert_after(current, item, &key, value)
                            .ok_or_else(|| laravel::abort(422))?;
                    }
                    None => {
                        current.insert(key, value);
                    }
                }
                owner.state().set(&editor.path, current);
                Ok(true)
            }
        });
        action = if editing {
            action
                .action(save)
                .fill_form(|context: Context| async move { Ok(context.get("data")) })
        } else {
            action.repeater_action(save, self.operation.name())
        };
        if !previews {
            return Ok(action);
        }
        let operation = match self.operation {
            RepeaterAction::AddBetween => "add_between",
            operation => operation.name(),
        };
        let prefix = format!("filament-forms::components.builder.actions.{operation}.modal");
        let heading = localization::replace(
            &format!("{prefix}.heading"),
            &[("label", self.label.resolve(owner).await?)],
        );
        let submit = if editing { "save" } else { "add" };
        let modal = Modal::new()
            .heading(heading)
            .submit_action_label(localization::get(&format!(
                "{prefix}.actions.{submit}.label"
            )));
        let scope = owner.scope();
        Ok(action.modal(modal).schema(move |context: Context| {
            let editor = Arc::clone(&self);
            let owner = scope(&context);
            async move {
                let block = editor.select(&owner, context.arguments()).await?;
                let data = if editing {
                    data_context(&context)
                } else {
                    // An insert button belongs to its predecessor. Resolve the new schema at
                    // an impossible item key so relative reads never borrow that item's data.
                    let mut levels = owner.container_levels().to_vec();
                    levels.extend([editor.name.clone(), "@new".to_owned(), "data".to_owned()]);
                    owner.at(&levels)
                };
                let mut schema = block.resolved_schema(&data).await?;
                schema.edits_draft = true;
                Ok(schema.lazy_loaded(false))
            }
        }))
    }
}

pub(super) fn label(operation: RepeaterAction) -> &'static str {
    match operation {
        RepeaterAction::Add => "filament-forms::components.builder.actions.add.label",
        RepeaterAction::AddBetween => {
            "filament-forms::components.builder.actions.add_between.label"
        }
        RepeaterAction::Edit => "filament-forms::components.builder.actions.edit.label",
        RepeaterAction::Clone => "filament-forms::components.builder.actions.clone.label",
        RepeaterAction::Collapse => "filament-forms::components.builder.actions.collapse.label",
        RepeaterAction::CollapseAll => {
            "filament-forms::components.builder.actions.collapse_all.label"
        }
        RepeaterAction::Delete => "filament-forms::components.builder.actions.delete.label",
        RepeaterAction::Expand => "filament-forms::components.builder.actions.expand.label",
        RepeaterAction::ExpandAll => "filament-forms::components.builder.actions.expand_all.label",
        RepeaterAction::MoveDown => "filament-forms::components.builder.actions.move_down.label",
        RepeaterAction::MoveUp => "filament-forms::components.builder.actions.move_up.label",
        RepeaterAction::Reorder => "filament-forms::components.builder.actions.reorder.label",
    }
}
