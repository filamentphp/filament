//! Ordered, typed blocks of form fields.

mod actions;
mod block;

use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::{Value, json};

use super::item_actions::{CLONE, DELETE, HasItemActions, REORDER, action_builder};
use super::{BoxFuture, Field, FieldBase, FieldName, IntoRepeaterLabel, Repeater, ResolvedField};
use crate::actions::Action;
use crate::props::{Prop, Props};
use crate::schemas::{Breakpoint, Component, Method, Responsive};
use crate::{Alignment, Attributes, Context, Schema, Width, localization};
use block::Catalogue;
pub use block::{Block, IntoBlockText};

/// An ordered list of blocks. Each item's `type` selects a [`Block`] and its fields
/// live under `data`. The form submits a list without the browser's item keys.
#[derive(Clone, Debug)]
pub struct Builder {
    repeating: Repeater,
    blocks: Catalogue,
    extra_item_actions: Vec<Prop<Vec<Action>>>,
    labels: Prop<bool>,
    icons: Prop<bool>,
    previews: Prop<bool>,
    interactive: Prop<bool>,
    columns: Vec<Prop<Responsive<usize>>>,
    width: Option<Prop<Width>>,
    searchable: Prop<bool>,
    prompt: Prop<String>,
    no_results: Prop<String>,
}

field_builders!(Builder);

macro_rules! repeating_setting {
    ($name:ident, $setting:ident, $value:ty, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name(mut self, value: impl Into<Prop<$value>>) -> Self {
            self.repeating = self.repeating.$setting(value);
            self
        }
    };
}

impl Builder {
    /// Creates an empty builder at the given state path or model column.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        let mut repeating = Repeater::new(name).add_between(true).item_numbers(true);
        "builder".clone_into(&mut repeating.field.kind);
        repeating.action_label = actions::label;
        Self {
            repeating,
            blocks: Catalogue(Arc::new(Prop::fixed(Vec::new()))),
            extra_item_actions: Vec::new(),
            labels: true.into(),
            icons: false.into(),
            previews: false.into(),
            interactive: false.into(),
            columns: Vec::new(),
            width: None,
            searchable: false.into(),
            prompt: Prop::translated(
                "filament-forms::components.builder.block_picker.search_prompt",
            ),
            no_results: Prop::translated(
                "filament-forms::components.builder.block_picker.no_search_results_message",
            ),
        }
    }

    /// Starts with an attribute's name, label and rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Replaces the catalogue. A callback runs beside the builder, not inside an item.
    #[must_use]
    pub fn blocks(mut self, blocks: impl Into<Prop<Vec<Block>>>) -> Self {
        self.blocks = Catalogue(Arc::new(blocks.into()));
        self
    }

    /// Shows labels in item headers, `true` by default.
    #[must_use]
    pub fn block_labels(mut self, labels: impl Into<Prop<bool>>) -> Self {
        self.labels = labels.into();
        self
    }

    /// Shows the picker icons in item headers as well.
    #[must_use]
    pub fn block_icons(mut self, icons: impl Into<Prop<bool>>) -> Self {
        self.icons = icons.into();
        self
    }

    /// Opens the editor in a modal and shows registered previews. Resets interactivity.
    #[must_use]
    pub fn block_previews(mut self, previews: impl Into<Prop<bool>>) -> Self {
        self.previews = previews.into();
        self.interactive = false.into();
        self
    }

    /// Makes previews interactive, with a separate edit button.
    #[must_use]
    pub fn block_previews_are_interactive(mut self, interactive: impl Into<Prop<bool>>) -> Self {
        self.interactive = interactive.into();
        self
    }

    /// Merges a column count at `Lg` or counts at the given breakpoints.
    #[must_use]
    pub fn block_picker_columns(mut self, columns: impl Into<Prop<Responsive<usize>>>) -> Self {
        self.columns.push(columns.into());
        self
    }

    /// Overrides the picker width inferred from its largest column count.
    #[must_use]
    pub fn block_picker_width(mut self, width: impl Into<Prop<Width>>) -> Self {
        self.width = Some(width.into());
        self
    }

    /// Restores the width inferred from the column counts.
    #[must_use]
    pub fn without_block_picker_width(mut self) -> Self {
        self.width = None;
        self
    }

    /// Lets users filter the available blocks by label in the browser.
    #[must_use]
    pub fn searchable(mut self, searchable: impl Into<Prop<bool>>) -> Self {
        self.searchable = searchable.into();
        self
    }

    /// Sets the picker's search input prompt.
    #[must_use]
    pub fn search_prompt<Kind>(mut self, message: impl IntoBlockText<Kind>) -> Self {
        self.prompt = message.into_block_text();
        self
    }

    /// Sets the message for a search with no matches.
    #[must_use]
    pub fn no_search_results_message<Kind>(mut self, message: impl IntoBlockText<Kind>) -> Self {
        self.no_results = message.into_block_text();
        self
    }

    repeating_setting!(
        block_numbers,
        item_numbers,
        bool,
        "Numbers the blocks in order, `true` by default."
    );
    repeating_setting!(
        block_headers,
        item_headers,
        bool,
        "Shows block headers and their controls, `true` by default."
    );
    repeating_setting!(
        truncate_block_label,
        truncate_item_label,
        bool,
        "Truncates long labels, `true` by default."
    );
    repeating_setting!(
        addable,
        addable,
        bool,
        "Allows adding blocks, `true` by default."
    );
    repeating_setting!(
        add_between,
        add_between,
        bool,
        "Allows insertion between blocks, `true` by default."
    );
    repeating_setting!(
        add_action_label,
        add_action_label,
        String,
        "Sets the add button label."
    );
    repeating_setting!(
        add_action_alignment,
        add_action_alignment,
        Alignment,
        "Aligns the add button, centered by default."
    );
    repeating_setting!(
        add_between_action_label,
        add_between_action_label,
        String,
        "Sets the insert button label."
    );
    repeating_setting!(
        deletable,
        deletable,
        bool,
        "Allows deleting a block, evaluated inside each item."
    );
    repeating_setting!(
        cloneable,
        cloneable,
        bool,
        "Allows cloning a block, evaluated inside each item."
    );
    repeating_setting!(
        reorderable,
        reorderable,
        bool,
        "Allows reordering, `true` by default."
    );
    repeating_setting!(
        reorderable_with_buttons,
        reorderable_with_buttons,
        bool,
        "Shows move buttons."
    );
    repeating_setting!(
        reorderable_with_drag_and_drop,
        reorderable_with_drag_and_drop,
        bool,
        "Shows drag handles, `true` by default."
    );
    repeating_setting!(
        collapsible,
        collapsible,
        bool,
        "Allows collapsing and expanding blocks."
    );
    repeating_setting!(
        collapsed,
        collapsed,
        bool,
        "Starts blocks collapsed and makes them collapsible unless explicitly disabled."
    );
    repeating_setting!(
        min_items,
        min_items,
        Option<u32>,
        "Sets the minimum total block count."
    );
    repeating_setting!(
        max_items,
        max_items,
        Option<u32>,
        "Sets the maximum total block count, independently of processing limits."
    );

    /// Adds actions inside each block. Later actions with the same name replace earlier ones.
    #[must_use]
    pub fn extra_item_actions(mut self, actions: impl Into<Prop<Vec<Action>>>) -> Self {
        self.extra_item_actions.push(actions.into());
        self
    }

    /// Removes the minimum total block count.
    #[must_use]
    pub fn without_min_items(self) -> Self {
        self.min_items(Prop::fixed(None))
    }

    /// Removes the maximum total block count.
    #[must_use]
    pub fn without_max_items(self) -> Self {
        self.max_items(Prop::fixed(None))
    }

    /// Sets the text between blocks.
    #[must_use]
    pub fn label_between_items<Kind>(mut self, label: impl IntoRepeaterLabel<Kind>) -> Self {
        self.repeating = self.repeating.label_between_items(label);
        self
    }

    action_builder!(add_action, Add, "add", repeating);
    action_builder!(add_between_action, AddBetween, "insert between", repeating);
    action_builder!(edit_action, Edit, "edit", repeating);
    action_builder!(clone_action, Clone, "clone", repeating);
    action_builder!(delete_action, Delete, "delete", repeating);
    action_builder!(move_up_action, MoveUp, "move up", repeating);
    action_builder!(move_down_action, MoveDown, "move down", repeating);
    action_builder!(reorder_action, Reorder, "drag to reorder", repeating);
    action_builder!(collapse_action, Collapse, "collapse", repeating);
    action_builder!(expand_action, Expand, "expand", repeating);
    action_builder!(collapse_all_action, CollapseAll, "collapse all", repeating);
    action_builder!(expand_all_action, ExpandAll, "expand all", repeating);
}

impl Field for Builder {
    fn base(&self) -> &FieldBase {
        self.repeating.base()
    }
    fn base_mut(&mut self) -> &mut FieldBase {
        self.repeating.base_mut()
    }

    fn configure(&mut self) {
        let blocks = self.blocks.clone();
        self.repeating.schema = Prop::from(move |context: Context| {
            let blocks = blocks.clone();
            async move {
                let block = blocks
                    .select(
                        &context.beside_items(),
                        context.get_string("type").as_deref(),
                    )
                    .await?;
                block.resolved_schema(&data_context(&context)).await
            }
        });
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        self.repeating.item_schema()
    }
    fn item_kind(&self) -> &'static str {
        "builder-item"
    }
    fn item_identity(&self) -> Option<&str> {
        Some("type")
    }
    #[expect(
        clippy::unnecessary_literal_bound,
        reason = "the trait lets other fields return a path they own"
    )]
    fn item_data_path(&self) -> &str {
        "data"
    }

    fn fixed_item_schemas(&self) -> Vec<&Schema> {
        let Some(blocks) = self.blocks.0.value() else {
            return Vec::new();
        };
        Catalogue::entries(blocks)
            .filter_map(|(block, _)| block.schema.value())
            .collect()
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        self.repeating.validate()?;
        if self.base().has_relationship() {
            return Err(vec![
                "a builder stores blocks in one attribute; use a repeater for related records"
                    .to_owned(),
            ]);
        }
        if let Some(blocks) = self.blocks.0.value() {
            Catalogue::validate(blocks).map_err(|error| vec![error.to_owned()])?;
        }
        Ok(())
    }

    fn filled_items(&self, value: Value) -> laravel::Result<Value> {
        let valid = |item: &Value| item["type"].is_string() && item["data"].is_object();
        if !match &value {
            Value::Null => true,
            Value::Array(items) => items.iter().all(valid),
            Value::Object(items) => items.values().all(valid),
            _ => false,
        } {
            return Err(laravel::Error::msg(
                "a builder must be filled with blocks with a type and a data object",
            ));
        }
        Ok(value)
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if let Some(error) = self.repeating.validate_state(context, value, field).await? {
                return Ok(Some(error));
            }
            let blocks = self.blocks.resolve(context).await?;
            for (block, _) in Catalogue::entries(&blocks) {
                if let Some(maximum) = block.maximum.resolve(context).await?
                    && block.count(value.as_object()) > maximum as usize
                {
                    return Ok(Some(localization::replace(
                        "filament-forms::validation.builder.max_items",
                        &[
                            ("block", block.resolved_label(context).await?),
                            ("max", maximum.to_string()),
                        ],
                    )));
                }
            }
            Ok(None)
        })
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut picker = Vec::new();
            let blocks = self.blocks.resolve(context).await?;
            for (block, group) in Catalogue::entries(&blocks) {
                if !block.authorization_response(context).await?.allowed()
                    || block.hidden.resolve(context).await?
                    || block.at_limit(context, field.state_path()).await?
                {
                    continue;
                }
                picker.push(json!({"name":block.name,"group":group,"label":block.resolved_label(context).await?,"icon":block.icon.resolve(context).await?}));
            }
            let mut columns = Responsive::from([(Breakpoint::Default, 1)]);
            for setting in &self.columns {
                let counts = setting.resolve(context).await?;
                if !counts.is_valid() {
                    return Err(laravel::Error::msg("block picker columns must be positive"));
                }
                columns.merge_columns(counts);
            }
            let props = self
                .repeating
                .props(context, field)
                .await?
                .insert("blocks", picker)
                .insert("blockPickerColumns", &columns)
                .insert("blockPreviews", self.previews.resolve(context).await?)
                .prop("interactiveBlockPreviews", &self.interactive, context)
                .await?
                .prop("blockLabels", &self.labels, context)
                .await?
                .prop("searchable", &self.searchable, context)
                .await?
                .prop("searchPrompt", &self.prompt, context)
                .await?
                .prop("noSearchResultsMessage", &self.no_results, context)
                .await?;
            if let Some(width) = &self.width {
                return props.prop("blockPickerWidth", width, context).await;
            }
            Ok(props.insert(
                "blockPickerWidth",
                match columns.max_columns() {
                    Some(2) => Some(Width::Medium),
                    Some(3) => Some(Width::TwoExtraLarge),
                    Some(4) => Some(Width::FourExtraLarge),
                    Some(5) => Some(Width::SixExtraLarge),
                    Some(6) => Some(Width::SevenExtraLarge),
                    _ => None,
                },
            ))
        })
    }

    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let owner = context.beside_items();
            let block = self
                .blocks
                .select(&owner, context.get_string("type").as_deref())
                .await?;
            let data = data_context(context);
            let mut props = self.repeating.item_props(context).await?;
            if block.at_limit(&owner, &self.path()(&owner)).await? {
                props = props.insert("cloneable", false);
            }
            Ok(props
                .insert("visible", !block.hidden.resolve(&owner).await?)
                .insert(
                    "label",
                    if block.hidden_label.resolve(&data).await? {
                        None
                    } else {
                        Some(block.resolved_label(&data).await?)
                    },
                )
                .insert(
                    "icon",
                    if self.icons.resolve(&owner).await? {
                        block.icon.resolve(&data).await?
                    } else {
                        None
                    },
                )
                .insert(
                    "preview",
                    if self.previews.resolve(&owner).await? {
                        block.preview.resolve(&data).await?
                    } else {
                        None
                    },
                ))
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::from([
            (DELETE.to_owned(), self.delete()),
            (CLONE.to_owned(), self.clone_item()),
            (REORDER.to_owned(), self.reorder()),
        ])
    }

    fn slots(&self, context: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        self.action_slots(context, item)
    }
}

fn data_context(context: &Context) -> Context {
    let mut levels = context.container_levels().to_vec();
    levels.push("data".to_owned());
    let data = context.at(&levels);
    if let Some((key, index)) = context.item_key().zip(context.item_index()) {
        return data.with_item(key, index);
    }
    data
}
