use std::any::{Any, TypeId};
use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

use laravel::model::{Column, Field, Model};
use laravel::numeric::Decimal;
use laravel::str::{Ulid, Uuid};
use laravel::time::civil::{Date, DateTime, Time};
use laravel::time::{Timestamp, ZonedDateTime};
use serde_json::{Map, Value};

use super::{AttributeName, Rule};
use crate::persistence::model::ColumnBinding;
use crate::tables::Table;

/// A model field offered by a resource.
#[derive(Debug)]
pub struct Attribute<A> {
    pub(crate) field: AttributeName,
    pub(super) binding: Option<ColumnBinding>,
    pub(super) readable: Rule<A, bool>,
    pub(crate) sortable: Option<Arc<Rule<A, bool>>>,
    pub(super) searchable: Option<Arc<Rule<A, bool>>>,
    /// The definition supplied directly or through a table column.
    pub(crate) case: Option<Arc<crate::Attribute>>,
}

impl<A> Attribute<A> {
    /// Accepts a Rust field name or a model column, such as `Project::name`.
    #[must_use]
    pub fn new(name: impl Into<Self>) -> Self {
        name.into()
    }

    /// Uses the variant's model field, view decision, sorting, search and schema settings.
    #[must_use]
    pub fn from_attribute(case: impl crate::Attributes) -> Self {
        let definition = case.attribute();
        let mut attribute = Self::new(definition.column_name());
        attribute.binding = definition.field_name().attribute;
        attribute.case = Some(Arc::new(definition));
        attribute
    }

    /// Restricts who may read, search, filter and sort by this attribute.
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

    /// Includes this readable attribute in global list searches, overriding the variant's setting.
    #[must_use]
    pub fn searchable(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.searchable = Some(Arc::new(condition.into()));
        self
    }
}

impl<A> From<AttributeName> for Attribute<A> {
    fn from(field: AttributeName) -> Self {
        Self {
            field,
            binding: None,
            readable: true.into(),
            sortable: None,
            searchable: None,
            case: None,
        }
    }
}

impl<A> From<&'static str> for Attribute<A> {
    fn from(name: &'static str) -> Self {
        Self::from(AttributeName::from(name))
    }
}

impl<A, M: Model, T: 'static> From<Column<M, T>> for Attribute<A> {
    fn from(column: Column<M, T>) -> Self {
        let mut attribute = Self::from(AttributeName::from(column));
        attribute.binding = scalar_binding::<M>(&column);
        attribute
    }
}

// Read-only model columns need not implement `Deserialize`. An attribute enum supplies its
// own binding for custom types; plain columns can infer one for the native scalar types.
fn scalar_binding<M: Model>(column: &dyn Any) -> Option<ColumnBinding> {
    macro_rules! bind {
        ($($value:ty),*) => {$(
            if let Some(column) = column.downcast_ref::<Column<M, $value>>() {
                return Some(ColumnBinding::new(*column));
            }
            if let Some(column) = column.downcast_ref::<Column<M, Option<$value>>>() {
                return Some(ColumnBinding::new(*column));
            }
        )*};
    }
    bind!(
        String,
        bool,
        i8,
        i16,
        i32,
        i64,
        u8,
        u16,
        u32,
        u64,
        usize,
        f32,
        f64,
        Decimal,
        Uuid,
        Ulid,
        Date,
        DateTime,
        Time,
        Timestamp,
        ZonedDateTime
    );
    None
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

/// An attribute's name, its group's read rule and its definition.
pub(super) type DeclaredAttribute<'a, A> = (&'static str, &'a Rule<A, bool>, &'a Attribute<A>);

/// Fixed or caller-dependent attributes for [`Resource::attributes`](super::Resource::attributes).
pub struct Attributes<A> {
    fixed: Vec<AttributeGroup<A>>,
    using: Option<Select<A>>,
    /// An enum declares fields, not a whitelist of related values.
    pub(super) from_enum: bool,
}

pub(super) struct Selected<M: Model> {
    pub fields: Vec<SelectedField<M>>,
    pub declared: BTreeSet<&'static str>,
    pub sortable: BTreeSet<&'static str>,
}

#[derive(Clone)]
pub(super) struct SelectedField<M: Model> {
    pub column: &'static Field<M>,
    pub value_type: Option<TypeId>,
    pub case: Option<Arc<crate::Attribute>>,
    pub check_case_sort: bool,
}

impl<A> Attributes<A> {
    pub(super) fn record_fields<M: Model>(
        source: (Option<&Self>, Option<&Table<A>>),
        access: &A,
        only: Option<&[AttributeName<&str>]>,
    ) -> laravel::Result<Vec<SelectedField<M>>> {
        Ok(Self::selected(source, access, only, |_| true, |_| false)?.fields)
    }

    pub(super) fn selected<M: Model>(
        (attributes, table): (Option<&Self>, Option<&Table<A>>),
        access: &A,
        only: Option<&[AttributeName<&str>]>,
        mut include: impl FnMut(&Attribute<A>) -> bool,
        check_sort: impl Fn(&str) -> bool,
    ) -> laravel::Result<Selected<M>> {
        let mut sortable = BTreeSet::new();
        let mut fields = Vec::new();
        let declared = Self::readable::<M>(attributes, access, only, |attribute| {
            let name = attribute.field.name;
            if name.contains('.')
                || table.is_some_and(|table| table.has_aggregate(name))
                || !include(attribute)
            {
                return Ok(());
            }
            let mut field = SelectedField::new(attribute.field)?.with_case(attribute.case.clone());
            if check_sort(name) {
                if let Some(rule) = &attribute.sortable {
                    if (rule.0)(access) {
                        sortable.insert(name);
                    }
                } else {
                    field.check_case_sort = attribute.case.is_some();
                }
            }
            fields.push(field);
            Ok(())
        })?;
        Ok(Selected {
            fields,
            declared,
            sortable,
        })
    }

    pub(super) fn readable<M: Model>(
        attributes: Option<&Self>,
        access: &A,
        only: Option<&[AttributeName<&str>]>,
        mut visit: impl FnMut(&Attribute<A>) -> laravel::Result<()>,
    ) -> laravel::Result<BTreeSet<&'static str>> {
        if let Some(names) = only {
            for name in names {
                name.resolve::<M>()?;
            }
        }
        Self::visit_declared::<M>(attributes, access, |attribute, name, allowed| {
            if !allowed
                || only.is_some_and(|names| !names.iter().any(|item| item.name == name))
                || !(attribute.readable.0)(access)
            {
                return Ok(());
            }
            visit(attribute)
        })
    }

    // The declared attribute names, and those the caller may read.
    pub(super) fn access<M: Model>(
        attributes: Option<&Self>,
        access: &A,
    ) -> laravel::Result<(BTreeSet<String>, BTreeSet<String>)> {
        let (mut declared, mut readable) = (BTreeSet::new(), BTreeSet::new());
        Self::visit_declared::<M>(attributes, access, |attribute, name, allowed| {
            declared.insert(name.to_owned());
            if allowed && (attribute.readable.0)(access) {
                readable.insert(name.to_owned());
            }
            Ok(())
        })?;
        Ok((declared, readable))
    }

    pub(crate) fn reorder_attribute<M: Model>(
        resource: &super::Resource<M, A>,
        access: &A,
        field: &str,
    ) -> laravel::Result<(bool, Option<Arc<crate::Attribute>>)> {
        let mut position = (true, None);
        Self::visit_declared::<M>(
            resource.attributes.as_ref(),
            access,
            |attribute, name, allowed| {
                if name == field {
                    position = (
                        allowed && (attribute.readable.0)(access),
                        attribute.case.clone(),
                    );
                }
                Ok(())
            },
        )?;
        Ok(position)
    }

    // Visits every declared attribute with whether its group is readable.
    pub(super) fn visit_declared<M: 'static>(
        attributes: Option<&Self>,
        access: &A,
        mut visit: impl FnMut(&Attribute<A>, &str, bool) -> laravel::Result<()>,
    ) -> laravel::Result<BTreeSet<&'static str>> {
        let dynamic = attributes
            .and_then(|attributes| attributes.using.as_ref())
            .map(|select| select(access));
        let groups = dynamic
            .as_deref()
            .or_else(|| attributes.map(|attributes| attributes.fixed.as_slice()))
            .unwrap_or_default();
        let mut seen = BTreeSet::new();
        for group in groups {
            let allowed = (group.readable.0)(access);
            for attribute in &group.attributes {
                attribute.field.resolve::<M>()?;
                let name = attribute.field.name;
                if name.is_empty() || !seen.insert(name) {
                    return Err(laravel::Error::msg(format!(
                        "invalid or duplicate resource attribute [{name}]"
                    )));
                }
                visit(attribute, name, allowed)?;
            }
        }
        Ok(seen)
    }

    /// The standalone source's enum variants in declaration order.
    pub(super) fn cases(&self) -> impl Iterator<Item = &Arc<crate::Attribute>> {
        self.fixed
            .iter()
            .flat_map(|group| &group.attributes)
            .filter_map(|attribute| attribute.case.as_ref())
    }

    /// Each declared attribute's name, with its group's read rule and definition, or `None` when
    /// a callback selects the attributes.
    pub(super) fn declared<M: Model>(&self) -> Option<Vec<DeclaredAttribute<'_, A>>> {
        if self.using.is_some() {
            return None;
        }
        Some(
            self.fixed
                .iter()
                .flat_map(|group| {
                    group.attributes.iter().filter_map(move |attribute| {
                        attribute.field.resolve::<M>().ok()?;
                        Some((attribute.field.name, &group.readable, attribute))
                    })
                })
                .collect(),
        )
    }

    /// The readable attributes' names, each with the definition it was inferred from.
    pub(super) fn names<M: Model>(
        &self,
        access: &A,
        only: Option<&[AttributeName<&str>]>,
    ) -> laravel::Result<Vec<(AttributeName, Option<Arc<crate::Attribute>>)>> {
        let mut names = Vec::new();
        Self::readable::<M>(Some(self), access, only, |attribute| {
            names.push((attribute.field, attribute.case.clone()));
            Ok(())
        })?;
        Ok(names)
    }
}

impl<M: Model> SelectedField<M> {
    pub(super) fn new(attribute: AttributeName<&str>) -> laravel::Result<Self> {
        let name = attribute.resolve::<M>()?;
        let mut columns = M::META.columns.iter().filter(|column| column.field == name);
        let column = columns
            .next()
            .ok_or_else(|| laravel::Error::msg(format!("unknown resource attribute [{name}]")))?;
        if columns.next().is_some() {
            return Err(laravel::Error::msg(format!(
                "resource attribute [{name}] maps to multiple columns"
            )));
        }
        Ok(Self {
            column,
            value_type: attribute.value_type,
            case: None,
            check_case_sort: false,
        })
    }

    pub(super) fn with_case(mut self, case: Option<Arc<crate::Attribute>>) -> Self {
        self.case = case;
        self
    }

    /// The names of the fields whose attribute definition doesn't let the caller view `record`,
    /// or any record without one.
    pub(super) async fn denied(
        fields: &[Self],
        record: Option<&M>,
    ) -> laravel::Result<BTreeSet<&'static str>> {
        let mut denied = BTreeSet::new();
        let mut shared = None;
        for field in fields {
            let Some(case) = &field.case else {
                continue;
            };
            let access = match record {
                Some(record) => case.view_access_for(record, &mut shared).await?,
                None => case.view_authorization_response(None::<&M>).await?,
            };
            if !access.allowed() {
                denied.insert(field.column.field);
            }
        }
        Ok(denied)
    }

    /// Removes the values of `record` that the caller may not view.
    pub(super) async fn hide_denied(
        fields: &[Self],
        record: &M,
        values: &mut Map<String, Value>,
    ) -> laravel::Result<()> {
        let denied = Self::denied(fields, Some(record)).await?;
        values.retain(|name, _| !denied.contains(name.as_str()));
        Ok(())
    }
}

impl<A> fmt::Debug for Attributes<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Attributes").finish_non_exhaustive()
    }
}

impl<A, T: crate::Attributes + Clone> From<&[T]> for Attributes<A> {
    fn from(cases: &[T]) -> Self {
        let mut attributes = Self::from(
            cases
                .iter()
                .cloned()
                .map(Attribute::from_attribute)
                .collect::<Vec<_>>(),
        );
        attributes.from_enum = true;
        attributes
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
            from_enum: false,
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
            from_enum: false,
            using: Some(Box::new(move |access| {
                select(access).into_iter().map(Into::into).collect()
            })),
        }
    }
}

#[derive(Clone, Copy)]
pub(super) enum Scalar {
    String,
    Decimal,
    Boolean,
    Integer,
    Float,
}

impl Scalar {
    pub(super) fn classify(value_type: TypeId) -> Option<(Self, bool)> {
        for (kind, direct, optional) in [
            scalar::<String>(Self::String),
            scalar::<char>(Self::String),
            scalar::<Decimal>(Self::Decimal),
            scalar::<Uuid>(Self::String),
            scalar::<Ulid>(Self::String),
            scalar::<Date>(Self::String),
            scalar::<DateTime>(Self::String),
            scalar::<Time>(Self::String),
            scalar::<Timestamp>(Self::String),
            scalar::<ZonedDateTime>(Self::String),
            scalar::<bool>(Self::Boolean),
            scalar::<i8>(Self::Integer),
            scalar::<i16>(Self::Integer),
            scalar::<i32>(Self::Integer),
            scalar::<i64>(Self::Integer),
            scalar::<i128>(Self::Integer),
            scalar::<isize>(Self::Integer),
            scalar::<u8>(Self::Integer),
            scalar::<u16>(Self::Integer),
            scalar::<u32>(Self::Integer),
            scalar::<u64>(Self::Integer),
            scalar::<u128>(Self::Integer),
            scalar::<usize>(Self::Integer),
            scalar::<f32>(Self::Float),
            scalar::<f64>(Self::Float),
        ] {
            if optional == value_type || direct == value_type {
                return Some((kind, optional == value_type));
            }
        }
        None
    }
}

fn scalar<T: 'static>(kind: Scalar) -> (Scalar, TypeId, TypeId) {
    (kind, TypeId::of::<T>(), TypeId::of::<Option<T>>())
}
