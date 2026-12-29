use std::collections::BTreeMap;

use laravel::auth::Access;
use laravel::validation::Rule;
use serde_json::Value;

use super::Column;
use super::editable_column::{EditableColumn, editable_column_builders};
use crate::forms::Checkbox;
use crate::props::Prop;
use crate::resources::AttributeName;
use crate::{Attribute, Attributes, Context};

/// A checkbox that saves a boolean on its own row when changed.
#[derive(Debug)]
pub struct CheckboxColumn<A = Context> {
    column: Column<A>,
    edit: EditableColumn<Checkbox>,
}

editable_column_builders!(CheckboxColumn, Checkbox, bool, "checkbox-column");
