use std::any::TypeId;
use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

use laravel::model::{Field, Model};

use super::{AttributeName, Rule};

/// A model field offered by a resource.
#[derive(Debug)]
pub struct Attribute<A> {
    field: AttributeName,
    readable: Rule<A, bool>,
    pub(crate) sortable: Option<Arc<Rule<A, bool>>>,
}

impl<A> Attribute<A> {
    /// Accepts a Rust field name or a model column, such as `Project::name`.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            field: name.into(),
            readable: true.into(),
            sortable: None,
        }
    }

    /// Restricts who may read, filter and sort by this attribute.
    #[must_use]
    pub fn readable(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.readable = condition.into();
        self
    }

    /// Allows callers to request sorting by this attribute when readable.
    #[must_use]
    pub fn sortable(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.sortable = Some(Arc::new(condition.into()));
        self
    }
}

/// Attributes sharing a read rule, returned at the same level as other attributes.
#[derive(Debug)]
pub struct AttributeGroup<A> {
    name: &'static str,
    readable: Rule<A, bool>,
    attributes: Vec<Attribute<A>>,
}

impl<A> AttributeGroup<A> {
    /// Starts an empty group.
    #[must_use]
    pub fn new(name: &'static str) -> Self {
        Self {
            name,
            readable: true.into(),
            attributes: Vec::new(),
        }
    }

    /// The group's name, not a prefix for its members.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.name
    }

    /// Restricts every member in addition to its own rule.
    #[must_use]
    pub fn readable(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.readable = condition.into();
        self
    }

    /// Replaces the group's members.
    #[must_use]
    pub fn attributes(mut self, attributes: impl IntoIterator<Item = Attribute<A>>) -> Self {
        self.attributes = attributes.into_iter().collect();
        self
    }
}

impl<A> From<Attribute<A>> for AttributeGroup<A> {
    fn from(attribute: Attribute<A>) -> Self {
        Self::new(attribute.field.name).attributes([attribute])
    }
}

type Select<A> = Box<dyn Fn(&A) -> Vec<AttributeGroup<A>> + Send + Sync>;

/// Fixed or caller-dependent attributes for [`Resource::attributes`](super::Resource::attributes).
pub struct Attributes<A> {
    fixed: Vec<AttributeGroup<A>>,
    using: Option<Select<A>>,
}

pub(super) struct Selected<M: Model> {
    pub fields: Vec<SelectedField<M>>,
    pub sortable: BTreeSet<&'static str>,
}

pub(super) struct SelectedField<M: Model> {
    pub column: &'static Field<M>,
    pub value_type: Option<TypeId>,
}

impl<A> Attributes<A> {
    pub(super) fn selected<M: Model>(
        attributes: Option<&Self>,
        access: &A,
        only: Option<&[AttributeName<&str>]>,
        check_sort: impl Fn(&str) -> bool,
    ) -> laravel::Result<Selected<M>> {
        if let Some(names) = only {
            for name in names {
                name.resolve::<M>()?;
            }
        }
        let dynamic = attributes
            .and_then(|attributes| attributes.using.as_ref())
            .map(|select| select(access));
        let groups = dynamic
            .as_deref()
            .or_else(|| attributes.map(|attributes| attributes.fixed.as_slice()))
            .unwrap_or_default();
        let mut seen = BTreeSet::new();
        let mut sortable = BTreeSet::new();
        let mut fields = Vec::new();
        for group in groups {
            let allowed = (group.readable.0)(access);
            for attribute in &group.attributes {
                let name = attribute.field.resolve::<M>()?;
                if name.is_empty() || !seen.insert(name) {
                    return Err(laravel::Error::msg(format!(
                        "invalid or duplicate resource attribute [{name}]"
                    )));
                }
                if !allowed
                    || only.is_some_and(|names| !names.iter().any(|item| item.name == name))
                    || !(attribute.readable.0)(access)
                {
                    continue;
                }
                if check_sort(name)
                    && attribute
                        .sortable
                        .as_ref()
                        .is_some_and(|rule| (rule.0)(access))
                {
                    sortable.insert(attribute.field.name);
                }
                let mut columns = M::META.columns.iter().filter(|column| column.field == name);
                let field = columns.next().ok_or_else(|| {
                    laravel::Error::msg(format!("unknown resource attribute [{name}]"))
                })?;
                if columns.next().is_some() {
                    return Err(laravel::Error::msg(format!(
                        "resource attribute [{name}] maps to multiple columns"
                    )));
                }
                fields.push(SelectedField {
                    column: field,
                    value_type: attribute.field.value_type,
                });
            }
        }
        Ok(Selected { fields, sortable })
    }
}

impl<A> fmt::Debug for Attributes<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Attributes").finish_non_exhaustive()
    }
}

impl<A, T: Into<AttributeGroup<A>>, const N: usize> From<[T; N]> for Attributes<A> {
    fn from(attributes: [T; N]) -> Self {
        Self::from(Vec::from(attributes))
    }
}

impl<A, T: Into<AttributeGroup<A>>> From<Vec<T>> for Attributes<A> {
    fn from(attributes: Vec<T>) -> Self {
        Self {
            fixed: attributes.into_iter().map(Into::into).collect(),
            using: None,
        }
    }
}

impl<A, F, I> From<F> for Attributes<A>
where
    F: Fn(&A) -> I + Send + Sync + 'static,
    I: IntoIterator<Item: Into<AttributeGroup<A>>>,
{
    fn from(select: F) -> Self {
        Self {
            fixed: Vec::new(),
            using: Some(Box::new(move |access| {
                select(access).into_iter().map(Into::into).collect()
            })),
        }
    }
}
