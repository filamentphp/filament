#[cfg(feature = "database")]
use std::any::TypeId;

#[cfg(feature = "database")]
use laravel::model::{Column, Model};

use crate::Context;
use crate::props::Prop;

/// Fixed calculation inputs or a callback returning field names or typed columns.
pub trait IntoRequirements<Kind> {
    #[doc(hidden)]
    fn requirements(self) -> Prop<Vec<AttributeName>>;
}

impl<I: IntoAttributeNames<'static, Kind>, Kind> IntoRequirements<(Kind,)> for I {
    fn requirements(self) -> Prop<Vec<AttributeName>> {
        Prop::fixed(self.into_attribute_names())
    }
}

impl<F, Fut, I, Kind> IntoRequirements<(Fut, I, Kind)> for F
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<I>> + Send + 'static,
    I: IntoAttributeNames<'static, Kind>,
{
    fn requirements(self) -> Prop<Vec<AttributeName>> {
        Prop::from(move |context| {
            let future = self(context);
            async move { Ok(future.await?.into_attribute_names()) }
        })
    }
}

/// A Rust field name or a column from the resource's model.
/// If several fields map to the same column, converting the column panics.
/// Pass the field name as a string instead.
#[derive(Clone, Copy, Debug)]
pub struct AttributeName<S = &'static str> {
    pub(crate) name: S,
    #[cfg(feature = "database")]
    model: Option<TypeId>,
    #[cfg(feature = "database")]
    pub(crate) value_type: Option<TypeId>,
}

#[cfg(feature = "database")]
impl<S: AsRef<str>> AttributeName<S> {
    pub(crate) fn relative_to(&self, column: &str) -> String {
        let field = self.name.as_ref();
        if let Some((relationship, _)) = column.split_once('.')
            && !field.contains('.')
        {
            return format!("{relationship}.{field}");
        }
        field.to_owned()
    }

    pub(crate) fn resolve<M: 'static>(&self) -> laravel::Result<&str> {
        if self.model.is_some_and(|model| model != TypeId::of::<M>()) {
            return Err(laravel::Error::msg(
                "column must belong to the resource model",
            ));
        }
        Ok(self.name.as_ref())
    }
}

impl<'a, S: From<&'a str>> From<&'a str> for AttributeName<S> {
    fn from(name: &'a str) -> Self {
        Self {
            name: name.into(),
            #[cfg(feature = "database")]
            model: None,
            #[cfg(feature = "database")]
            value_type: None,
        }
    }
}

impl From<String> for AttributeName<String> {
    fn from(name: String) -> Self {
        Self {
            name,
            #[cfg(feature = "database")]
            model: None,
            #[cfg(feature = "database")]
            value_type: None,
        }
    }
}

impl From<&String> for AttributeName<String> {
    fn from(name: &String) -> Self {
        name.as_str().into()
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model, T: 'static, S: From<&'a str>> From<Column<M, T>> for AttributeName<S> {
    fn from(column: Column<M, T>) -> Self {
        let mut fields = M::META
            .columns
            .iter()
            .filter(|field| field.name == column.name());
        let field = fields
            .next()
            .expect("a model column must belong to its model");
        assert!(
            fields.next().is_none(),
            "column [{}] maps to multiple model fields, use a field name instead",
            column.name()
        );

        Self {
            name: field.field.into(),
            model: Some(TypeId::of::<M>()),
            value_type: Some(TypeId::of::<T>()),
        }
    }
}

/// Field names accepted by `only()` and `sorts()`. `Kind` is inferred.
/// Column arrays and mixed tuples accept up to 12 items. Use a `Vec` for longer lists.
pub trait IntoAttributeNames<'a, Kind> {
    #[doc(hidden)]
    fn into_attribute_names(self) -> Vec<AttributeName<&'a str>>;
}

impl<'a, I: IntoIterator<Item = &'a str>> IntoAttributeNames<'a, ()> for I {
    fn into_attribute_names(self) -> Vec<AttributeName<&'a str>> {
        self.into_iter().map(Into::into).collect()
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model, T: 'static> IntoAttributeNames<'a, Column<M, T>> for Vec<Column<M, T>> {
    fn into_attribute_names(self) -> Vec<AttributeName<&'a str>> {
        self.into_iter().map(Into::into).collect()
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model, T: 'static, I: Iterator<Item = Column<M, T>>>
    IntoAttributeNames<'a, fn() -> Column<M, T>> for I
{
    fn into_attribute_names(self) -> Vec<AttributeName<&'a str>> {
        self.map(Into::into).collect()
    }
}

impl<'a> IntoAttributeNames<'a, AttributeName<&'a str>> for Vec<AttributeName<&'a str>> {
    fn into_attribute_names(self) -> Self {
        self
    }
}

// Keep `only([])` and `sorts([])` unambiguous by accepting column arrays from length one.
macro_rules! attribute_names {
    ($length:literal, $($item:ident $index:tt),+) => {
        #[cfg(feature = "database")]
        impl<'a, M: Model, T: 'static> IntoAttributeNames<'a, Column<M, T>> for [Column<M, T>; $length] {
            fn into_attribute_names(self) -> Vec<AttributeName<&'a str>> {
                self.into_iter().map(Into::into).collect()
            }
        }

        impl<'a, $($item: Into<AttributeName<&'a str>>),+> IntoAttributeNames<'a, Self> for ($($item,)+) {
            fn into_attribute_names(self) -> Vec<AttributeName<&'a str>> {
                vec![$(self.$index.into()),+]
            }
        }
    };
}

attribute_names!(1, A 0);
attribute_names!(2, A 0, B 1);
attribute_names!(3, A 0, B 1, C 2);
attribute_names!(4, A 0, B 1, C 2, D 3);
attribute_names!(5, A 0, B 1, C 2, D 3, E 4);
attribute_names!(6, A 0, B 1, C 2, D 3, E 4, F 5);
attribute_names!(7, A 0, B 1, C 2, D 3, E 4, F 5, G 6);
attribute_names!(8, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7);
attribute_names!(9, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8);
attribute_names!(10, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9);
attribute_names!(11, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10);
attribute_names!(12, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11);
