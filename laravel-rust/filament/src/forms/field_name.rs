use std::fmt;

/// A field's state name, optionally supplied by a native model column.
#[derive(Clone)]
pub struct FieldName {
    pub(crate) name: String,
    #[cfg(feature = "database")]
    pub(crate) attribute: Option<crate::persistence::model::ColumnBinding>,
}

impl From<String> for FieldName {
    fn from(name: String) -> Self {
        Self {
            name,
            #[cfg(feature = "database")]
            attribute: None,
        }
    }
}

impl From<&str> for FieldName {
    fn from(name: &str) -> Self {
        name.to_owned().into()
    }
}

impl From<&String> for FieldName {
    fn from(name: &String) -> Self {
        name.clone().into()
    }
}

impl fmt::Debug for FieldName {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_tuple("FieldName")
            .field(&self.name)
            .finish()
    }
}

#[cfg(feature = "database")]
impl<M, T> From<laravel::model::Column<M, T>> for FieldName
where
    M: laravel::model::Model,
    T: serde::Serialize
        + serde::de::DeserializeOwned
        + laravel::db::IntoExpr
        + Clone
        + Send
        + Sync
        + 'static,
{
    fn from(column: laravel::model::Column<M, T>) -> Self {
        Self {
            name: column.name().to_owned(),
            attribute: Some(crate::persistence::model::ColumnBinding::new(column)),
        }
    }
}
