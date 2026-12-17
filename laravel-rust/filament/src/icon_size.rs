use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::Context;
use crate::expression::Node;
use crate::props::Prop;

/// The size of an icon.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum IconSize {
    /// Extra small.
    #[serde(rename = "xs")]
    ExtraSmall,
    /// Small.
    #[serde(rename = "sm")]
    Small,
    /// Medium.
    #[serde(rename = "md")]
    Medium,
    /// Large.
    #[serde(rename = "lg")]
    Large,
    /// Extra large.
    #[serde(rename = "xl")]
    ExtraLarge,
    /// Double extra large.
    #[serde(rename = "2xl")]
    TwoExtraLarge,
}

impl From<IconSize> for Prop<IconSize> {
    fn from(value: IconSize) -> Self {
        Self::fixed(value)
    }
}

/// Checks every size the browser could use, including inactive expression branches.
pub(crate) async fn resolve_standard(
    size: &Prop<IconSize>,
    context: &Context,
    component: &str,
) -> laravel::Result<IconSize> {
    if let Some(expression) = size.expression_node_at(&[]) {
        check_results(&expression, component)?;
    }
    let resolved = size.resolve(context).await?;
    check_standard(&json!(resolved), component)?;
    Ok(resolved)
}

pub(crate) fn check_standard(size: &Value, component: &str) -> laravel::Result<()> {
    if size.is_null() || matches!(size.as_str(), Some("sm" | "md" | "lg")) {
        Ok(())
    } else {
        Err(laravel::Error::msg(format!(
            "unsupported {component} icon size {size}"
        )))
    }
}

fn check_results(expression: &Node, component: &str) -> laravel::Result<()> {
    match expression {
        Node::Value(size) => check_standard(size, component),
        Node::If(_, then, otherwise) => {
            check_results(then, component)?;
            check_results(otherwise, component)
        }
        Node::Switch {
            cases, otherwise, ..
        } => {
            for (_, then) in cases {
                check_results(then, component)?;
            }
            check_results(otherwise, component)
        }
        _ => Ok(()),
    }
}
