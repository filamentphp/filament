use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;

use serde_json::{Map, Value, json};

use super::{Form, levels};
use crate::forms::{DEFAULT_ITEM_LIMIT, Field, FormState, join};
use crate::infolists::EntryScope;
use crate::props::Prop;
use crate::schemas::Inner;
use crate::tree::{self, Children, Mode};
use crate::{Context, Schema};

const ITEM: &str = "__fi__";

impl Form {
    pub(super) async fn local_items(&self, context: &Context, key: &str) -> Option<Value> {
        if context.disabled_outside() || self.persistence.is_some() || self.subject.is_some() {
            return None;
        }
        let limit = self.item_limit.fixed().filter(|limit| *limit > 0)?;
        let mut items = LocalItems::default();
        items.inspect(&self.schema, "")?;
        if !items.has_non_live || items.needs_defaults && items.has_preview {
            return None;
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

        let mut fields = Map::new();
        for (path, field_limit) in &mut items.fields {
            fields.insert(
                path.clone(),
                json!({"limit": field_limit, "add": !items.needs_defaults}),
            );
            // Previews only have to accommodate rows the form itself permits.
            *field_limit = limit.min(*field_limit);
        }
        let mut props = json!({"limit": limit, "fields": fields});
        if items.needs_defaults {
            return Some(props);
        }

        // Resolve separately from the request memo. Only synthetic rows and their
        // fixed defaults are needed; never copy filled rows or rerun a form fill.
        let scope = EntryScope {
            local_items: Some(Arc::new(items.fields)),
            ..EntryScope::default()
        };
        let state = items.state;
        let mut tree = tree::resolve(
            Children::new(&[], &self.schema, &scope, false),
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

        for (index, field, path) in tree.fields() {
            if inside_item(path) && field.item_schema().is_none() {
                let value = field.default(&tree.at(context, index), &state).await.ok()?;
                state.set(path, value);
            }
        }
        tree.values = state.snapshot();
        let mut defaults = Self::browser_flat(&tree, context, &state).await.ok()?;
        defaults.retain(|path, _| inside_item(path));
        // A preview may not match an editable collection. Failure to render an
        // example must not prevent the actual form from rendering.
        props["schema"] = json!(tree.render_all(&tree.roots, context, &state).await.ok()?);
        props["state"] = Value::Object(defaults);
        Some(props)
    }
}

#[derive(Default)]
struct LocalItems {
    fields: BTreeMap<String, usize>,
    paths: HashSet<String>,
    state: FormState,
    has_non_live: bool,
    needs_defaults: bool,
    has_preview: bool,
}

impl LocalItems {
    // Inspect declarations, including children of empty collections and previews,
    // before resolving any defaults, subjects, schemas or props.
    fn inspect(&mut self, schema: &Schema, parent: &str) -> Option<()> {
        if schema.subject.is_some() {
            return None;
        }
        for component in schema.components.iter() {
            match &*component.0 {
                Inner::Form(_) => return None,
                Inner::Field(field) => self.field(&**field, parent)?,
                Inner::Node(node) => {
                    if !node.supports_local_items
                        || node.subject_binding().is_some()
                        || !node.slots.is_empty()
                        || !editable(&node.hidden, &node.disabled)
                        || node.key.as_deref().is_some_and(inside_item)
                    {
                        return None;
                    }
                    self.has_preview |= node.display_items.is_some();
                    let nested = match node.state_path.as_deref() {
                        Some(path) if inside_item(path) => return None,
                        Some(path) if !path.is_empty() => Some(join(parent, path)),
                        _ => None,
                    };
                    self.inspect(node.schema.value()?, nested.as_deref().unwrap_or(parent))?;
                }
            }
        }
        Some(())
    }

    fn field(&mut self, field: &dyn Field, parent: &str) -> Option<()> {
        let base = field.base();
        let path = join(parent, field.name());
        if !field.supports_local_items()
            || base.subject.is_some()
            || base.has_relationship()
            || field.item_identity().is_some()
            || !base.label.is_local()
            || !base.helper_text.is_local()
            || !base.required.is_local()
            || !editable(&base.hidden, &base.disabled)
            || inside_item(field.name())
            || inside_item(field.key())
            || !self.paths.insert(path.clone())
        {
            return None;
        }
        let live = base.live.value()?.is_some();
        if let Some(schema) = field.item_schema() {
            if base.fill_using.is_some() {
                return None;
            }
            let limit = match &base.item_limit {
                Some(limit) => limit.fixed().filter(|limit| *limit > 0)?,
                None => DEFAULT_ITEM_LIMIT,
            };
            // Live collections still contribute to the total and scope nested paths.
            self.has_non_live |= !live;
            self.fields.insert(path.clone(), limit);
            let item = join(&path, ITEM);
            self.state.set(&item, json!({}));
            self.inspect(schema.value()?, &item)?;
        } else if inside_item(parent) && (base.fill_using.is_some() || !field.has_fixed_default()) {
            self.needs_defaults = true;
        }
        Some(())
    }
}

fn inside_item(path: &str) -> bool {
    path.split('.').any(|segment| segment == ITEM)
}

fn editable(hidden: &Prop<bool>, disabled: &Prop<bool>) -> bool {
    (hidden.value() == Some(&false) || hidden.is_expression()) && disabled.value() == Some(&false)
}
