use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Whether a stored file is shown through a permanent URL or a temporary one.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum Visibility {
    /// Anyone may open the file through the disk's permanent URL.
    #[serde(rename = "public")]
    Public,
    /// The file is only shown through a temporary URL.
    #[serde(rename = "private")]
    Private,
}

impl From<Visibility> for Prop<Visibility> {
    fn from(value: Visibility) -> Self {
        Self::fixed(value)
    }
}
