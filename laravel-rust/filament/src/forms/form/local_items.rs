use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;

use serde_json::{Map, Value, json};

use super::{Form, levels};
use crate::forms::{DEFAULT_MAX_ITEMS_FOR_PROCESSING, Field, FormState, get_path, join};
use crate::infolists::EntryScope;
use crate::props::Prop;
use crate::schemas::{Component, CustomComponent, Inner, Node, NodeProps};
use crate::tree::{self, Children, Mode};
use crate::{Context, Schema};

const ITEM: &str = "__fi__";

impl Form {
    pub(super) async fn local_items(
        &self,
        context: &Context,
        key: &str,
        rendered: &[Node],
        collections: &BTreeMap<String, Option<String>>,
    ) -> Option<Value> {
        if context.disabled_outside() {
            return None;
        }
        let limit = self
            .max_items_for_processing
            .fixed()
            .filter(|limit| *limit > 0)?;
        let mut items = LocalItems::default();
        let schema = items.project(&self.schema, "", rendered)?;
        if !items.has_edits {
            return None;
        }

        // A custom field's runtime slots can introduce collections outside its declared
        // schema. Every real collection must match a path the browser will count.
        for path in collections.keys() {
            if items.fields.contains_key(path) {
                continue;
            }
            let mut template = String::new();
            for segment in path.split('.') {
                let item = items.fields.contains_key(&template);
                if !template.is_empty() {
                    template.push('.');
                }
                template.push_str(if item { ITEM } else { segment });
            }
            items.fields.get(&template)?;
        }

        // A dotted sibling is not a child of a collection, even if it shares its prefix.
        for path in &items.paths {
            for (index, _) in path.match_indices('.') {
                if items.paths.contains(&path[..index])
                    && path[index + 1..].split('.').next() != Some(ITEM)
                {
                    return None;
                }
            }
        }

        if items.templates.is_empty() {
            return (items.previews == 0).then(|| json!({"limit": limit, "fields": items.fields}));
        }

        // Resolve separately from the request memo. Only synthetic rows and their
        // fixed defaults are needed; never copy filled rows or rerun a form fill.
        let context = &context.with_subject(None);
        let state = FormState::default();
        for (path, field_limit) in &mut items.templates {
            state.set(join(path, ITEM), json!({}));
            // Previews only have to accommodate rows the form itself permits.
            *field_limit = limit.min(*field_limit);
        }
        let scope = EntryScope {
            local_items: Some(Arc::new(items.templates)),
            ..EntryScope::default()
        };
        let mut tree = tree::resolve(
            Children::new(&[], &schema, &scope, false),
            &levels(key),
            &[],
            Mode::Live {
                context,
                state: &state,
                discover_hidden_schemas: false,
                schemas_hidden: false,
            },
        )
        .await
        .ok()?;

        // Entries can bind to declared scalars outside the example. Only their
        // paths are needed, never their actual values or application defaults.
        Arc::get_mut(&mut tree.paths)?.fields.extend(
            items
                .paths
                .into_iter()
                .filter(|path| !inside_item(path) && !items.fields.contains_key(path)),
        );

        for (index, field, path) in tree.fields() {
            if field.item_schema().is_some() {
                items.fields.get(path)?;
                continue;
            }
            if field.base().fill_using.is_some() || !field.has_fixed_default() {
                // A new parent starts with empty child collections. Only its own
                // scalars need defaults, and a duplicate already has their values.
                let (owner, _) = path.rsplit_once(".__fi__.")?;
                items.fields.get_mut(owner)?["mode"] = json!("copy");
                continue;
            }
            let value = field.default(&tree.at(context, index), &state).await.ok()?;
            state.set(path, value);
        }
        tree.values = state.snapshot();
        let mut defaults = Self::browser_flat(&tree, context, &state).await.ok()?;
        defaults.retain(|path, _| inside_item(path) && get_path(&tree.values, path).is_some());
        // A preview may not match an editable collection. Failure to render an
        // example must not prevent the actual form from rendering.
        let schema = tree.render_all(&tree.roots, context, &state).await.ok()?;
        Some(json!({"limit": limit, "fields": items.fields, "schema": schema, "state": defaults}))
    }
}

#[derive(Default)]
struct LocalItems {
    fields: Map<String, Value>,
    templates: BTreeMap<String, usize>,
    paths: HashSet<String>,
    has_edits: bool,
    previews: usize,
}

impl LocalItems {
    // Keep the ordinary schema's positions and scopes. Outside an item the
    // browser already has the real node, so no app callback needs to run.
    fn project(&mut self, schema: &Schema, parent: &str, rendered: &[Node]) -> Option<Schema> {
        if schema.lazy_loaded.is_some() {
            return None;
        }
        let mut projected = schema.clone();
        if projected.subject.take().is_some() {
            projected = projected.from_state(schema.entry_scope(&EntryScope::default()).from_state);
        }
        projected.components = Arc::new(self.components(&schema.components, parent, rendered)?);
        Some(projected)
    }

    fn components(
        &mut self,
        components: &[Component],
        parent: &str,
        rendered: &[Node],
    ) -> Option<Vec<Component>> {
        let mut projected = Vec::with_capacity(components.len());
        for (index, component) in components.iter().enumerate() {
            let kind = match &*component.0 {
                Inner::Form(_) => return None,
                Inner::Field(field)
                    if field.item_schema().is_none()
                        && field.base().wrapper.content_slots.is_empty() =>
                {
                    self.path(&**field, parent)?;
                    &field.base().kind
                }
                Inner::Node(node) if node.display_items.is_none() => {
                    let nested = container(node, parent)?;
                    let before = self.fields.len();
                    let examples = self.templates.len() + self.previews;
                    let current = rendered.get(index);
                    let children = current.map_or(&[][..], |current| current.schema.as_slice());
                    let slots = self.components(&node.slots, &nested, children)?;
                    let body = self.project(
                        node.schema.value()?,
                        &nested,
                        children.get(slots.len()..).unwrap_or_default(),
                    )?;
                    let has_examples = examples != self.templates.len() + self.previews;
                    if (before != self.fields.len() || has_examples)
                        && (!editable(&node.hidden, &node.disabled) || node.authorized.is_some())
                    {
                        return None;
                    }
                    if has_examples {
                        // Keep the layout's public props without rerunning its renderer.
                        let mut layout = CustomComponent::new(&node.kind, ()).schema(body);
                        layout.props = NodeProps::Static(current?.props.clone());
                        layout.key.clone_from(&node.key);
                        layout.state_path = node.nested_state_path().map(str::to_owned);
                        layout.slots = slots;
                        projected.push(layout.into());
                        continue;
                    }
                    &node.kind
                }
                _ => {
                    if self.branch(component, parent)? {
                        projected.push(component.clone());
                        continue;
                    }
                    let Inner::Field(field) = &*component.0 else {
                        return None;
                    };
                    &field.base().kind
                }
            };
            projected.push(CustomComponent::new(kind, ()).hidden(true).into());
        }
        Some(projected)
    }

    fn branch(&mut self, component: &Component, parent: &str) -> Option<bool> {
        let mut branch = Branch::default();
        self.inspect(&mut branch, component, parent)?;
        self.previews += usize::from(branch.preview);
        let reusable = !branch.server && !branch.existing_only;
        if !reusable && branch.preview {
            return None;
        }
        let mut copies = Vec::new();
        for (path, limit, default_items) in branch.collections {
            let mode = if reusable {
                self.templates.insert(path.clone(), limit);
                "create"
            } else if branch.server {
                "server"
            } else if branch.reorder_only.contains(&path) {
                "reorder"
            } else {
                "existing"
            };
            self.has_edits |= !branch.server;
            let mut field = json!({"limit": limit, "mode": mode});
            // A new surrounding item starts a nested collection with its default items, which
            // only the server can build when their count isn't fixed.
            if reusable && let Some((owner, _)) = path.rsplit_once(".__fi__.") {
                match default_items {
                    Some(0) => {}
                    Some(count) => field["defaultItems"] = json!(count),
                    None => copies.push(owner.to_owned()),
                }
            }
            self.fields.insert(path, field);
        }
        for owner in copies {
            if let Some(field) = self.fields.get_mut(&owner) {
                field["mode"] = json!("copy");
            }
        }
        Some(reusable)
    }

    // Inspect complete declarations, even when no real rows exist. A branch
    // can reuse existing keys without being able to manufacture a new row.
    #[expect(
        clippy::too_many_lines,
        reason = "each kind of component declares its items differently"
    )]
    fn inspect(&mut self, branch: &mut Branch, component: &Component, parent: &str) -> Option<()> {
        let (schema, nested) = match &*component.0 {
            Inner::Form(_) => return None,
            Inner::Node(node) => {
                if !visible(&node.hidden) || node.authorized.is_some() {
                    return None;
                }
                branch.preview |= node.display_items.is_some();
                branch.server |= node.uses_item_context
                    || !node.placement.is_local()
                    || !node.layout.is_local()
                    || node.lazy_loaded.is_some()
                    || !node.surfaces.is_empty()
                    || node.disabled.value() != Some(&false);
                branch.existing_only |= !node.supports_local_items
                    || node.grow.as_ref().is_some_and(|grow| !grow.is_local())
                    || node.subject_binding().is_some()
                    || !node.slots.is_empty()
                    // A template can't evaluate an attribute callback for each new item.
                    || node.id.as_ref().is_some_and(|id| id.value().is_none())
                    || node.extra_attributes.iter().any(|attributes| attributes.value().is_none());
                let nested = container(node, parent)?;
                for slot in &node.slots {
                    self.inspect(branch, slot, &nested)?;
                }
                (node.schema.value()?, nested)
            }
            Inner::Field(field) => {
                let path = self.path(&**field, parent)?;
                let base = field.base();
                if field.depends_on_sibling_items()
                    && let Some((owner, _)) = path.rsplit_once(".__fi__.")
                {
                    branch.existing_only = true;
                    branch.reorder_only.insert(owner.to_owned());
                }
                branch.server |= !editable(&base.hidden, &base.disabled)
                    || !base.placement.is_local()
                    || !base.item_layout.is_local()
                    || !base.surfaces.is_empty()
                    || base
                        .attribute_case()
                        .is_some_and(crate::Attribute::restricts_access);
                branch.existing_only |= !field.supports_local_items()
                    || base.grow.as_ref().is_some_and(|grow| !grow.is_local())
                    || base.subject.is_some()
                    || base.has_relationship()
                    || field.item_identity().is_some()
                    || !base.label.is_local()
                    || !base.helper_text.is_local()
                    || !base.required.is_local()
                    || !base.has_fixed_live()
                    || base.wrapper.id.as_ref().is_some_and(|id| id.value().is_none())
                    || base.wrapper.autofocus.value().is_none()
                    || !base.wrapper.hidden_label.is_local()
                    || [&base.wrapper.inline_label, &base.wrapper.marked_as_required]
                        .into_iter()
                        .flatten()
                        .any(|setting| !setting.is_local())
                    || !base.wrapper.hint.is_local()
                    // Slots are components the template can't render without the server.
                    || !base.wrapper.content_slots.is_empty()
                    || !base.wrapper.affix_actions.is_empty()
                    || [
                        &base.extra_input_attributes,
                        &base.wrapper.extra_attributes,
                        &base.wrapper.extra_field_wrapper_attributes,
                    ]
                    .into_iter()
                    .flatten()
                    .any(|attributes| attributes.value().is_none());
                // Wrapper slots share the field's container, even on a collection. Their
                // rows count against other branches' budgets without a reusable template.
                let before = branch.collections.len();
                for (_, slot) in &base.wrapper.content_slots {
                    self.inspect(branch, slot, parent)?;
                }
                // Withheld collections consume a budget the browser cannot count.
                let schema = field.item_schema();
                if (branch.collections.len() != before || schema.is_some())
                    && !visible(&base.hidden)
                {
                    return None;
                }
                let Some(schema) = schema else {
                    return Some(());
                };
                branch.existing_only |= base.fill_using.is_some();
                let limit = match &base.max_items_for_processing {
                    Some(limit) => limit.fixed().filter(|limit| *limit > 0)?,
                    None => DEFAULT_MAX_ITEMS_FOR_PROCESSING,
                };
                let nested = join(&path, ITEM);
                // Any edit can change row counts and positions used by another control.
                branch.server |= !field.supports_local_item_controls();
                let default_items = field
                    .local_default_item_count()
                    .filter(|count| *count <= limit);
                branch.collections.push((path, limit, default_items));
                (schema.value()?, nested)
            }
        };
        branch.server |=
            schema.subject.is_some() || schema.lazy_loaded.is_some() || !schema.layout.is_local();
        for child in schema.components.iter() {
            self.inspect(branch, child, &nested)?;
        }
        Some(())
    }

    fn path(&mut self, field: &dyn Field, parent: &str) -> Option<String> {
        let path = join(parent, field.name());
        (!inside_item(field.name()) && !inside_item(field.key()) && self.paths.insert(path.clone()))
            .then_some(path)
    }
}

#[derive(Default)]
struct Branch {
    /// Each collection's path, limit and fixed default item count.
    collections: Vec<(String, usize, Option<usize>)>,
    reorder_only: HashSet<String>,
    preview: bool,
    existing_only: bool,
    server: bool,
}

fn container(node: &CustomComponent, parent: &str) -> Option<String> {
    if node.key.as_deref().is_some_and(inside_item) {
        return None;
    }
    match node.nested_state_path() {
        Some(path) if inside_item(path) => None,
        Some(path) if !path.is_empty() => Some(join(parent, path)),
        _ => Some(parent.to_owned()),
    }
}

fn inside_item(path: &str) -> bool {
    path.split('.').any(|segment| segment == ITEM)
}

fn editable(hidden: &Prop<bool>, disabled: &Prop<bool>) -> bool {
    visible(hidden) && disabled.value() == Some(&false)
}

fn visible(hidden: &Prop<bool>) -> bool {
    hidden.value() == Some(&false) || hidden.is_expression()
}
